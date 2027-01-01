<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\Values\Content\Language;
use eZ\Publish\API\Repository\Values\Content\VersionInfo;
use eZ\Publish\Core\Repository\Values\User\UserReference;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Reads rows that an Exponential kernel wrote (_fixtures/extra_languages.php), not rows made for this test.
 *
 * An extra language is never the main language of content, a content type or an object state: Exponential refuses that.
 */
final class ExtraLanguagesTest extends TestCase
{
    /** Published in gsw-CH, and with a draft that is only in ita-IT: its language mask has no language at all */
    private const PUBLISHED = 700001;

    /** Translated by an import that writes the id of the extra language as the initial one of the version */
    private const IMPORTED = 700002;

    private const STATE_GROUP = 700001;

    /**
     * @var \Ibexa\Tests\Integration\SharedDatabase\ExponentialDatabase|null
     */
    private static $database;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        self::$database = new ExponentialDatabase(self::getConnection(), $directory);
        self::$database->create();
        /** @var array<string, list<array<string, int|float|string|null>>> $tables */
        $tables = require __DIR__ . '/_fixtures/extra_languages.php';
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                self::getConnection()->insert($table, $row);
            }
        }
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:languages:prepare'));
        $command->execute([]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        self::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== null) {
            self::bootKernel();
            (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
            self::ensureKernelShutdown();
            self::$database = null;
        }
        parent::tearDownAfterClass();
    }

    public function testVersions(): void
    {
        $contentService = $this->getRepository()->getContentService();

        $contentInfo = $contentService->loadContentInfo(self::PUBLISHED);
        self::assertSame('eng-US', $contentInfo->mainLanguageCode);
        self::assertSame(
            [
                1 => ['eng-US', ['eng-US']],
                2 => ['gsw-CH', ['eng-US', 'gsw-CH']],
                3 => ['ita-IT', ['ita-IT']],
            ],
            $this->getLanguages($contentService->loadVersions($contentInfo))
        );
        self::assertSame(
            [1 => ['eng-US', ['eng-US']], 2 => ['gsw-CH', ['eng-US', 'gsw-CH']]],
            $this->getLanguages($contentService->loadVersions($contentService->loadContentInfo(self::IMPORTED)))
        );
    }

    public function testContent(): void
    {
        $contentService = $this->getRepository()->getContentService();

        $published = $contentService->loadContent(self::PUBLISHED, Language::ALL);
        self::assertSame('Hoi', (string)$published->getFieldValue('name', 'gsw-CH'));
        self::assertSame(['eng-US' => 'Hello', 'gsw-CH' => 'Hoi'], $published->getVersionInfo()->getNames());

        $draft = $contentService->loadContent(self::PUBLISHED, Language::ALL, 3);
        self::assertSame('Ciao', (string)$draft->getFieldValue('name', 'ita-IT'));

        self::assertSame(
            'Importiert',
            (string)$contentService->loadContent(self::IMPORTED, Language::ALL)->getFieldValue('name', 'gsw-CH')
        );
    }

    /**
     * One such content must not break the list it is in.
     */
    public function testLists(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $ids = [self::PUBLISHED, self::IMPORTED];

        $names = [];
        foreach ($contentService->loadContentListByContentInfo(array_map([$contentService, 'loadContentInfo'], $ids)) as $content) {
            $names[$content->id] = $content->getName('gsw-CH');
        }
        self::assertSame([self::PUBLISHED => 'Hoi', self::IMPORTED => 'Importiert'], $names);
    }

    public function testContentTypeAndObjectState(): void
    {
        $repository = $this->getRepository();
        $folder = $repository->getContentTypeService()->loadContentTypeByIdentifier('folder');
        self::assertSame('eng-US', $folder->mainLanguageCode);
        self::assertSame('Ordner uf Schwiizerdütsch', $folder->getName('gsw-CH'));

        $stateService = $repository->getObjectStateService();
        $group = $stateService->loadObjectStateGroup(self::STATE_GROUP);
        self::assertSame('eng-US', $group->mainLanguageCode);
        self::assertSame('Prüefig', $group->getName('gsw-CH'));
        $states = array_values($stateService->loadObjectStates($group));
        self::assertCount(1, $states);
        self::assertSame('Offe', $states[0]->getName('gsw-CH'));
        self::assertSame('Open', $states[0]->getName('eng-US'));
    }

    /**
     * @param iterable<VersionInfo> $versions
     *
     * @return array<int, array{string, list<string>}> initial language and all languages by version number
     */
    private function getLanguages(iterable $versions): array
    {
        $languages = [];
        foreach ($versions as $version) {
            $codes = array_values($version->languageCodes);
            sort($codes);
            $languages[$version->versionNo] = [$version->initialLanguageCode, $codes];
        }
        ksort($languages);

        return $languages;
    }

    private function getRepository(): Repository
    {
        $repository = self::getContainer()->get('test.' . Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(new UserReference(14));

        return $repository;
    }

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
