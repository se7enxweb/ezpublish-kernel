<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Repository\Values\User\UserReference;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The database does not say for a while whether the website has more than 62 languages.
 */
final class UnreadableStateTest extends TestCase
{
    private const CONTENT_ID = 700001;

    protected static function getKernelClass(): string
    {
        return SavingCachingTestKernel::class;
    }

    protected function setUp(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        $database = new ExponentialDatabase($this->getConnection(), $directory);
        $database->create();
        $database->insert(require __DIR__ . '/_fixtures/extra_languages.php');
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:languages:prepare'));
        $command->execute([]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        $this->startAgain();
    }

    protected function tearDown(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $directory))->drop();
        }
        parent::tearDown();
    }

    public function testNothingIncompleteStaysInTheCache(): void
    {
        $languages = $this->loadLanguageCodes();
        self::assertContains('gsw-CH', $languages);

        // The table is there, and reading it fails
        $this->startAgain();
        $this->getConnection()->executeStatement('ALTER TABLE ezsite_data RENAME TO kept_site_data');
        $this->getConnection()->executeStatement('CREATE TABLE ezsite_data (other INTEGER)');
        foreach (['loadLanguageCodes', 'saveLanguage'] as $method) {
            try {
                $this->$method();
                self::fail('Went on without knowing the languages');
            } catch (RuntimeException $e) {
                self::assertStringContainsString(ExtraLanguagesGuard::UNREADABLE_MESSAGE, $this->getMessages($e));
            }
        }

        $this->getConnection()->executeStatement('DROP TABLE ezsite_data');
        $this->getConnection()->executeStatement('ALTER TABLE kept_site_data RENAME TO ezsite_data');
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame($languages, $this->loadLanguageCodes());
    }

    public function testAnswerInTheCacheIsUsedWhileTheTableFails(): void
    {
        $languages = $this->loadLanguageCodes();
        $this->getConnection()->executeStatement('ALTER TABLE ezsite_data RENAME TO kept_site_data');
        $this->getConnection()->executeStatement('CREATE TABLE ezsite_data (other INTEGER)');
        self::ensureKernelShutdown();
        self::bootKernel();

        self::assertSame($languages, $this->loadLanguageCodes());
    }

    public function testADatabaseWithoutTheTable(): void
    {
        $this->getConnection()->executeStatement('DROP TABLE ezsite_data');

        self::assertNotContains('gsw-CH', $this->loadLanguageCodes());
        $this->saveLanguage();
    }

    private function startAgain(): void
    {
        $cache = self::getContainer()->get(SavingCachingTestKernel::CACHE);
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    /**
     * @return string[]
     */
    private function loadLanguageCodes(): array
    {
        $content = $this->getRepository()->getContentService()->loadContentInfo(self::CONTENT_ID);
        $codes = array_values($this->getRepository()->getContentService()->loadVersionInfo($content)->languageCodes);
        sort($codes);

        return $codes;
    }

    private function saveLanguage(): void
    {
        $service = $this->getRepository()->getContentLanguageService();
        $create = $service->newLanguageCreateStruct();
        $create->languageCode = 'nds-DE';
        $create->name = 'Plattdeutsch';
        $service->createLanguage($create);
    }

    private function getMessages(\Throwable $e): string
    {
        $messages = $e->getMessage();
        while (($e = $e->getPrevious()) !== null) {
            $messages .= "\n" . $e->getMessage();
        }

        return $messages;
    }

    private function getRepository(): Repository
    {
        $repository = self::getContainer()->get('test.' . Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(new UserReference(14));

        return $repository;
    }

    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
