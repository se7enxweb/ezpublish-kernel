<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Connection;
use eZ\Bundle\EzPublishCoreBundle\EzPublishCoreBundle;
use eZ\Bundle\EzPublishLegacySearchEngineBundle\EzPublishLegacySearchEngineBundle;
use eZ\Publish\API\Repository\ContentService;
use eZ\Publish\API\Repository\ContentTypeService;
use eZ\Publish\API\Repository\LocationService;
use eZ\Publish\API\Repository\PermissionResolver;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\SearchService;
use eZ\Publish\API\Repository\UserService;
use eZ\Publish\Core\FieldType\Null\Type as NullType;
use eZ\Publish\Core\FieldType\Unindexed;
use eZ\Publish\Core\Persistence\Legacy\Content\FieldValue\Converter\NullConverter;
use EzSystems\DoctrineSchema\Database\DbPlatform\PostgreSqlDbPlatform;
use EzSystems\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use EzSystems\DoctrineSchemaBundle\DoctrineSchemaBundle;
use EzSystems\PlatformInstallerBundle\EzSystemsPlatformInstallerBundle;
use FOS\JsRoutingBundle\FOSJsRoutingBundle;
use JMS\TranslationBundle\JMSTranslationBundle;
use League\Flysystem\Adapter\NullAdapter as NullFilesystemAdapter;
use Liip\ImagineBundle\LiipImagineBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestMatcher;
use Symfony\Component\HttpKernel\Kernel;

/**
 * The platform on a database of Exponential.
 */
class TestKernel extends Kernel
{
    /** Field types of Exponential that the platform has no class for */
    private const OTHER_FIELD_TYPES = ['ezpackage', 'ezxmltext'];

    private const NO_CACHE = 'test.no_persistence_cache';

    private const SERVICES = [
        ContentService::class => 'ContentService',
        ContentTypeService::class => 'ContentTypeService',
        LocationService::class => 'LocationService',
        PermissionResolver::class => 'PermissionResolver',
        SearchService::class => 'SearchService',
        UserService::class => 'UserService',
    ];

    private const DATABASE_PLATFORMS = [
        'sqlite' => SqliteDbPlatform::class,
        'pgsql' => PostgreSqlDbPlatform::class,
    ];

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new SecurityBundle(),
            new TwigBundle(),
            new DoctrineBundle(),
            new EzPublishCoreBundle(),
            new EzPublishLegacySearchEngineBundle(),
            new JMSTranslationBundle(),
            new FOSJsRoutingBundle(),
            new LiipImagineBundle(),
            new DoctrineSchemaBundle(),
            new EzSystemsPlatformInstallerBundle(),
        ];
    }

    public function getCacheDir(): string
    {
        return $this->getTemporaryDir() . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->getTemporaryDir() . '/log';
    }

    private function getTemporaryDir(): string
    {
        return sys_get_temp_dir() . '/exponential-test-kernel/' . md5(serialize(getenv()) . static::class);
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $this->loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setDefinition('logger', new Definition(NullLogger::class))->setPublic(true);
            // Without a project there is no directory for files
            $container->setDefinition('ezpublish.core.io.flysystem.default_adapter', new Definition(NullFilesystemAdapter::class));
            // Of the cache bundle, which the tests do not need
            $container->setDefinition('fos_http_cache.user_context.request_matcher', new Definition(RequestMatcher::class));
            $container->setAlias('test.' . Repository::class, 'ezpublish.api.repository')->setPublic(true);
            // As the packages of a complete platform do it, for the commands that ask for them by class
            $container->setAlias(Repository::class, 'ezpublish.api.repository');
            foreach (self::SERVICES as $class => $name) {
                $container->setDefinition($class, new Definition($class))
                    ->setFactory([new Reference('ezpublish.api.repository'), 'get' . $name]);
            }
            $container->setAlias('test.' . Connection::class, 'ezpublish.persistence.connection')->setPublic(true);
        });
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('kernel.secret', 'test');
            $container->setParameter('ezpublish.kernel.root_dir', dirname(__DIR__, 3));
            $container->setParameter('io_root_dir', '');
            $container->setParameter('storage_dir', '');
            $container->setParameter('webroot_dir', '');
            $container->setParameter('locale_fallback', 'en');
            $container->loadFromExtension('framework', [
                'secret' => '%kernel.secret%',
                'test' => true,
                'session' => ['storage_id' => 'session.storage.mock_file'],
                'router' => ['resource' => __DIR__ . '/_fixtures/routes.yaml'],
                'templating' => ['engines' => ['twig']],
                'translator' => ['fallbacks' => ['en']],
                'fragments' => null,
                'validation' => null,
                'assets' => null,
            ]);
            $container->loadFromExtension('security', [
                'providers' => ['default' => ['id' => 'ezpublish.security.user_provider']],
                'firewalls' => ['main' => ['anonymous' => null]],
            ]);
            self::loadDatabase($container);

            foreach (self::OTHER_FIELD_TYPES as $identifier) {
                $container->setDefinition('test.field_type.' . $identifier, new Definition(NullType::class, [$identifier]))
                    ->addTag('ezpublish.fieldType', ['alias' => $identifier]);
                $container->setDefinition('test.converter.' . $identifier, new Definition(NullConverter::class))
                    ->addTag('ezpublish.storageEngine.legacy.converter', ['alias' => $identifier]);
                $container->setDefinition('test.indexable.' . $identifier, new Definition(Unindexed::class))
                    ->addTag('ezpublish.fieldType.indexable', ['alias' => $identifier]);
            }
            $container->setDefinition(self::NO_CACHE, new Definition(TagAwareAdapter::class, [new Definition(NullAdapter::class)]))
                ->setPublic(true);
            $container->loadFromExtension('ezpublish', [
                'siteaccess' => [
                    'default_siteaccess' => 'site',
                    'list' => ['site'],
                    'match' => null,
                ],
                'repositories' => [
                    'default' => ['storage' => null, 'search' => ['engine' => 'legacy', 'connection' => 'default']],
                ],
                'system' => [
                    'default' => [
                        'cache_service_name' => self::NO_CACHE,
                        'languages' => ['eng-US'],
                    ],
                ],
            ]);
        });
    }

    private static function loadDatabase(ContainerBuilder $container): void
    {
        $platform = self::DATABASE_PLATFORMS[parse_url((string)getenv('DATABASE_URL'), PHP_URL_SCHEME)] ?? null;
        if ($platform !== null) {
            $container->setDefinition($platform, new Definition($platform))->addMethodCall(
                'setEventManager',
                [new Reference('doctrine.dbal.default_connection.event_manager')]
            );
        }
        $container->loadFromExtension('doctrine', [
            'dbal' => [
                'url' => '%env(DATABASE_URL)%',
                'logging' => false,
                'platform_service' => $platform,
            ],
        ]);
    }
}
