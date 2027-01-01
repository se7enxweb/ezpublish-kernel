<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Regression;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use eZ\Publish\API\Repository\Tests\BaseTest;
use eZ\Publish\API\Repository\Values\Content\Content;
use eZ\Publish\API\Repository\Values\Content\Query;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\SortClause;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use ReflectionProperty;

/**
 * Reads what Exponential stores for languages from the 63rd on. The rows are written here as Exponential writes them,
 * because the platform refuses to save next to them.
 */
final class ExtraLanguagesReadingTest extends BaseTest
{
    private const GSW = 1000000001;
    private const NDS = 1000000003;

    /**
     * @var int
     */
    private $contentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getRepository();

        $connection = $this->getConnection();
        $this->contentId = (int)$connection->fetchOne(
            'SELECT contentobject_id FROM ezcontentobject_tree WHERE node_id = ?',
            [2]
        );
        $content = $connection->fetchAssociative(
            'SELECT current_version, contentclass_id FROM ezcontentobject WHERE id = ?',
            [$this->contentId]
        );
        self::assertIsArray($content);
        $version = (int)$content['current_version'];

        foreach ([[self::GSW, 'gsw-CH', 'Schwiizerdütsch'], [self::NDS, 'nds-DE', 'Plattdeutsch']] as [$id, $code, $name]) {
            $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => $id, 'locale' => $code, 'name' => $name]);
            $connection->insert(Gateway::CONTENT_TABLE, [
                'contentobject_id' => $this->contentId,
                'version' => $version,
                'language_id' => $id,
                'is_edited' => $id === self::NDS ? 1 : 0,
            ]);
            $connection->insert('ezcontentobject_name', [
                'contentobject_id' => $this->contentId,
                'content_version' => $version,
                'content_translation' => $code,
                'real_translation' => $code,
                'language_id' => 0,
                'name' => 'Name ' . $code,
            ]);
            $connection->insert(Gateway::CONTENT_TYPE_TABLE, [
                'contentclass_id' => (int)$content['contentclass_id'],
                'contentclass_version' => 0,
                'language_id' => $id,
                'name' => 'Type ' . $code,
            ]);
            foreach ([Gateway::OBJECT_STATE, Gateway::OBJECT_STATE_GROUP] as $ownerType) {
                $connection->insert(Gateway::OBJECT_STATE_TABLE, [
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerType === Gateway::OBJECT_STATE ? 1 : 2,
                    'language_id' => $id,
                    'name' => 'State ' . $code,
                ]);
            }

            $fields = $connection->fetchAllAssociative(
                'SELECT * FROM ezcontentobject_attribute WHERE contentobject_id = ? AND version = ? AND language_id > 0',
                [$this->contentId, $version]
            );
            foreach ($fields as $field) {
                // Far from the next numbers of the sequence on PostgreSQL
                $field['id'] = 1000 + (int)$connection->fetchOne('SELECT MAX(id) FROM ezcontentobject_attribute');
                $field['language_id'] = 0;
                $field['language_code'] = $code;
                if ($field['data_type_string'] === 'ezstring') {
                    $field['data_text'] = 'Text ' . $code;
                }
                $connection->insert('ezcontentobject_attribute', $field);
            }
        }
    }

    protected function tearDown(): void
    {
        // The tables are not in the data that every test starts with
        foreach (Gateway::TABLES as $table) {
            $this->getConnection()->executeStatement('DELETE FROM ' . $table);
        }
        $this->setState(null);
        parent::tearDown();
    }

    public function testLanguages(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $languageService = $this->getRepository(false)->getContentLanguageService();

        $languages = [];
        foreach ($languageService->loadLanguages() as $language) {
            $languages[$language->languageCode] = $language->id;
        }
        self::assertGreaterThan(2, count($languages));
        self::assertSame(self::GSW, $languages['gsw-CH']);
        self::assertSame(self::NDS, $languages['nds-DE']);

        self::assertSame('Plattdeutsch', $languageService->loadLanguage('nds-DE')->name);
        self::assertSame('gsw-CH', $languageService->loadLanguageById(self::GSW)->languageCode);
        self::assertCount(2, array_values($languageService->loadLanguageListByCode(['eng-GB', 'gsw-CH'])));
        self::assertCount(2, array_values($languageService->loadLanguageListById([$languages['eng-GB'], self::GSW])));
    }

    public function testContent(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $contentService = $this->getRepository(false)->getContentService();

        $this->assertContent($contentService->loadContent($this->contentId));
        $contentInfo = $contentService->loadContentInfo($this->contentId);
        foreach ($contentService->loadContentListByContentInfo([$contentInfo]) as $contentId => $content) {
            self::assertSame($this->contentId, $contentId);
            $this->assertContent($content);
        }
        self::assertContains('gsw-CH', $contentService->loadVersionInfo($contentInfo)->languageCodes);
        $versions = array_values($contentService->loadVersions($contentInfo));
        self::assertNotEmpty($versions);
        self::assertContains('gsw-CH', end($versions)->languageCodes);

        $inOneLanguage = $contentService->loadContent($this->contentId, ['gsw-CH'], null, false);
        self::assertSame(['gsw-CH'], array_values(array_unique(array_map(
            static function ($field): string {
                return $field->languageCode;
            },
            array_values($inOneLanguage->getFields())
        ))));
        self::assertSame('Text gsw-CH', (string)$inOneLanguage->getFieldValue('name', 'gsw-CH'));
    }

    /**
     * Databases that were upgraded over the years have tables with different collations. MySQL and MariaDB refuse to
     * compare their texts, the other databases have nothing to change here.
     */
    public function testContentWithNamesInAnotherCollation(): void
    {
        $connection = $this->getConnection();
        $hasCollations = $connection->getDatabasePlatform() instanceof MySqlPlatform;
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        if ($hasCollations) {
            // In place of the table for this connection. Changing the table itself would end the transaction of the test.
            $connection->executeStatement(sprintf(
                'CREATE TEMPORARY TABLE %1$s (content_translation VARCHAR(20) CHARACTER SET utf8mb4'
                . ' COLLATE utf8mb4_general_ci NOT NULL) SELECT * FROM %1$s',
                'ezcontentobject_name'
            ));
        }
        try {
            $this->assertContent($this->getRepository(false)->getContentService()->loadContent($this->contentId));
        } finally {
            if ($hasCollations) {
                $connection->executeStatement('DROP TEMPORARY TABLE ' . 'ezcontentobject_name');
            }
        }
    }

    /**
     * A language without a bit has no place in the comparison: the languages next to it keep theirs.
     */
    public function testSearchKeepsTheOrderOfTheOtherLanguages(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $this->createFolder(['eng-US' => 'B', 'ger-DE' => 'X'], 2);
        $this->createFolder(['eng-US' => 'A', 'ger-DE' => 'Y'], 2);
        $searchService = $this->getRepository(false)->getSearchService();

        $query = new Query([
            'filter' => new Criterion\Field('name', Criterion\Operator::IN, ['A', 'B', 'X', 'Y']),
            'sortClauses' => [new SortClause\Field('folder', 'name')],
        ]);
        $find = static function (array $languages) use ($searchService, $query): array {
            return array_map(
                static function ($hit): ?string {
                    return $hit->valueObject instanceof Content ? $hit->valueObject->getName('eng-US') : null;
                },
                $searchService->findContent($query, ['languages' => $languages, 'useAlwaysAvailable' => false])->searchHits
            );
        };

        self::assertSame(['A', 'B'], $find(['eng-US', 'ger-DE']));
        self::assertSame(['B', 'A'], $find(['ger-DE', 'eng-US']));
        foreach ([['gsw-CH', 'ger-DE', 'eng-US'], ['ger-DE', 'gsw-CH', 'eng-US'], ['ger-DE', 'eng-US', 'gsw-CH']] as $languages) {
            self::assertSame(['B', 'A'], $find($languages), implode(', ', $languages));
        }
    }

    /**
     * Exponential does not add a code twice. Should a database have it all the same, the language with a bit counts.
     */
    public function testACodeInBothTablesIsOneLanguage(): void
    {
        $connection = $this->getConnection();
        // Not with the services: they would keep the answer from before the state is set
        $row = $connection->fetchAssociative(
            'SELECT l.id, l.locale, o.current_version FROM ezcontentobject o '
            . 'INNER JOIN ezcontent_language l ON l.id = o.initial_language_id WHERE o.id = ?',
            [$this->contentId]
        );
        self::assertIsArray($row);
        $code = $row['locale'];
        $connection->insert(Gateway::LANGUAGE_TABLE, ['id' => 1000000005, 'locale' => $code, 'name' => 'Twice']);
        $connection->insert(Gateway::CONTENT_TABLE, [
            'contentobject_id' => $this->contentId,
            'version' => (int)$row['current_version'],
            'language_id' => 1000000005,
        ]);
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);
        $contentService = $this->getRepository(false)->getContentService();
        $contentInfo = $contentService->loadContentInfo($this->contentId);

        $ids = [];
        foreach ($this->getRepository(false)->getContentLanguageService()->loadLanguages() as $language) {
            $ids[$language->languageCode][] = $language->id;
        }
        self::assertSame([(int)$row['id']], $ids[$code]);

        $versions = [
            $contentService->loadVersionInfo($contentInfo),
            $contentService->loadContent($this->contentId)->getVersionInfo(),
        ];
        foreach ($versions as $version) {
            $codes = array_values($version->languageCodes);
            self::assertContains('gsw-CH', $codes);
            self::assertSame(array_unique($codes), $codes);
        }
    }

    public function testContentTypeAndStates(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);

        $contentInfo = $this->getRepository(false)->getContentService()->loadContentInfo($this->contentId);
        $contentType = $this->getRepository(false)->getContentTypeService()->loadContentType($contentInfo->contentTypeId);
        self::assertContains('gsw-CH', $contentType->languageCodes);
        self::assertSame('Type gsw-CH', $contentType->getName('gsw-CH'));

        $objectStateService = $this->getRepository(false)->getObjectStateService();
        $group = $objectStateService->loadObjectStateGroup(2);
        self::assertContains('nds-DE', $group->languageCodes);
        self::assertSame('State nds-DE', $group->getName('nds-DE'));
        $states = array_values($objectStateService->loadObjectStates($group));
        self::assertContains('gsw-CH', $states[0]->languageCodes);
        self::assertSame('State gsw-CH', $states[0]->getName('gsw-CH'));
        self::assertSame('State gsw-CH', $objectStateService->loadObjectState(1)->getName('gsw-CH'));
    }

    /**
     * Without the state in the database nothing asks for the tables, whatever is in them.
     *
     * @dataProvider provideDataForNothingChangesWithoutTheState
     */
    public function testNothingChangesWithoutTheState(?string $state): void
    {
        $this->setState($state);

        foreach ($this->getRepository(false)->getContentLanguageService()->loadLanguages() as $language) {
            self::assertLessThan(self::GSW, $language->id);
        }
        $content = $this->getRepository(false)->getContentService()->loadContent($this->contentId);
        self::assertNotContains('gsw-CH', $content->getVersionInfo()->languageCodes);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForNothingChangesWithoutTheState(): iterable
    {
        yield [null];
        yield ['disabled'];
    }

    private function assertContent(Content $content): void
    {
        $versionInfo = $content->getVersionInfo();
        self::assertSame(['gsw-CH', 'nds-DE'], array_slice(array_values($versionInfo->languageCodes), -2));
        self::assertSame('nds-DE', $versionInfo->initialLanguageCode);
        self::assertSame('Name gsw-CH', $versionInfo->getName('gsw-CH'));
        self::assertSame('Text nds-DE', (string)$content->getFieldValue('name', 'nds-DE'));
        self::assertNotContains($versionInfo->getContentInfo()->mainLanguageCode, ['gsw-CH', 'nds-DE']);
    }

    private function setState(?string $state): void
    {
        $connection = $this->getConnection();
        $connection->delete('ezsite_data', ['name' => ExtraLanguagesGuard::STATE_NAME]);
        if ($state !== null) {
            $connection->insert('ezsite_data', ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }
        $this->clearCaches();
    }

    /**
     * All tests share one container: the guard must read the state again.
     */
    private function clearCaches(): void
    {
        $validUntil = new ReflectionProperty(ExtraLanguagesGuard::class, 'validUntil');
        if (\PHP_VERSION_ID < 80100) {
            $validUntil->setAccessible(true);
        }
        $container = $this->getSetupFactory()->getServiceContainer();
        $validUntil->setValue($container->get('ezpublish.persistence.legacy.extra_languages_guard'), 0);
        // Clears the cache of the persistence layer
        $this->getSetupFactory()->getRepository(false);
    }

    private function getConnection(): Connection
    {
        return $this->getRawDatabaseConnection();
    }
}
