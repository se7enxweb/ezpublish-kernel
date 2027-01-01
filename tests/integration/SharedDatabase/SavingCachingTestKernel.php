<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Saves on a website with more than 62 languages, with a cache that outlives the request.
 */
final class SavingCachingTestKernel extends TestKernel implements CompilerPassInterface
{
    public const CACHE = 'test.persistence_cache';

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('ezpublish.persistence.legacy.extra_languages_guard')->setArgument('$isSavingSupported', true);
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $files = new Definition(FilesystemAdapter::class, ['', 0, '%kernel.cache_dir%/persistence']);
            $container->setDefinition(self::CACHE, new Definition(TagAwareAdapter::class, [$files]))->setPublic(true);
            $container->loadFromExtension('ezpublish', [
                'system' => ['default' => ['cache_service_name' => self::CACHE]],
            ]);
        });
    }
}
