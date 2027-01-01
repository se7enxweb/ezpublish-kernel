<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\PlatformInstallerBundleTests\Installer;

use EzSystems\PlatformInstallerBundle\Installer\CoreInstaller;
use EzSystems\PlatformInstallerBundleTests\Sqlite\TestDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

final class CoreInstallerSqliteTest extends TestCase
{
    /**
     * The connection has Doctrine's own platform, as in a project without a platform service.
     */
    public function testEveryTableHasTheDeclaredKey(): void
    {
        $connection = TestDatabase::connect(':memory:');
        $installer = new CoreInstaller($connection, TestDatabase::schemaBuilder());
        $installer->setOutput(new NullOutput());
        $installer->importSchema();
        $installer->importSchema(); // over an existing database

        $declared = $actual = [];
        foreach (TestDatabase::schemaBuilder()->buildSchema()->getTables() as $table) {
            $name = $table->getName();
            $declared[$name] = $table->hasPrimaryKey() ? $table->getPrimaryKeyColumns() : [];
            $actual[$name] = $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('$name') WHERE pk > 0 ORDER BY pk");
        }

        self::assertNotEmpty($declared);
        self::assertSame($declared, $actual);
    }

    public function testSecondVersionOfARowCanBeStored(): void
    {
        $connection = TestDatabase::connect(':memory:');
        $installer = new CoreInstaller($connection, TestDatabase::schemaBuilder());
        $installer->setOutput(new NullOutput());
        $installer->importSchema();

        foreach (TestDatabase::TABLES as $table) {
            $values = $table === 'ezcontentclass_attribute' ? ['serialized_name_list' => ''] : [];
            $connection->insert($table, ['id' => 1, 'version' => 1] + $values);
            $connection->insert($table, ['id' => 1, 'version' => 2] + $values);
            self::assertSame(2, (int)$connection->fetchOne("SELECT COUNT(*) FROM $table WHERE id = 1"));

            // Exponential up to 6.0.14 numbers a row after the insert
            $connection->insert($table, ['version' => 1] + $values);
            self::assertSame(1, $connection->executeStatement("UPDATE $table SET id = 2 WHERE rowid = last_insert_rowid()"));
        }
    }

    /**
     * Exponential finds no name for a site without the language of the content otherwise, and stops at addresses below it.
     */
    public function testNamesAreAlwaysAvailableLikeTheirContent(): void
    {
        $connection = TestDatabase::connect(':memory:');
        $installer = new CoreInstaller($connection, TestDatabase::schemaBuilder());
        $installer->setOutput(new NullOutput());
        $installer->importSchema();
        $installer->importData();

        $contents = $connection->fetchAllAssociative(
            'SELECT c.id, c.language_mask, c.initial_language_id, n.language_id FROM ezcontentobject c'
            . ' INNER JOIN ezcontentobject_name n ON n.contentobject_id = c.id AND n.content_version = c.current_version ORDER BY c.id'
        );

        self::assertNotEmpty($contents);
        foreach ($contents as $content) {
            self::assertSame(
                (int)$content['initial_language_id'] | ((int)$content['language_mask'] & 1),
                (int)$content['language_id'],
                'content ' . $content['id']
            );
        }
    }

    /**
     * @dataProvider provideDatabases
     */
    public function testStartPageHasTheNameOfTheProduct(string $database): void
    {
        $data = (string)file_get_contents(__DIR__ . "/../../../../../data/$database/cleandata.sql");

        self::assertStringContainsString("'Exponential Platform'", $data);
        self::assertSame(0, preg_match('/\\bez platform\\b/i', $data));
    }

    public function provideDatabases(): array
    {
        return [['mysql'], ['postgresql'], ['sqlite']];
    }
}
