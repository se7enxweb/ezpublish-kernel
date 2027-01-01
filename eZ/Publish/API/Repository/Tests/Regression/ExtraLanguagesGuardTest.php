<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Regression;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Tests\BaseTest;
use eZ\Publish\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway as LanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\ObjectState\Gateway as ObjectStateGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Type\Gateway as TypeGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData;
use LogicException;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * Boots the real container: the state in the database reaches the services that save.
 */
final class ExtraLanguagesGuardTest extends BaseTest
{
    private const TABLE = 'ezsite_data';

    /**
     * What the guard of the container reads with, while a test has replaced it.
     *
     * @var \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\SiteData|null
     */
    private $siteData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getRepository();
    }

    /**
     * All tests share one container, so the next one must not find the answer of this one.
     */
    protected function tearDown(): void
    {
        $guard = $this->getSetupFactory()->getServiceContainer()->get('ezpublish.persistence.legacy.extra_languages_guard');
        if ($this->siteData !== null) {
            self::getGuardProperty('siteData')->setValue($guard, $this->siteData);
            $this->siteData = null;
        }
        $this->setState(null);
        parent::tearDown();
    }

    public function testNothingIsSavedWhileTheStateCannotBeRead(): void
    {
        $this->makeStateUnreadable();

        $this->assertRefused(function (): void {
            $this->createFolder(['eng-GB' => 'Refused'], 2);
        });

        $languageService = $this->getRepository(false)->getContentLanguageService();
        $struct = $languageService->newLanguageCreateStruct();
        $struct->languageCode = 'gsw-CH';
        $struct->name = 'Swiss German';
        $this->assertRefused(static function () use ($languageService, $struct): void {
            $languageService->createLanguage($struct);
        });
    }

    /**
     * @dataProvider provideDataForSaving
     */
    public function testSaving(?string $state): void
    {
        $this->setState($state);

        $folder = $this->createFolder(['eng-GB' => 'Saved'], 2);

        self::assertSame('Saved', $folder->getName());
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForSaving(): iterable
    {
        yield [null];
        yield [ExtraLanguagesGuard::STATE_PENDING];
        yield [ExtraLanguagesGuard::STATE_ENABLED];
    }

    /**
     * @param callable(object): mixed $save
     *
     * @dataProvider provideGateways
     */
    public function testEveryGatewayOfTheContainerRefuses(
        string $service,
        string $table,
        callable $save
    ): void {
        $this->makeStateUnreadable();
        $gateway = $this->getSetupFactory()->getServiceContainer()->get($service);
        self::assertIsObject($gateway);
        $rows = $this->getConnection()->fetchAllAssociative('SELECT * FROM ' . $table);
        self::assertNotEmpty($rows);

        $this->assertRefused(static function () use ($save, $gateway): void {
            $save($gateway);
        });

        self::assertEquals($rows, $this->getConnection()->fetchAllAssociative('SELECT * FROM ' . $table));
    }

    /**
     * @return iterable<string, array{string, string, callable}>
     */
    public static function provideGateways(): iterable
    {
        yield 'content' => [
            'ezpublish.persistence.legacy.content.gateway',
            'ezcontentobject',
            static function (ContentGateway $gateway): void {
                $gateway->deleteContent(4);
            },
        ];
        yield 'content type' => [
            'ezpublish.persistence.legacy.content_type.gateway',
            'ezcontentclass',
            static function (TypeGateway $gateway): void {
                $gateway->deleteType(1, 0);
            },
        ];
        yield 'language' => [
            'ezpublish.persistence.legacy.language.gateway',
            'ezcontent_language',
            static function (LanguageGateway $gateway): void {
                $gateway->deleteLanguage(2);
            },
        ];
        yield 'object state' => [
            'ezpublish.persistence.legacy.object_state.gateway',
            'ezcobj_state',
            static function (ObjectStateGateway $gateway): void {
                $gateway->deleteObjectState(1);
            },
        ];
        yield 'URL alias' => [
            'ezpublish.persistence.legacy.url_alias.gateway',
            'ezurlalias_ml',
            static function (UrlAliasGateway $gateway): void {
                $gateway->remove('eznode:2');
            },
        ];
    }

    private function assertRefused(callable $save): void
    {
        try {
            $save();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::UNREADABLE_MESSAGE, $e->getMessage());

            return;
        }
        self::fail('It was saved');
    }

    /**
     * The same failure for every database, without a change to its tables.
     */
    private function makeStateUnreadable(): void
    {
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('getDatabaseId')->willReturn('unreadable');
        $siteData->method('getValue')->willThrowException(new LogicException('The database is away'));

        // The guard of the container, which all gateways share
        $guard = $this->getSetupFactory()->getServiceContainer()->get('ezpublish.persistence.legacy.extra_languages_guard');
        self::assertInstanceOf(ExtraLanguagesGuard::class, $guard);
        if ($this->siteData === null) {
            $this->siteData = self::getGuardProperty('siteData')->getValue($guard);
        }
        self::getGuardProperty('siteData')->setValue($guard, $siteData);
        self::getGuardProperty('validUntil')->setValue($guard, 0);
    }

    private static function getGuardProperty(string $name): ReflectionProperty
    {
        $property = new ReflectionProperty(ExtraLanguagesGuard::class, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property;
    }

    private function setState(?string $state): void
    {
        $connection = $this->getConnection();
        $connection->delete(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME]);
        if ($state !== null) {
            $connection->insert(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }

        $container = $this->getSetupFactory()->getServiceContainer();
        $cache = $container->get('ezpublish.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
        self::getGuardProperty('validUntil')->setValue($container->get('ezpublish.persistence.legacy.extra_languages_guard'), 0);
    }

    private function getConnection(): Connection
    {
        return $this->getRawDatabaseConnection();
    }
}
