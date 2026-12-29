<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Regression;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Tests\BaseTest;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * Boots the real container: the state in the database reaches the services that save.
 */
final class ExtraLanguagesGuardTest extends BaseTest
{
    private const TABLE = 'ezsite_data';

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
        $this->setState(null);
        parent::tearDown();
    }

    public function testNothingIsSaved(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);

        $this->assertRefused(function (): void {
            $this->createFolder(['eng-GB' => 'Refused'], 2);
        });

        $languageService = $this->getRepository()->getContentLanguageService();
        $struct = $languageService->newLanguageCreateStruct();
        $struct->languageCode = 'gsw-CH';
        $struct->name = 'Swiss German';
        $this->assertRefused(static function () use ($languageService, $struct): void {
            $languageService->createLanguage($struct);
        });

        // Reading is safe
        $location = $this->getRepository()->getLocationService()->loadLocation(2);
        self::assertSame(2, $location->id);
    }

    public function testSavingWithoutTheState(): void
    {
        $this->setState(null);

        $folder = $this->createFolder(['eng-GB' => 'Saved'], 2);

        self::assertSame('Saved', $folder->getName());
        self::assertFalse(
            $this->getConnection()->fetchOne(
                'SELECT value FROM ' . self::TABLE . ' WHERE name = ?',
                [ExtraLanguagesGuard::PLATFORM_NAME]
            ),
            'This version does not know the languages from the 63rd on and must not say so'
        );
    }

    private function assertRefused(callable $save): void
    {
        try {
            $save();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());

            return;
        }
        self::fail('It was saved');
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
        $validUntil = new ReflectionProperty(ExtraLanguagesGuard::class, 'validUntil');
        $validUntil->setAccessible(true);
        $validUntil->setValue($container->get('ezpublish.persistence.legacy.extra_languages_guard'), 0);
    }

    private function getConnection(): Connection
    {
        return $this->getRawDatabaseConnection();
    }
}
