<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\Language\ExtraLanguage\Gateway;

use Doctrine\DBAL\Cache\ArrayStatement;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDb1027Platform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Platforms\SQLServer2012Platform;
use Doctrine\DBAL\Query\Expression\ExpressionBuilder;
use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase;
use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;
use eZ\Publish\SPI\Persistence\Content\Language;
use RuntimeException;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase
 */
final class DoctrineDatabaseTest extends TestCase
{
    private const GSW = 1000000001;
    private const NDS = 1000000003;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway
     */
    private $gateway;

    public function setUp(): void
    {
        parent::setUp();
        $this->gateway = new DoctrineDatabase($this->getDatabaseConnection());
    }

    public function testLoadLanguages(): void
    {
        self::assertSame([], $this->gateway->loadLanguages());

        $this->insertLanguages();

        self::assertSame(
            [
                ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
                ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 1],
            ],
            $this->gateway->loadLanguages()
        );
    }

    public function testLoadContentTranslations(): void
    {
        $this->insertLanguages();
        $this->insert(
            'ezcontentobject_name',
            ['contentobject_id', 'content_version', 'content_translation', 'real_translation', 'language_id', 'name'],
            [[7, 2, 'gsw-CH', 'gsw-CH', 0, 'Zwöi'], [7, 2, 'eng-GB', 'eng-GB', 2, 'Two'], [7, 1, 'gsw-CH', 'gsw-CH', 0, 'Eis']]
        );
        $this->insert(Gateway::CONTENT_TABLE, ['contentobject_id', 'version', 'language_id', 'is_edited'], [
            [2000, 1, self::GSW, 0],
            [7, 2, self::NDS, 1],
            [7, 2, self::GSW, 0],
            [7, 1, self::GSW, 0],
            [8, 1, self::GSW, 0],
            // not in the list of languages
            [7, 2, self::NDS + 2, 0],
        ]);

        // more ids than one statement takes, not in order, and one of them twice
        $contentIds = array_diff(range(3000, 1), [8]);
        self::assertSame(
            [
                [7, 1, self::GSW, 0, 'gsw-CH', 'Eis'],
                [7, 2, self::GSW, 0, 'gsw-CH', 'Zwöi'],
                [7, 2, self::NDS, 1, 'nds-DE', null],
                [2000, 1, self::GSW, 0, 'gsw-CH', null],
            ],
            array_map('array_values', $this->gateway->loadContentTranslations(array_merge($contentIds, [7])))
        );
        self::assertSame([], $this->gateway->loadContentTranslations([9]));
        self::assertSame([], $this->gateway->loadContentTranslations([]));
    }

    /**
     * MySQL and MariaDB refuse to compare texts of tables with different collations. The other databases do not know
     * this collation.
     *
     * @dataProvider providePlatforms
     */
    public function testCollationIsOnlyNamedOnMySql(
        AbstractPlatform $platform,
        string $locale
    ): void {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getExpressionBuilder')->willReturn(new ExpressionBuilder($connection));
        $connection->method('createQueryBuilder')->willReturnCallback(
            static function () use ($connection): QueryBuilder {
                return new QueryBuilder($connection);
            }
        );
        $statements = [];
        $connection->method('executeQuery')->willReturnCallback(
            static function (string $sql) use (&$statements): ArrayStatement {
                $statements[] = $sql;

                return new ArrayStatement([]);
            }
        );

        self::assertSame([], (new DoctrineDatabase($connection))->loadContentTranslations([7]));

        self::assertCount(1, $statements);
        self::assertStringContainsString(sprintf('AND n.content_translation = %s WHERE ', $locale), $statements[0]);
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function providePlatforms(): iterable
    {
        $withCollation = 'CONVERT(l.locale USING utf8mb4) COLLATE utf8mb4_general_ci';

        yield 'MySQL' => [new MySQL80Platform(), $withCollation];
        yield 'MariaDB' => [new MariaDb1027Platform(), $withCollation];
        yield 'PostgreSQL' => [new PostgreSqlPlatform(), 'l.locale'];
        yield 'SQLite' => [new SqlitePlatform(), 'l.locale'];
        yield 'Oracle' => [new OraclePlatform(), 'l.locale'];
        yield 'SQL Server' => [new SQLServer2012Platform(), 'l.locale'];
    }

    public function testLoadContentTypeTranslations(): void
    {
        $this->insertLanguages();
        $columns = ['contentclass_id', 'contentclass_version', 'language_id', 'name'];
        $this->insert(Gateway::CONTENT_TYPE_TABLE, $columns, [
            [2, 0, self::GSW, 'Artikel'],
            [1, 1, self::GSW, 'Ordner (Entwurf)'],
            [1, 0, self::GSW, 'Ordner'],
            [3, 0, self::GSW, 'Bild'],
        ]);

        self::assertSame(
            [
                [1, 0, self::GSW, 'gsw-CH', 'Ordner'],
                [1, 1, self::GSW, 'gsw-CH', 'Ordner (Entwurf)'],
                [2, 0, self::GSW, 'gsw-CH', 'Artikel'],
            ],
            array_map('array_values', $this->gateway->loadContentTypeTranslations([2, 1]))
        );
    }

    public function testLoadObjectStateTranslations(): void
    {
        $this->insertLanguages();
        $this->insert(Gateway::OBJECT_STATE_TABLE, ['owner_type', 'owner_id', 'language_id', 'name', 'description'], [
            [Gateway::OBJECT_STATE, 1, self::NDS, 'Apen', 'Text'],
            [Gateway::OBJECT_STATE, 1, self::GSW, 'Offe', null],
            [Gateway::OBJECT_STATE_GROUP, 1, self::GSW, 'Gruppe', ''],
        ]);

        self::assertSame(
            [
                ['owner_id' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Offe', 'description' => ''],
                ['owner_id' => 1, 'language_id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Apen', 'description' => 'Text'],
            ],
            $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE, [1, 2])
        );
        self::assertSame(
            [['owner_id' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Gruppe', 'description' => '']],
            $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, [1])
        );
    }

    /**
     * @dataProvider provideDataForInsertLanguage
     */
    public function testInsertLanguage(
        ?string $lastId,
        int $expectedId
    ): void {
        $this->insert('ezsite_data', ['name', 'value'], [['exp-extra-languages', 'enabled']]);
        if ($lastId !== null) {
            $this->insert('ezsite_data', ['name', 'value'], [[Gateway::LAST_ID_NAME, $lastId]]);
        }

        self::assertSame($expectedId, $this->gateway->insertLanguage($this->createLanguage('gsw-CH')));
        self::assertSame(
            [['id' => $expectedId, 'locale' => 'gsw-CH', 'name' => 'Name of gsw-CH', 'disabled' => 0]],
            $this->gateway->loadLanguages()
        );
        self::assertSame((string)$expectedId, $this->getLastId());

        // The id of a removed language is not used again
        $this->gateway->deleteLanguage($expectedId);
        self::assertSame([], $this->gateway->loadLanguages());
        self::assertSame($expectedId + 2, $this->gateway->insertLanguage($this->createLanguage('gsw-CH')));
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForInsertLanguage(): iterable
    {
        yield [null, 1000000001];
        yield ['1000000001', 1000000003];
        yield ['1000000007', 1000000009];
        yield ['1073741823', 1073741827];
    }

    public function testInsertLanguageSkipsRowsLeftByARemovedLanguage(): void
    {
        $this->insert('ezsite_data', ['name', 'value'], [['exp-extra-languages', 'enabled']]);
        $this->insert(Gateway::CONTENT_TABLE, ['contentobject_id', 'version', 'language_id', 'is_edited'], [
            [7, 1, 1000000011, 0],
        ]);

        self::assertSame(1000000013, $this->gateway->insertLanguage($this->createLanguage('gsw-CH')));
    }

    public function testInsertLanguageRefusesALanguageThatExists(): void
    {
        $this->insertLanguages();
        $this->insert('ezsite_data', ['name', 'value'], [['exp-extra-languages', 'enabled']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Another language was added at the same time. Please try again.');
        $this->gateway->insertLanguage($this->createLanguage('gsw-CH'));
    }

    public function testInsertLanguageWaitsUntilTheLanguagesAreSwitchedOn(): void
    {
        $this->insert('ezsite_data', ['name', 'value'], [['exp-extra-languages', 'pending']]);

        try {
            $this->gateway->insertLanguage($this->createLanguage('gsw-CH'));
            self::fail('The language was added');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not switched on completely yet', $e->getMessage());
        }
        self::assertSame([], $this->gateway->loadLanguages());
        self::assertNull($this->getLastId());
    }

    public function testUpdateLanguage(): void
    {
        $this->insertLanguages();
        $language = $this->createLanguage('gsw-CH');
        $language->id = self::GSW;
        $language->isEnabled = false;
        $this->gateway->updateLanguage($language);

        self::assertSame(
            [
                ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Name of gsw-CH', 'disabled' => 1],
                ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 1],
            ],
            $this->gateway->loadLanguages()
        );
    }

    /**
     * @param array<string, int|string> $row
     *
     * @dataProvider provideDataForIsLanguageUsed
     */
    public function testIsLanguageUsed(
        string $table,
        array $row
    ): void {
        $this->insertLanguages();
        self::assertFalse($this->gateway->isLanguageUsed(self::GSW));

        $this->getDatabaseConnection()->insert($table, $row);
        self::assertTrue($this->gateway->isLanguageUsed(self::GSW));
        self::assertFalse($this->gateway->isLanguageUsed(self::NDS));
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForIsLanguageUsed(): iterable
    {
        yield [Gateway::CONTENT_TABLE, ['contentobject_id' => 7, 'version' => 1, 'language_id' => self::GSW]];
        yield [Gateway::CONTENT_TYPE_TABLE, ['contentclass_id' => 7, 'contentclass_version' => 1, 'language_id' => self::GSW, 'name' => 'A']];
        yield [Gateway::OBJECT_STATE_TABLE, ['owner_type' => 1, 'owner_id' => 7, 'language_id' => self::GSW, 'name' => 'A']];
        yield [Gateway::URL_ALIAS_TABLE, ['parent' => 0, 'text_md5' => 'a', 'language_id' => self::GSW, 'text' => 'a']];
    }

    public function testContentTranslationsAreSaved(): void
    {
        $this->insertLanguages();
        $this->gateway->replaceContentTranslations(8, 1, [self::GSW => false]);
        $this->gateway->replaceContentTranslations(7, 1, [self::GSW => false, self::NDS => true]);
        $this->gateway->replaceContentTranslations(7, 2, [self::GSW => false, self::NDS => true]);
        $this->gateway->replaceContentTranslations(7, 2, [self::GSW => true]);
        self::assertSame(
            [[7, 1, self::GSW, 0], [7, 1, self::NDS, 1], [7, 2, self::GSW, 1], [8, 1, self::GSW, 0]],
            $this->getContentTranslations()
        );

        $this->gateway->deleteContentTranslations(7, null, self::GSW);
        self::assertSame([[7, 1, self::NDS, 1], [8, 1, self::GSW, 0]], $this->getContentTranslations());
        $this->gateway->deleteContentTranslations(7, 2);
        self::assertSame([[7, 1, self::NDS, 1], [8, 1, self::GSW, 0]], $this->getContentTranslations());
        $this->gateway->deleteContentTranslations(7);
        self::assertSame([[8, 1, self::GSW, 0]], $this->getContentTranslations());
    }

    /**
     * @return list<array{int, int, int, int}>
     */
    private function getContentTranslations(): array
    {
        return array_map(
            static function (array $row): array {
                return [$row['contentobject_id'], $row['version'], $row['language_id'], $row['is_edited']];
            },
            $this->gateway->loadContentTranslations([7, 8])
        );
    }

    public function testContentTypeTranslationsAreSaved(): void
    {
        $this->insertLanguages();
        $this->insert('ezcontentclass', ['id', 'version', 'identifier', 'remote_id'], [[7, 0, 'a', 'a'], [8, 0, 'b', 'b']]);
        $this->gateway->replaceContentTypeTranslations(8, 0, [self::GSW => 'Anders']);

        $this->gateway->replaceContentTypeTranslations(7, 1, [self::GSW => 'Alt', self::NDS => 'Olt']);
        $this->gateway->replaceContentTypeTranslations(7, 1, [self::GSW => 'Nöi']);
        self::assertSame([[7, 1, 'Nöi'], [8, 0, 'Anders']], $this->getContentTypeNames());

        $this->gateway->replaceContentTypeTranslations(7, 0, [self::NDS => 'Published before']);
        $this->gateway->moveContentTypeTranslations(7, 1, 0);
        self::assertSame([[7, 0, 'Nöi'], [8, 0, 'Anders']], $this->getContentTypeNames());

        $this->gateway->replaceContentTypeTranslations(7, 1, [self::GSW => 'Draft without a type']);
        $this->gateway->deleteTranslationsWithoutContentType();
        self::assertSame([[7, 0, 'Nöi'], [8, 0, 'Anders']], $this->getContentTypeNames());

        $this->gateway->replaceContentTypeTranslations(7, 0, []);
        self::assertSame([[8, 0, 'Anders']], $this->getContentTypeNames());
    }

    public function testObjectStateTranslationsAreSaved(): void
    {
        $this->insertLanguages();
        $this->gateway->replaceObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, 1, [
            self::GSW => ['name' => 'Gruppe', 'description' => ''],
        ]);
        $this->gateway->replaceObjectStateTranslations(Gateway::OBJECT_STATE, 1, [
            self::GSW => ['name' => 'Zue', 'description' => ''],
            self::NDS => ['name' => 'To', 'description' => ''],
        ]);
        $this->gateway->replaceObjectStateTranslations(Gateway::OBJECT_STATE, 1, [
            self::GSW => ['name' => 'Offe', 'description' => 'Text'],
        ]);

        self::assertSame(
            [['owner_id' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Offe', 'description' => 'Text']],
            $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE, [1])
        );
        $this->gateway->replaceObjectStateTranslations(Gateway::OBJECT_STATE, 1, []);
        self::assertSame([], $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE, [1]));
        self::assertCount(1, $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, [1]));
    }

    /**
     * @return list<array{int, int, string}>
     */
    private function getContentTypeNames(): array
    {
        return array_map(
            static function (array $row): array {
                return [$row['contentclass_id'], $row['contentclass_version'], $row['name']];
            },
            $this->gateway->loadContentTypeTranslations([7, 8])
        );
    }

    private function getLastId(): ?string
    {
        $value = $this->getDatabaseConnection()->fetchOne(
            'SELECT value FROM ezsite_data WHERE name = ?',
            [Gateway::LAST_ID_NAME]
        );

        return $value === false ? null : (string)$value;
    }

    private function createLanguage(string $languageCode): Language
    {
        return new Language(['languageCode' => $languageCode, 'name' => 'Name of ' . $languageCode, 'isEnabled' => true]);
    }

    private function insertLanguages(): void
    {
        $this->insert(Gateway::LANGUAGE_TABLE, ['id', 'locale', 'name', 'disabled'], [
            [self::NDS, 'nds-DE', 'Plattdeutsch', 1],
            [self::GSW, 'gsw-CH', 'Schwiizerdütsch', 0],
        ]);
    }

    /**
     * @param list<string> $columns
     * @param list<list<int|string|null>> $rows
     */
    private function insert(
        string $table,
        array $columns,
        array $rows
    ): void {
        foreach ($rows as $row) {
            $this->getDatabaseConnection()->insert($table, array_combine($columns, $row) ?: []);
        }
    }
}
