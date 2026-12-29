<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\PlatformInstallerBundleTests\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use EzSystems\PlatformInstallerBundle\Command\RepairSqliteKeysCommand;
use EzSystems\PlatformInstallerBundle\Sqlite\KeyRepair;
use EzSystems\PlatformInstallerBundleTests\Sqlite\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class RepairSqliteKeysCommandTest extends TestCase
{
    private const BROKEN = [
        'ezcontentclass' => ['id'],
        'ezcontentclass_attribute' => ['id'],
        'ezcontentobject_attribute' => ['id'],
        'ezenumvalue' => ['id'],
        'ezoperation_memento' => ['id'],
        'ezpdf_export' => ['id'],
        'ezrss_export' => ['id'],
        'ezrss_export_item' => ['id'],
        'ezrss_import' => ['id'],
        'ezwaituntildatevalue' => ['id'],
        'ezworkflow' => ['id'],
        'ezworkflow_event' => ['id'],
    ];

    private const CORRECT = [
        'ezcontentclass' => ['id', 'version'],
        'ezcontentclass_attribute' => ['id', 'version'],
        'ezcontentobject_attribute' => ['id', 'version'],
        'ezenumvalue' => ['id', 'contentclass_attribute_id', 'contentclass_attribute_version'],
        'ezoperation_memento' => ['id', 'memento_key'],
        'ezpdf_export' => ['id', 'version'],
        'ezrss_export' => ['id', 'status'],
        'ezrss_export_item' => ['id', 'status'],
        'ezrss_import' => ['id', 'status'],
        'ezwaituntildatevalue' => ['id', 'workflow_event_id', 'workflow_event_version'],
        'ezworkflow' => ['id', 'version'],
        'ezworkflow_event' => ['id', 'version'],
    ];

    /** @var string */
    private $directory;

    /** @var string */
    private $path;

    protected function setUp(): void
    {
        if (version_compare((string)(new PDO('sqlite::memory:'))->getAttribute(PDO::ATTR_SERVER_VERSION), '3.27.0', '<')) {
            self::markTestSkipped('The command needs SQLite 3.27.');
        }
        $this->directory = sys_get_temp_dir() . '/' . uniqid('sqlite_keys_', true);
        (new Filesystem())->mkdir($this->directory);
        $this->path = $this->directory . '/data.db';
    }

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            (new Filesystem())->remove($this->directory);
        }
    }

    public function testOnlyShowsByDefault(): void
    {
        TestDatabase::create($this->path, 'narrow')->close();
        $before = hash_file('sha256', $this->path);

        $tester = $this->runCommand([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('ezcontentobject_attribute: key (id), declared (id, version), id is mandatory, 50 rows', $tester->getDisplay());
        self::assertStringContainsString('Nothing was changed', $tester->getDisplay());
        self::assertSame($before, hash_file('sha256', $this->path));
        self::assertSame(['data.db'], $this->files());
    }

    /**
     * @dataProvider provideDatabases
     */
    public function testRepairsAndKeepsEveryRow(string $state, string $journalMode): void
    {
        $connection = TestDatabase::create($this->path, $state);
        $keys = TestDatabase::keys($connection);
        $connection->executeStatement("PRAGMA journal_mode = $journalMode");
        $connection->executeStatement('CREATE TABLE seen (id INTEGER)');
        $connection->executeStatement('CREATE TRIGGER note AFTER INSERT ON ezcontentclass BEGIN INSERT INTO seen VALUES (new.id); END');
        $connection->executeStatement('CREATE VIEW names AS SELECT identifier FROM ezcontentclass');
        $connection->executeStatement('ANALYZE');
        $rows = TestDatabase::rows($connection);
        $objects = $this->objects($connection);
        $connection->close();
        chmod($this->path, 0640);

        $tester = $this->runCommand(['--apply' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $connection = TestDatabase::connect($this->path);
        self::assertSame(self::CORRECT, TestDatabase::keys($connection));
        self::assertSame($rows, TestDatabase::rows($connection));
        self::assertSame($objects, $this->objects($connection));
        self::assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM seen'));
        self::assertSame('ok', $connection->fetchOne('PRAGMA integrity_check'));

        // what failed before: another version of the same row
        $connection->insert('ezcontentclass', ['id' => 1, 'version' => 1]);
        $connection->insert('ezcontentobject_attribute', ['id' => 3, 'version' => 9]);
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM seen'));

        $this->assertRowCanBeNumberedAfterTheInsert($connection);

        $copies = glob($this->path . '.before-key-repair-*') ?: [];
        self::assertCount(1, $copies);
        self::assertSame(0640, fileperms($copies[0]) & 0777);
        $copy = TestDatabase::connect($copies[0]);
        self::assertSame($keys, TestDatabase::keys($copy));
        self::assertSame($rows, TestDatabase::rows($copy));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public function provideDatabases(): iterable
    {
        yield 'narrow key, delete' => ['narrow', 'delete'];
        yield 'narrow key, wal' => ['narrow', 'wal'];
        yield 'mandatory id' => ['mandatory', 'delete'];
    }

    /**
     * @dataProvider provideDefinitions
     */
    public function testOnlyTheIdAndTheKeyChangeInTheDefinition(string $definition, string $expected): void
    {
        $connection = TestDatabase::create($this->path, 'correct');
        $connection->executeStatement('DROP TABLE ezcontentclass');
        $connection->executeStatement($definition);
        $connection->executeStatement('INSERT INTO ezcontentclass (id, version) VALUES (7, 0)');
        $connection->close();

        $tester = $this->runCommand(['--apply' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $connection = TestDatabase::connect($this->path);
        self::assertSame($expected, $connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'ezcontentclass'"));
        self::assertSame('7 0', $connection->fetchOne("SELECT id || ' ' || version FROM ezcontentclass"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public function provideDefinitions(): iterable
    {
        yield 'mandatory id, quoted, with the same words in a default' => [
            "CREATE TABLE `ezcontentclass` (`note` text DEFAULT ', id INTEGER NOT NULL, )', `id` integer NOT NULL, `version` integer NOT NULL DEFAULT '0', PRIMARY KEY (`id`,`version`))",
            "CREATE TABLE \"ezcontentclass\" (`note` text DEFAULT ', id INTEGER NOT NULL, )', `id` integer, `version` integer NOT NULL DEFAULT '0', PRIMARY KEY (`id`,`version`))",
        ];
        yield 'narrow key, with a check after the columns' => [
            'CREATE TABLE ezcontentclass (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, version INTEGER DEFAULT 0 NOT NULL, CHECK (version > -5))',
            'CREATE TABLE "ezcontentclass" (id INTEGER, version INTEGER DEFAULT 0 NOT NULL, CHECK (version > -5), PRIMARY KEY ("id", "version"))',
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function provideJournalModes(): iterable
    {
        yield 'delete' => ['delete'];
        yield 'wal' => ['wal'];
    }

    public function testBrokenDatabaseRefusesASecondVersion(): void
    {
        $connection = TestDatabase::create($this->path, 'narrow');

        $this->expectException(UniqueConstraintViolationException::class);
        $connection->insert('ezcontentobject_attribute', ['id' => 3, 'version' => 9]);
    }

    public function testSecondRunFindsNothing(): void
    {
        TestDatabase::create($this->path, 'narrow')->close();
        self::assertSame(0, $this->runCommand(['--apply' => true, '--copy' => $this->directory . '/copy.db'])->getStatusCode());
        $before = hash_file('sha256', $this->path);

        $tester = $this->runCommand(['--apply' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('nothing to repair', $tester->getDisplay());
        self::assertSame($before, hash_file('sha256', $this->path));
        self::assertSame(['copy.db', 'data.db'], $this->files());
    }

    public function testCorrectDatabaseIsLeftAlone(): void
    {
        TestDatabase::create($this->path, 'correct')->close();
        $before = hash_file('sha256', $this->path);

        $tester = $this->runCommand(['--apply' => true]);

        self::assertStringContainsString('nothing to repair', $tester->getDisplay());
        self::assertSame($before, hash_file('sha256', $this->path));
        self::assertSame(['data.db'], $this->files());
    }

    public function testExistingFileIsNotOverwritten(): void
    {
        TestDatabase::create($this->path, 'narrow')->close();
        file_put_contents($this->directory . '/copy.db', 'something else');

        $tester = $this->runCommand(['--apply' => true, '--copy' => $this->directory . '/copy.db']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('left as it was', $tester->getDisplay());
        self::assertSame('something else', file_get_contents($this->directory . '/copy.db'));
        self::assertSame(self::BROKEN, TestDatabase::keys(TestDatabase::connect($this->path)));
    }

    /**
     * Something that is different after the repair takes everything back.
     */
    public function testKeepsTheOldStateIfTheContentsDiffer(): void
    {
        $connection = TestDatabase::create($this->path, 'narrow');
        $rows = TestDatabase::rows($connection);

        $repair = new KeyRepair($connection, TestDatabase::schemaBuilder());
        $message = '';
        try {
            $repair->repair(null, static function (string $progress) use ($connection): void {
                if (strpos($progress, 'ezcontentobject_attribute') === 0) {
                    $connection->executeStatement("UPDATE ezcontentobject_attribute SET data_text = '7' WHERE data_text = '007' AND id = 21");
                }
            });
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('Different after the repair: rows of ezcontentobject_attribute', $message);
        self::assertSame(self::BROKEN, TestDatabase::keys($connection));
        self::assertSame($rows, TestDatabase::rows($connection));
    }

    public function testNobodyElseWritesDuringTheRepair(): void
    {
        $connection = TestDatabase::create($this->path, 'narrow');
        $other = new PDO('sqlite:' . $this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
        $refused = 0;

        (new KeyRepair($connection, TestDatabase::schemaBuilder()))->repair(null, static function () use ($other, &$refused): void {
            try {
                $other->exec("UPDATE ezcontentobject SET name = 'changed'");
            } catch (PDOException $e) {
                ++$refused;
            }
        });

        self::assertSame(count(self::CORRECT) + 2, $refused);
        self::assertSame('Home', $connection->fetchOne('SELECT name FROM ezcontentobject'));
    }

    /**
     * @dataProvider provideJournalModes
     */
    public function testKilledInTheMiddle(string $journalMode): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('Needs the posix extension.');
        }
        $connection = TestDatabase::create($this->path, 'narrow', 5000);
        $connection->executeStatement("PRAGMA journal_mode = $journalMode");
        $rows = TestDatabase::rows($connection);
        $connection->close();
        $connection = null;
        $before = hash_file('sha256', $this->path);

        $autoload = (string)(new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        $command = [PHP_BINARY, dirname(__DIR__) . '/Sqlite/killed_repair.php', $this->path, dirname($autoload, 2) . '/autoload.php', $this->directory . '/copy.db'];
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $code);

        self::assertSame(137, $code, implode("\n", $output));
        // it was really in the middle: pages had been written already
        if ($journalMode === 'wal') {
            self::assertGreaterThan(0, filesize($this->path . '-wal'));
        } else {
            self::assertGreaterThan(0, filesize($this->path . '-journal'));
            self::assertNotSame($before, hash_file('sha256', $this->path));
        }

        $connection = TestDatabase::connect($this->path);
        self::assertSame(self::BROKEN, TestDatabase::keys($connection));
        self::assertSame($rows, TestDatabase::rows($connection));
        self::assertSame('ok', $connection->fetchOne('PRAGMA integrity_check'));
        $connection->close();

        $tester = $this->runCommand(['--apply' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $connection = TestDatabase::connect($this->path);
        self::assertSame(self::CORRECT, TestDatabase::keys($connection));
        self::assertSame($rows, TestDatabase::rows($connection));
    }

    /**
     * As Exponential up to 6.0.14 stores a new row.
     */
    private function assertRowCanBeNumberedAfterTheInsert(Connection $connection): void
    {
        $connection->insert('ezcontentobject_attribute', ['version' => 1, 'contentobject_id' => 77]);
        $connection->executeStatement(
            'UPDATE ezcontentobject_attribute SET id = (SELECT MAX(id) FROM ezcontentobject_attribute) + 1 WHERE rowid = last_insert_rowid()'
        );
        self::assertSame(151, (int)$connection->fetchOne('SELECT id FROM ezcontentobject_attribute WHERE contentobject_id = 77'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(array $input): CommandTester
    {
        $connection = TestDatabase::connect($this->path);
        $tester = new CommandTester(new RepairSqliteKeysCommand(new KeyRepair($connection, TestDatabase::schemaBuilder())));
        $tester->execute($input);
        $connection->close();

        return $tester;
    }

    /**
     * @return string[]
     */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->directory) ?: [], ['.', '..']));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function objects(Connection $connection): array
    {
        return $connection->fetchAllAssociative(
            "SELECT type, name, tbl_name, CASE type WHEN 'table' THEN '' ELSE sql END AS sql FROM sqlite_master"
            . " WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name"
        );
    }
}
