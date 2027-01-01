<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Exceptions\NotFoundException;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\Values\Content\Location;
use eZ\Publish\API\Repository\Values\Content\URLAlias;
use eZ\Publish\Core\Repository\Values\User\UserReference;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * URL aliases on a website where Exponential keeps more than 62 languages, through the services of the repository.
 */
final class ExtraLanguageUrlAliasesTest extends TestCase
{
    private const ROOT = 2;
    private const HELLO = 700001;
    private const IMPORT = 700002;

    /** The languages of a page in Swiss German */
    private const LANGUAGES = ['gsw-CH', 'eng-US'];

    protected static function getKernelClass(): string
    {
        return SwissGermanTestKernel::class;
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
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $directory))->drop();
        }
        parent::tearDown();
    }

    public function testAddressesOfALocation(): void
    {
        // The data of a new installation has places, one in another, without anything below them
        do {
            $count = $this->getRepository()->getURLAliasService()->deleteCorruptedUrlAliases();
        } while ($count > 0);
        [$hello, $import] = $this->createLocations();

        $this->assertLeadsTo($hello, ['Hoi', 'Hello']);
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import', 'Hello/Importiert', 'Hoi/Import']);
        self::assertSame('/Hoi/Importiert', $this->getPath($import, self::LANGUAGES));
        self::assertSame('/Hello/Import', $this->getPath($import, ['eng-US']));
        self::assertSame('/Hello/Import', $this->getPath($import, ['ita-IT', 'eng-US']));

        // Saved again, nothing changes
        $rows = $this->loadRows();
        $service = $this->getRepository()->getURLAliasService();
        $service->refreshSystemUrlAliasesForLocation($hello);
        $service->refreshSystemUrlAliasesForLocation($import);
        self::assertSame($rows, $this->loadRows());
        self::assertSame(0, $service->deleteCorruptedUrlAliases());
        self::assertSame($rows, $this->loadRows());
    }

    public function testMove(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();

        $service->moveSubtree($import, $service->loadLocation(self::ROOT));
        $import = $service->loadLocation($import->id);
        $this->assertLeadsTo($import, ['Importiert', 'Import']);
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import'], true);
        self::assertSame('/Importiert', $this->getPath($import, self::LANGUAGES));

        // What is below a location goes with it
        $service->moveSubtree($hello, $import);
        $service->moveSubtree($import, $service->loadLocation(5));
        $users = $this->getPath($service->loadLocation(5), ['eng-US']);
        self::assertSame($users . '/Importiert/Hoi', $this->getPath($service->loadLocation($hello->id), self::LANGUAGES));
        $this->assertLeadsTo($hello, [$users . '/Importiert/Hoi', $users . '/Import/Hello']);
        $this->assertLeadsTo($hello, ['Importiert/Hoi', 'Hoi'], true);
    }

    public function testSwap(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();
        $service->moveSubtree($import, $service->loadLocation(self::ROOT));

        $service->swapLocation($service->loadLocation($hello->id), $service->loadLocation($import->id));
        $this->assertLeadsTo($import, ['Hoi', 'Hello']);
        $this->assertLeadsTo($hello, ['Importiert', 'Import']);
        self::assertSame('/Hoi', $this->getPath($service->loadLocation($import->id), self::LANGUAGES));
        self::assertSame('/Importiert', $this->getPath($service->loadLocation($hello->id), self::LANGUAGES));
    }

    public function testCopy(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();

        $copy = $service->copySubtree($hello, $service->loadLocation(5));
        $users = $this->getPath($service->loadLocation(5), ['eng-US']);
        $this->assertLeadsTo($copy, [$users . '/Hoi', $users . '/Hello']);
        $children = $service->loadLocationChildren($copy)->locations;
        self::assertCount(1, $children);
        foreach ($children as $child) {
            $this->assertLeadsTo($child, [$users . '/Hoi/Importiert', $users . '/Hello/Import']);
        }
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import']);
    }

    public function testCustomAliases(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getURLAliasService();

        $alias = $service->createUrlAlias($hello, '/gruezi/mitenand', 'gsw-CH', true);
        self::assertSame(['/gruezi/mitenand', ['gsw-CH']], [$alias->path, $alias->languageCodes]);
        $service->createUrlAlias($import, '/gruezi/mitenand/inhalt', 'gsw-CH');
        $service->createGlobalUrlAlias('module:/user/login', '/aamelde', 'gsw-CH');
        self::assertEquals($alias, $service->load($alias->id));
        self::assertTrue($service->lookup('/gruezi/mitenand', 'gsw-CH')->forward);
        self::assertSame($hello->id, (int)$service->lookup('/gruezi/mitenand')->destination);
        self::assertSame(['/aamelde'], $this->getPaths($service->listGlobalAliases('gsw-CH')));
        self::assertSame([], $this->getPaths($service->listGlobalAliases('ita-IT')));
        self::assertSame(
            ['/gruezi/mitenand'],
            $this->getPaths($service->listLocationAliases($hello, true, 'gsw-CH', false, self::LANGUAGES))
        );

        $service->removeAliases([$alias]);
        self::assertSame($import->id, (int)$service->lookup('/gruezi/mitenand/inhalt')->destination);
    }

    public function testDelete(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getURLAliasService();
        $service->createUrlAlias($hello, '/gruezi', 'gsw-CH');

        $this->getRepository()->getLocationService()->deleteLocation($import);
        $this->assertLeadsTo($hello, ['Hoi', 'gruezi']);
        try {
            $service->lookup('/Hoi/Importiert');
            self::fail('Nothing is there any more');
        } catch (NotFoundException $e) {
        }

        $this->getRepository()->getLocationService()->deleteLocation($hello);
        self::assertSame([], $this->loadRows());
    }

    protected function assertPostConditions(): void
    {
        self::assertSame([], $this->fetch('SELECT * FROM ezurlalias_ml WHERE lang_mask > 7'));
        self::assertSame([], $this->fetch(
            'SELECT text FROM exp_urlalias WHERE parent <> 0'
            . ' AND parent NOT IN (SELECT id FROM ezurlalias_ml) AND parent NOT IN (SELECT id FROM exp_urlalias)'
        ));
        self::assertSame([], $this->fetch(
            'SELECT text FROM exp_urlalias WHERE is_original = 1 AND is_alias = 0'
            . ' AND id NOT IN (SELECT id FROM ezurlalias_ml)'
        ));
    }

    /**
     * @return array{Location, Location} the second one is below the first one
     */
    private function createLocations(): array
    {
        $service = $this->getRepository()->getLocationService();
        $contentService = $this->getRepository()->getContentService();
        $hello = $service->createLocation(
            $contentService->loadContentInfo(self::HELLO),
            $service->newLocationCreateStruct(self::ROOT)
        );
        $import = $service->createLocation(
            $contentService->loadContentInfo(self::IMPORT),
            $service->newLocationCreateStruct($hello->id)
        );

        return [$hello, $import];
    }

    /**
     * @param list<string> $paths
     */
    private function assertLeadsTo(
        Location $location,
        array $paths,
        bool $isHistory = false
    ): void {
        foreach ($paths as $path) {
            $alias = $this->getRepository()->getURLAliasService()->lookup($path);
            self::assertSame([$location->id, $isHistory], [(int)$alias->destination, $alias->isHistory], $path);
        }
    }

    /**
     * @param list<string> $languages
     */
    private function getPath(
        Location $location,
        array $languages
    ): string {
        return $this->getRepository()->getURLAliasService()->reverseLookup($location, null, false, $languages)->path;
    }

    /**
     * @param iterable<URLAlias> $aliases
     *
     * @return list<string>
     */
    private function getPaths(iterable $aliases): array
    {
        $paths = [];
        foreach ($aliases as $alias) {
            $paths[] = $alias->path;
        }

        return $paths;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRows(): array
    {
        return $this->fetch('SELECT * FROM exp_urlalias ORDER BY parent, text_md5, language_id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql): array
    {
        return array_values($this->getConnection()->fetchAllAssociative($sql));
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
