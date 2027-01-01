<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use EzSystems\DoctrineSchema\Importer\SchemaImporter;
use RuntimeException;

/**
 * Creates the database of a new Exponential 6 installation from the SQL files the Exponential kernel ships.
 */
final class ExponentialDatabase
{
    private const FILES = [
        'sqlite' => ['sqlite/schema.sql', 'sqlite/cleandata.sql'],
        'mysql' => ['mysql/kernel_schema.sql', 'common/cleandata.sql'],
        // common/cleandata.sql has the backslash escapes of MySQL, the file for SQLite is standard SQL
        'postgresql' => ['postgresql/kernel_schema.sql', 'sqlite/cleandata.sql', 'postgresql/setval.sql'],
    ];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var string */
    private $sqlDirectory;

    public function __construct(
        Connection $connection,
        string $exponentialDirectory
    ) {
        $this->connection = $connection;
        $this->sqlDirectory = $exponentialDirectory . '/kernel/sql/';
    }

    public function create(): void
    {
        $this->dropEverything();
        $this->execute(self::FILES[$this->getEngine()]);
        if ($this->getEngine() === 'postgresql') {
            $this->setSequencesOfObjectStates();
        }
        $this->addWhatThePlatformNeeds();
    }

    /**
     * Sites of this line got these tables and columns when they were upgraded to the platform.
     */
    private function addWhatThePlatformNeeds(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $schemaManager = $this->connection->getSchemaManager();
        $schema = (new SchemaImporter())->importFromFile(
            dirname(__DIR__, 3) . '/eZ/Bundle/EzPublishCoreBundle/Resources/config/storage/legacy/schema.yaml'
        );
        foreach ($schema->getTables() as $table) {
            if (in_array($table->getName(), Gateway::TABLES, true)) {
                continue;
            }
            if (!$schemaManager->tablesExist([$table->getName()])) {
                foreach ((new Schema([$table]))->toSql($platform) as $sql) {
                    $this->connection->executeStatement($sql);
                }
                continue;
            }
            $columns = [];
            foreach ($table->getColumns() as $column) {
                if ($schemaManager->listTableDetails($table->getName())->hasColumn($column->getName())) {
                    continue;
                }
                $columns[$column->getName()] = $column;
                $column->setNotnull($column->getNotnull() && $column->getDefault() !== null);
            }
            if ($columns !== []) {
                $difference = new TableDiff($table->getName(), $columns);
                $difference->fromTable = $schemaManager->listTableDetails($table->getName());
                foreach ($platform->getAlterTableSQL($difference) as $sql) {
                    $this->connection->executeStatement($sql);
                }
            }
        }
    }

    /**
     * Rows with ids of their own leave the sequences of PostgreSQL behind. The next row would get an id that is taken.
     *
     * @param array<string, list<array<string, int|float|string|null>>> $tables rows by table
     */
    public function insert(array $tables): void
    {
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $this->connection->insert($table, $row);
            }
            if ($this->getEngine() !== 'postgresql' || !isset($rows[0]['id'])) {
                continue;
            }
            $sequence = $table . '_id_seq';
            if ($this->connection->fetchOne("SELECT 1 FROM pg_class WHERE relkind = 'S' AND relname = ?", [$sequence])) {
                $this->connection->executeStatement("SELECT setval('$sequence', (SELECT MAX(id) FROM $table))");
            }
        }
    }

    /**
     * The files of Exponential insert object states with their ids and leave these two sequences at the start.
     */
    private function setSequencesOfObjectStates(): void
    {
        foreach (['ezcobj_state', 'ezcobj_state_group'] as $table) {
            $this->connection->executeStatement(
                "SELECT setval('{$table}_id_seq', (SELECT MAX(id) FROM $table))"
            );
        }
    }

    public function drop(): void
    {
        $this->dropEverything();
    }

    /**
     * @param list<string> $files
     */
    private function execute(array $files): void
    {
        foreach ($files as $file) {
            $sql = file_get_contents($this->sqlDirectory . $file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read $this->sqlDirectory$file");
            }
            foreach ($this->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    private function getEngine(): string
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof SqlitePlatform) {
            return 'sqlite';
        }

        return $platform instanceof PostgreSqlPlatform ? 'postgresql' : 'mysql';
    }

    private function dropEverything(): void
    {
        switch ($this->getEngine()) {
            case 'postgresql':
                $this->connection->executeStatement('DROP SCHEMA public CASCADE');
                $this->connection->executeStatement('CREATE SCHEMA public');

                return;
            case 'mysql':
                $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
                break;
            default:
                $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
                $this->connection->executeStatement('PRAGMA synchronous = OFF');
        }

        foreach ($this->connection->getSchemaManager()->listTableNames() as $table) {
            // SQLite drops the tables of a full-text index with the index
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        if ($this->getEngine() === 'mysql') {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return list<string>
     */
    private function split(string $sql): array
    {
        $sql = (string)preg_replace('/^--.*$/m', '', $sql);
        $string = $this->getEngine() === 'mysql' ? "'(?:[^'\\\\]++|\\\\.|'')*+'" : "'(?:[^']++|'')*+'";
        if (preg_match_all("/(?:[^;']++|$string)++/s", $sql, $matches) === false) {
            throw new RuntimeException('Cannot split the SQL file into statements');
        }

        return array_values(array_filter(array_map('trim', $matches[0])));
    }
}
