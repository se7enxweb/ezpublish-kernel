<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\PlatformInstallerBundle\Sqlite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use EzSystems\DoctrineSchema\API\Builder\SchemaBuilder;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Finds and rebuilds SQLite tables that are declared with a key of several columns, one of them numbered, and have one
 * of two faults:
 *
 * - Their key is the "id" alone, from an installation with Doctrine's own SQLite platform. No second version of a row can
 *   be stored, so content and content types cannot be edited.
 * - Their "id" is mandatory. Exponential up to 6.0.14 inserts a row without its id and numbers it right after that, as its
 *   own schema allows. SQLite numbers rows itself only if the id is the whole key, so these inserts fail.
 */
final class KeyRepair
{
    /** VACUUM INTO, which writes the copy */
    private const MINIMUM_SQLITE_VERSION = '3.27.0';

    private const NEW_TABLE_SUFFIX = '__exp_key_repair';

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \EzSystems\DoctrineSchema\API\Builder\SchemaBuilder */
    private $schemaBuilder;

    public function __construct(Connection $connection, SchemaBuilder $schemaBuilder)
    {
        $this->connection = $connection;
        $this->schemaBuilder = $schemaBuilder;
    }

    public function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SqlitePlatform;
    }

    /**
     * Changes nothing.
     *
     * @return array<string, array{actual: string[], declared: string[], mandatory: string|null, rows: int}> by table
     *         name; "mandatory" is the numbered column if it is mandatory without need
     */
    public function findWrongTables(): array
    {
        $wrong = [];
        foreach ($this->schemaBuilder->buildSchema()->getTables() as $table) {
            $primaryKey = $table->hasPrimaryKey() ? $table->getPrimaryKey() : null;
            $declared = $primaryKey === null ? [] : $primaryKey->getColumns();
            if (count($declared) < 2) {
                continue;
            }

            $name = $table->getName();
            $columns = $this->getColumns($name);
            if ($columns === []) {
                continue;
            }
            $actual = $this->getKey($columns);
            $mandatory = null;
            foreach ($columns as $column) {
                if ((int)$column['notnull'] === 1
                    && $table->hasColumn($column['name'])
                    && $table->getColumn($column['name'])->getAutoincrement()
                ) {
                    $mandatory = (string)$column['name'];
                }
            }
            if ($actual === $declared && $mandatory === null) {
                continue;
            }

            $wrong[$name] = [
                'actual' => $actual,
                'declared' => $declared,
                'mandatory' => $mandatory,
                'rows' => (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->quote($name)),
            ];
        }
        ksort($wrong);

        return $wrong;
    }

    /**
     * Writes a copy of the database, then rebuilds the tables in one transaction. The database stays as it was
     * unless every check succeeds.
     *
     * @param string|null $copyPath default: next to the database
     * @param callable(string): void $progress
     *
     * @return string|null path of the copy, null if there was nothing to repair
     */
    public function repair(?string $copyPath, callable $progress): ?string
    {
        $path = $this->getDatabasePath();
        $version = (string)$this->connection->fetchOne('SELECT sqlite_version()');
        if (version_compare($version, self::MINIMUM_SQLITE_VERSION, '<')) {
            throw new RuntimeException(sprintf(
                'SQLite %s or newer is needed to write the copy, this PHP has %s.',
                self::MINIMUM_SQLITE_VERSION,
                $version
            ));
        }
        if ($this->connection->isTransactionActive()) {
            throw new RuntimeException('The repair cannot run inside another transaction.');
        }

        // Neither can be changed inside a transaction. With both, dropping and renaming a table leaves
        // foreign keys, triggers and views of other tables alone.
        $foreignKeys = (int)$this->connection->fetchOne('PRAGMA foreign_keys');
        $legacyAlterTable = (int)$this->connection->fetchOne('PRAGMA legacy_alter_table');
        $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
        $this->connection->executeStatement('PRAGMA legacy_alter_table = ON');

        try {
            return $this->repairInTransaction($path, $copyPath, $progress);
        } finally {
            $this->connection->executeStatement('PRAGMA legacy_alter_table = ' . $legacyAlterTable);
            $this->connection->executeStatement('PRAGMA foreign_keys = ' . $foreignKeys);
        }
    }

    private function repairInTransaction(string $path, ?string $copyPath, callable $progress): ?string
    {
        $this->connection->beginTransaction();
        try {
            // changes nothing, but from here on nobody else can write
            $this->connection->executeStatement('DELETE FROM ezcontentobject WHERE 0');

            $wrong = $this->findWrongTables();
            if ($wrong === []) {
                $this->connection->rollBack();

                return null;
            }

            $statements = [];
            foreach ($wrong as $table => $keys) {
                $statements[$table] = $this->getRebuildStatements($table, $keys['actual'], $keys['declared'], $keys['mandatory']);
            }

            $integrity = $this->checkIntegrity();
            if ($integrity !== 'ok') {
                throw new RuntimeException("The database is damaged, this command cannot repair that: $integrity");
            }
            $foreignKeysBefore = $this->checkForeignKeys();
            $before = $this->describe($this->getReader($this->connection), $wrong);

            $copyPath = $this->writeCopy($path, $copyPath, $before, $wrong);
            $progress("Copy written and compared with the database: $copyPath");

            foreach ($statements as $table => $rebuild) {
                foreach ($rebuild as $statement) {
                    $this->connection->executeStatement($statement);
                }
                $progress(sprintf('%s: %d rows, key (%s), id optional', $table, $wrong[$table]['rows'], implode(', ', $wrong[$table]['declared'])));
            }

            $this->assertSame($before, $this->describe($this->getReader($this->connection), $wrong), 'after the repair');
            if (array_intersect_key($this->findWrongTables(), $wrong) !== []) {
                throw new RuntimeException('The tables are still wrong after the repair.');
            }
            $integrity = $this->checkIntegrity();
            if ($integrity !== 'ok') {
                throw new RuntimeException("The integrity check failed after the repair: $integrity");
            }
            $foreignKeysAfter = $this->checkForeignKeys();
            if ($foreignKeysAfter !== [] && $foreignKeysAfter !== $foreignKeysBefore) {
                throw new RuntimeException(
                    'The foreign key check differs after the repair: ' . implode('; ', $foreignKeysAfter)
                );
            }
            $progress('Row counts and contents are the same, integrity check and foreign key check passed');

            $this->connection->commit();
        } catch (Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $e;
        }

        return $copyPath;
    }

    private function getDatabasePath(): string
    {
        foreach ($this->connection->fetchAllAssociative('PRAGMA database_list') as $database) {
            if ($database['name'] === 'main' && (string)$database['file'] !== '') {
                return (string)$database['file'];
            }
        }

        throw new RuntimeException('The database is not a file, there is nothing to repair.');
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, array<string, mixed>> $wrong {@see findWrongTables()}
     */
    private function writeCopy(string $path, ?string $copyPath, array $expected, array $wrong): string
    {
        $copyPath = $copyPath ?? sprintf('%s.before-key-repair-%s', $path, date('Ymd-His'));
        // the copy holds the same data as the database: never readable by more users, not even while it is written
        $umask = umask(0177);
        $file = @fopen($copyPath, 'x');
        umask($umask);
        if ($file === false) {
            throw new RuntimeException("Cannot create the copy $copyPath: the file exists or the directory is not writable.");
        }
        fclose($file);

        // A connection of its own: VACUUM cannot run inside a transaction. It reads what this one has locked.
        $reader = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $reader->exec('VACUUM INTO ' . $reader->quote($copyPath));
        $reader = null;

        $copy = new PDO('sqlite:' . $copyPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $select = static function (string $sql) use ($copy): iterable {
            $statement = $copy->query($sql);
            if ($statement === false) {
                throw new RuntimeException("Cannot read the copy: $sql");
            }
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                yield $row;
            }
        };
        $integrity = '';
        foreach ($select('PRAGMA integrity_check') as $row) {
            $integrity .= $row[0];
        }
        if ($integrity !== 'ok') {
            throw new RuntimeException("The copy $copyPath is damaged: $integrity");
        }
        $this->assertSame(
            $expected,
            $this->describe($select, $wrong),
            "in the copy $copyPath"
        );
        // closes the connection
        $select = $copy = null;

        $this->flushToDisk($copyPath);
        @chown($copyPath, (int)fileowner($path));
        @chgrp($copyPath, (int)filegroup($path));
        @chmod($copyPath, (int)fileperms($path) & 0777);

        return $copyPath;
    }

    private function flushToDisk(string $path): void
    {
        if (!function_exists('fsync')) {
            return;
        }
        $file = fopen($path, 'r+');
        if ($file === false || !fsync($file)) {
            throw new RuntimeException("The copy $path could not be written to the disk.");
        }
        fclose($file);
    }

    /**
     * @param string[] $actual
     * @param string[] $declared
     *
     * @return string[]
     */
    private function getRebuildStatements(string $table, array $actual, array $declared, ?string $mandatory): array
    {
        $refuse = static function (string $reason) use ($table): RuntimeException {
            return new RuntimeException("Table $table cannot be repaired by this command: $reason. Nothing was changed.");
        };

        // rows that are unique by some columns are unique by these and more columns as well
        if ($actual !== $declared && (count($actual) !== 1 || array_diff($actual, $declared) !== [])) {
            throw $refuse('its key is neither the declared key nor one column of it');
        }

        $columns = $this->getColumns($table);
        foreach ($columns as $column) {
            if ((int)$column['hidden'] !== 0) {
                throw $refuse("column {$column['name']} is a generated column");
            }
            if (in_array($column['name'], array_diff($declared, $actual), true) && !(int)$column['notnull']) {
                throw $refuse("column {$column['name']} may be empty");
            }
        }

        $new = $table . self::NEW_TABLE_SUFFIX;
        $create = $this->getNewDefinition(
            (string)$this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]),
            $this->quote($new),
            $actual === $declared ? null : $declared,
            $mandatory ?? $actual[0]
        );
        if ($create === null) {
            throw $refuse('its definition has an unexpected form');
        }

        $list = implode(', ', array_map([$this, 'quote'], array_column($columns, 'name')));
        $statements = [
            $create,
            sprintf('INSERT INTO %s (%s) SELECT %s FROM %s ORDER BY %s', $this->quote($new), $list, $list, $this->quote($table), implode(', ', array_map([$this, 'quote'], $actual))),
            'DROP TABLE ' . $this->quote($table),
            sprintf('ALTER TABLE %s RENAME TO %s', $this->quote($new), $this->quote($table)),
        ];
        // these went with the old table
        $dependent = $this->connection->fetchFirstColumn(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY type, rowid",
            [$table]
        );
        $statements = array_merge($statements, $dependent);
        if ($this->connection->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'")) {
            $statements[] = 'ANALYZE ' . $this->quote($table);
        }

        return $statements;
    }

    /**
     * The definition of the table under another name, with an optional id and, if given, with a wider key. Everything else
     * stays as it is.
     *
     * @param string[]|null $key null if the key stays as it is
     */
    private function getNewDefinition(string $sql, string $name, ?array $key, string $id): ?string
    {
        // same length, without the contents of strings, quoted names and comments
        $plain = (string)preg_replace_callback(
            '/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|--[^\n]*|\/\*.*?\*\//s',
            static function (array $match): string {
                return str_repeat(in_array($match[0][0], ['-', '/'], true) ? ' ' : '_', strlen($match[0]));
            },
            $sql
        );
        $end = strrpos($plain, ')');
        if ($end === false
            || !preg_match('/^\s*CREATE\s+TABLE\s+(\w+)\s*\(/i', $plain, $table, PREG_OFFSET_CAPTURE)
            || preg_match_all('/\bPRIMARY\s+KEY\b/i', $plain) !== 1
        ) {
            return null;
        }

        // what follows "id INTEGER", up to the next comma or the end of the table
        $quotedId = preg_quote($id, '/');
        preg_match_all(
            '/[(,]\s*(?:' . $quotedId . '|"' . $quotedId . '"|`' . $quotedId . '`|\[' . $quotedId . '\])\s+INTEGER\b/i',
            $sql,
            $matches,
            PREG_OFFSET_CAPTURE
        );
        $starts = [];
        foreach ($matches[0] as [$match, $offset]) {
            // not inside a string or a comment
            if ($plain[$offset] === $sql[$offset]) {
                $starts[] = $offset + strlen($match);
            }
        }
        if (count($starts) !== 1) {
            return null;
        }
        $start = $starts[0];
        $length = strcspn($plain, ',()', $start);
        $column = substr($plain, $start, $length);
        if (!preg_match('/^(?:\s+DEFAULT\s+NULL|\s+PRIMARY\s+KEY(?:\s+ASC)?(?:\s+AUTOINCREMENT)?|\s+NOT\s+NULL)*\s*$/i', $column)
            || (bool)preg_match('/\bPRIMARY\s+KEY\b/i', $column) !== ($key !== null)
        ) {
            return null;
        }

        if ($key !== null) {
            $sql = substr_replace($sql, ', PRIMARY KEY (' . implode(', ', array_map([$this, 'quote'], $key)) . ')', $end, 0);
        }
        $sql = substr_replace($sql, '', $start, $length);

        return substr_replace($sql, $name, $table[1][1], strlen($table[1][0]));
    }

    /**
     * Structure, row count and a checksum of the contents of every table.
     *
     * @param callable(string): iterable<array<int, mixed>> $read
     * @param array<string, array<string, mixed>> $repaired {@see findWrongTables()}
     *
     * @return array<string, string>
     */
    private function describe(callable $read, array $repaired): array
    {
        $description = $tables = [];
        foreach ($read('SELECT type, name, tbl_name, sql FROM sqlite_master ORDER BY type, name') as [$type, $name, $of, $sql]) {
            // SQLite's own: the indexes behind the keys and the statistics
            if (strpos($name, 'sqlite_autoindex_') === 0 || strpos($name, 'sqlite_stat') === 0) {
                continue;
            }
            $isRepaired = $type === 'table' && isset($repaired[$name]);
            $description["$type $name"] = $isRepaired ? '' : "$of: $sql";
            if ($type === 'table' && stripos((string)$sql, 'CREATE VIRTUAL') !== 0) {
                $tables[] = $name;
            }
        }

        foreach ($tables as $table) {
            $columns = $names = [];
            foreach ($read('PRAGMA table_xinfo(' . $this->quote($table) . ')') as [, $name, $type, $notNull, $default]) {
                if (isset($repaired[$table]) && $name === ($repaired[$table]['mandatory'] ?? $repaired[$table]['actual'][0])) {
                    // the only thing about a column that the repair changes
                    $notNull = '';
                }
                $names[] = "$name $type $notNull $default";
                $columns[] = 'typeof(' . $this->quote($name) . ')';
                $columns[] = 'hex(' . $this->quote($name) . ')';
            }
            $sql = 'SELECT ' . implode(', ', $columns) . ' FROM ' . $this->quote($table);
            if ($table === 'sqlite_sequence') {
                // a table with a key of several columns has no counter
                $sql .= " WHERE name NOT IN ('" . implode("', '", array_keys($repaired)) . "')";
            }
            if (isset($repaired[$table])) {
                $sql .= ' ORDER BY ' . implode(', ', array_map([$this, 'quote'], $repaired[$table]['actual']));
            }

            $rows = 0;
            $hash = hash_init('sha256');
            foreach ($read($sql) as $row) {
                ++$rows;
                hash_update($hash, implode(',', $row) . "\n");
            }
            $description["rows of $table"] = $rows . ' rows, ' . hash_final($hash) . ', ' . implode(', ', $names);
        }

        return $description;
    }

    private function getReader(Connection $connection): callable
    {
        return static function (string $sql) use ($connection): iterable {
            return $connection->iterateNumeric($sql);
        };
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    private function assertSame(array $before, array $after, string $where): void
    {
        $different = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
        if ($different !== []) {
            throw new RuntimeException(sprintf('Different %s: %s. The database was not changed.', $where, implode(', ', $different)));
        }
    }

    private function checkIntegrity(): string
    {
        return implode('; ', $this->connection->fetchFirstColumn('PRAGMA integrity_check(5)'));
    }

    /**
     * @return string[]
     */
    private function checkForeignKeys(): array
    {
        try {
            $violations = $this->connection->fetchAllNumeric('PRAGMA foreign_key_check');
        } catch (Throwable $e) {
            // a foreign key refers to columns that are not the key of the other table
            return [$e->getMessage()];
        }

        $counts = [];
        foreach ($violations as [$table, , $parent, $number]) {
            $name = "$table to $parent (foreign key $number)";
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        ksort($counts);

        return array_map(
            static function (string $name, int $count): string {
                return "$count rows of $name";
            },
            array_keys($counts),
            $counts
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getColumns(string $table): array
    {
        return $this->connection->fetchAllAssociative('PRAGMA table_xinfo(' . $this->quote($table) . ')');
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     *
     * @return string[]
     */
    private function getKey(array $columns): array
    {
        $key = [];
        foreach ($columns as $column) {
            if ((int)$column['pk'] > 0) {
                $key[(int)$column['pk']] = (string)$column['name'];
            }
        }
        ksort($key);

        return array_values($key);
    }

    private function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
