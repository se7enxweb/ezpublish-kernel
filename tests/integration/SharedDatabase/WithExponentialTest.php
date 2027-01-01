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
use eZ\Publish\Core\Repository\Values\User\UserReference;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The kernel of Exponential and the platform take turns on one database with more than 62 languages. Each reads what the
 * other one has written, in all languages, and goes on from there.
 */
final class WithExponentialTest extends TestCase
{
    private const GSW = 1000000001;
    private const ITA = 1000000003;

    /** The state "locked" of Exponential */
    private const LOCKED = 2;

    /** The columns with places of languages, which have no place for the number of a further language */
    private const MASKS = [
        'ezcontentobject' => ['language_mask', 'initial_language_id'],
        'ezcontentobject_version' => ['language_mask', 'initial_language_id'],
        'ezcontentobject_attribute' => ['language_id'],
        'ezcontentobject_name' => ['language_id'],
        'ezcontentclass' => ['language_mask', 'initial_language_id'],
        'ezcontentclass_name' => ['language_id'],
        'ezcobj_state' => ['language_mask', 'default_language_id'],
        'ezcobj_state_language' => ['language_id'],
        'ezurlalias_ml' => ['lang_mask'],
    ];

    /**
     * @var string
     */
    private $directory;

    /**
     * @var \Ibexa\Tests\Integration\SharedDatabase\ExponentialProcess
     */
    private $exponential;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->directory = (string)getenv('EXPONENTIAL_DIR');
        if ($this->directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase($this->getConnection(), $this->directory))->create();
        $this->exponential = new ExponentialProcess($this->getConnection(), $this->directory);
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:languages:prepare'));
        $command->execute([]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $this->directory))->drop();
        }
        parent::tearDown();
    }

    public function testExponentialWritesFirst(): void
    {
        self::assertSame(['pending'], $this->exponential->run(['enable', false]));
        $this->restart();
        $old = $this->create('Before the languages');
        [, $state, $ids] = $this->exponential->run(
            ['pendingSince', 400],
            ['enable', true],
            ['addLanguages', array_merge($this->getCodesWithPlace(), ['gsw-CH', 'ita-IT'])]
        );
        self::assertSame('enabled', $state);
        self::assertSame(['gsw-CH' => self::GSW, 'ita-IT' => self::ITA], array_slice($ids, -2));

        $names = ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'gsw-CH' => 'Hoi', 'ita-IT' => 'Ciao'];
        [$id, $other, , , $languages] = $this->exponential->run(
            ['create', 2, $names],
            ['create', 2, ['eng-US' => 'Untouched', 'gsw-CH' => 'Nöd aaglanget', 'ita-IT' => 'Intatto']],
            ['nameClass', ['gsw-CH' => 'Ordner uf Schwiizerdütsch']],
            ['nameState', 'locked', ['gsw-CH' => 'Zue']],
            ['languages']
        );
        [$draft] = $this->exponential->run(['draft', $id, 'gsw-CH', 'Grüezi']);
        $untouched = $this->getRows($other);
        $this->restart();

        // The platform reads
        self::assertCount(64, $languages);
        self::assertSame($languages, $this->getLanguages());
        self::assertSame($this->expected($names), $this->read($id));
        self::assertSame(['eng-US' => 'Folder', 'gsw-CH' => 'Ordner uf Schwiizerdütsch'], $this->getTypeNames());
        self::assertSame(['eng-US' => 'Locked', 'gsw-CH' => 'Zue'], $this->getStateNames());

        // The platform writes, while a draft of Exponential is open
        $content = $this->getRepository()->getContentService();
        $this->edit($id, ['ita-IT' => 'Buongiorno', 'gsw-CH' => 'Hoi zäme']);
        $names = ['gsw-CH' => 'Hoi zäme', 'ita-IT' => 'Buongiorno'] + $names;
        ksort($names);
        self::assertSame($this->expected($names), $this->read($id));
        $this->edit($old, ['gsw-CH' => 'Vor de Spraache', 'ita-IT' => 'Prima delle lingue']);
        $locations = $this->getRepository()->getLocationService();
        $copy = $content->copyContent($content->loadContentInfo($id), $locations->newLocationCreateStruct(2))->id;
        $content->deleteTranslation($content->loadContentInfo($copy), 'ita-IT');
        foreach ([false, true] as $isAlwaysAvailable) {
            $metadata = $content->newContentMetadataUpdateStruct();
            $metadata->alwaysAvailable = $isAlwaysAvailable;
            $content->updateContentMetadata($content->loadContentInfo($id), $metadata);
        }
        $this->nameTypeAndState('Mappe', 'Gschlosse');
        $locations->moveSubtree(
            $locations->loadLocation((int)$content->loadContentInfo($id)->mainLocationId),
            $locations->loadLocation((int)$content->loadContentInfo($old)->mainLocationId)
        );
        self::assertEquals($untouched, $this->getRows($other));
        $this->assertNoNumberInMasks();

        // Exponential reads, and goes on
        $moved = [
            'eng-US' => ['Hello', 'before-the-languages/hello'],
            'ger-DE' => ['Hallo', 'before-the-languages/hallo'],
            'gsw-CH' => ['Hoi zäme', 'vor-de-spraache/hoi-zaeme'],
            'ita-IT' => ['Buongiorno', 'prima-delle-lingue/buongiorno'],
        ];
        [$here, $older, $copied, $types, $states] = $this->exponential->run(
            ['read', $id],
            ['read', $old],
            ['read', $copy],
            ['classNames'],
            ['stateNames', 'locked']
        );
        self::assertSame($moved, $this->withAddresses($here));
        self::assertSame(
            ['eng-US' => 'Before the languages', 'gsw-CH' => 'Vor de Spraache', 'ita-IT' => 'Prima delle lingue'],
            array_column($older, 'field', 'code')
        );
        self::assertSame(['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'gsw-CH' => 'Hoi zäme'], array_column($copied, 'field', 'code'));
        self::assertSame(['eng-US' => 'Folder', 'gsw-CH' => 'Mappe'], $types);
        self::assertSame(['eng-US' => 'Locked', 'gsw-CH' => 'Gschlosse'], $states);
        $this->exponential->run(['publish', $id, $draft], ['removeTranslation', $id, 'ita-IT']);
        $this->restart();
        unset($moved['ita-IT']);
        $moved['gsw-CH'] = ['Grüezi', 'vor-de-spraache/grueezi'];
        self::assertSame($moved, $this->read($id));
        self::assertEquals($untouched, $this->getRows($other));
        $this->assertNoNumberInMasks();
    }

    public function testThePlatformWritesFirst(): void
    {
        $this->exponential->run(['enable', false], ['pendingSince', 400], ['enable', true]);
        $this->restart();
        foreach (array_merge($this->getCodesWithPlace(), ['gsw-CH', 'ita-IT']) as $code) {
            $this->createLanguage($code);
        }
        self::assertSame(['gsw-CH' => self::GSW, 'ita-IT' => self::ITA], array_intersect_key(
            $this->getLanguages(),
            ['gsw-CH' => 1, 'ita-IT' => 1]
        ));
        self::assertCount(64, $this->getLanguages());

        $names = ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'gsw-CH' => 'Hoi', 'ita-IT' => 'Ciao'];
        $id = $this->create('Hello');
        $this->edit($id, array_slice($names, 1));
        $this->nameTypeAndState('Mappe', 'Gschlosse');
        self::assertSame($this->expected($names), $this->read($id));
        $this->assertNoNumberInMasks();

        [$languages, $read, $types, $states] = $this->exponential->run(
            ['languages'],
            ['read', $id],
            ['classNames'],
            ['stateNames', 'locked']
        );
        self::assertSame($this->getLanguages(), $languages);
        self::assertSame($this->expected($names), $this->withAddresses($read));
        self::assertSame(['eng-US' => 'Folder', 'gsw-CH' => 'Mappe'], $types);
        self::assertSame(['eng-US' => 'Locked', 'gsw-CH' => 'Gschlosse'], $states);

        $this->exponential->run(
            ['edit', $id, 'gsw-CH', 'Hoi zäme'],
            ['edit', $id, 'eng-US', 'Hello again'],
            ['removeTranslation', $id, 'ita-IT']
        );
        $this->restart();
        self::assertSame(
            $this->expected(['eng-US' => 'Hello again', 'ger-DE' => 'Hallo', 'gsw-CH' => 'Hoi zäme']),
            $this->read($id)
        );

        // A draft of Exponential has only the fields of its own language
        [$draft] = $this->exponential->run(['draft', $id, 'gsw-CH', 'Sali']);
        $this->restart();
        $content = $this->getRepository()->getContentService();
        $content->publishVersion($content->loadVersionInfoById($id, $draft));
        $names = ['eng-US' => 'Hello again', 'ger-DE' => 'Hallo', 'gsw-CH' => 'Sali'];
        self::assertSame($this->expected($names), $this->read($id));
        [$read] = $this->exponential->run(['read', $id]);
        self::assertSame($this->expected($names), $this->withAddresses($read));
        $this->assertNoNumberInMasks();

        // The number of a removed language is not given again, whichever side removes it
        [$removed, $added] = $this->exponential->run(['removeLanguage', 'ita-IT'], ['addLanguages', ['por-PT']]);
        self::assertTrue($removed);
        self::assertSame(['por-PT' => self::ITA + 2], $added);
        $this->restart();
        $service = $this->getRepository()->getContentLanguageService();
        $service->deleteLanguage($service->loadLanguage('por-PT'));
        self::assertSame(self::ITA + 4, $this->createLanguage('ita-IT'));
        [$languages] = $this->exponential->run(['languages']);
        self::assertSame($this->getLanguages(), $languages);
    }

    /**
     * @return list<string> with eng-US, which is there, as many as have a place
     */
    private function getCodesWithPlace(): array
    {
        $codes = ['ger-DE'];
        foreach (['a', 'b', 'c'] as $second) {
            foreach (range('a', 'z') as $third) {
                $codes[] = "x$second$third-XX";
            }
        }

        return array_slice($codes, 0, 61);
    }

    private function createLanguage(string $code): int
    {
        $service = $this->getRepository()->getContentLanguageService();
        $create = $service->newLanguageCreateStruct();
        $create->languageCode = $create->name = $code;

        return $service->createLanguage($create)->id;
    }

    /**
     * @return array<string, int> number by code
     */
    private function getLanguages(): array
    {
        $languages = [];
        foreach ($this->getRepository()->getContentLanguageService()->loadLanguages() as $language) {
            $languages[$language->languageCode] = $language->id;
        }
        ksort($languages);

        return $languages;
    }

    private function create(string $name): int
    {
        $service = $this->getRepository()->getContentService();
        $type = $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder');
        $create = $service->newContentCreateStruct($type, 'eng-US');
        $create->setField('name', $name);
        $draft = $service->createContent($create, [$this->getRepository()->getLocationService()->newLocationCreateStruct(2)]);

        return $service->publishVersion($draft->getVersionInfo())->id;
    }

    /**
     * @param array<string, string> $names by language
     */
    private function edit(
        int $id,
        array $names
    ): void {
        $service = $this->getRepository()->getContentService();
        $draft = $service->createContentDraft($service->loadContentInfo($id));
        $update = $service->newContentUpdateStruct();
        foreach ($names as $code => $name) {
            $update->setField('name', $name, $code);
        }
        $service->publishVersion($service->updateContent($draft->getVersionInfo(), $update)->getVersionInfo());
    }

    private function nameTypeAndState(
        string $type,
        string $state
    ): void {
        $types = $this->getRepository()->getContentTypeService();
        $draft = $types->createContentTypeDraft($types->loadContentTypeByIdentifier('folder'));
        $update = $types->newContentTypeUpdateStruct();
        $update->names = ['gsw-CH' => $type] + $draft->getNames();
        $types->updateContentTypeDraft($draft, $update);
        $types->publishContentTypeDraft($types->loadContentTypeDraft($draft->id));

        $states = $this->getRepository()->getObjectStateService();
        $locked = $states->loadObjectState(self::LOCKED);
        $update = $states->newObjectStateUpdateStruct();
        $update->names = ['gsw-CH' => $state] + $locked->getNames();
        $states->updateObjectState($locked, $update);
    }

    /**
     * @return array<string, array{string, string}> text and address by language
     */
    private function read(int $id): array
    {
        $content = $this->getRepository()->getContentService()->loadContent($id, Language::ALL);
        $location = $this->getRepository()->getLocationService()->loadLocation((int)$content->contentInfo->mainLocationId);
        $read = [];
        foreach ($content->getVersionInfo()->languageCodes as $code) {
            self::assertSame($content->getName($code), (string)$content->getFieldValue('name', $code));
            $path = '';
            foreach ($this->getRepository()->getURLAliasService()->listLocationAliases($location, false, $code, true, [$code]) as $alias) {
                $path = ltrim($alias->path, '/');
            }
            // Exponential writes small letters, the platform keeps them as they are
            $read[$code] = [(string)$content->getName($code), strtolower($path)];
        }
        ksort($read);

        return $read;
    }

    /**
     * @return array<string, string>
     */
    private function getTypeNames(): array
    {
        $names = $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder')->getNames();
        ksort($names);

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private function getStateNames(): array
    {
        $service = $this->getRepository()->getObjectStateService();
        $names = $service->loadObjectState(self::LOCKED)->getNames();
        ksort($names);

        return $names;
    }

    /**
     * @param array<string, string> $names
     *
     * @return array<string, array{string, string}>
     */
    private function expected(array $names): array
    {
        return array_map(
            static function (string $name): array {
                return [$name, strtr(strtolower($name), ['ä' => 'ae', ' ' => '-'])];
            },
            $names
        );
    }

    /**
     * @param array<string, array{code: string, name: string, field: string, path: string}> $read
     *
     * @return array<string, array{string, string}>
     */
    private function withAddresses(array $read): array
    {
        return array_map(static function (array $row): array {
            self::assertSame($row['name'], $row['field']);

            return [$row['field'], strtolower($row['path'])];
        }, $read);
    }

    /**
     * @return array<string, list<array<string, mixed>>> everything that is stored of a content item
     */
    private function getRows(int $id): array
    {
        $rows = [];
        foreach ([
            'ezcontentobject' => 'id',
            'ezcontentobject_version' => 'contentobject_id',
            'ezcontentobject_attribute' => 'contentobject_id',
            'ezcontentobject_name' => 'contentobject_id',
            'ezcontentobject_tree' => 'contentobject_id',
            'exp_content_translation' => 'contentobject_id',
        ] as $table => $column) {
            $rows[$table] = $this->getConnection()->fetchAllAssociative("SELECT * FROM $table WHERE $column = $id");
        }
        foreach (['ezurlalias_ml', 'exp_urlalias'] as $table) {
            $rows[$table] = $this->getConnection()->fetchAllAssociative(
                "SELECT * FROM $table WHERE action = ?",
                ['eznode:' . $rows['ezcontentobject_tree'][0]['node_id']]
            );
        }
        $sorted = [];
        foreach ($rows as $table => $ofTable) {
            sort($ofTable);
            $sorted[$table] = $ofTable;
        }

        return $sorted;
    }

    private function assertNoNumberInMasks(): void
    {
        foreach (self::MASKS as $table => $columns) {
            foreach ($columns as $column) {
                foreach ([self::GSW, self::ITA] as $number) {
                    self::assertSame(0, (int)$this->getConnection()->fetchOne(
                        "SELECT COUNT(*) FROM $table WHERE $column IN ($number, $number - 1)"
                    ), "$table.$column");
                }
            }
        }
        foreach (['ezcontentobject_attribute' => 'language_code', 'ezcontentobject_name' => 'content_translation'] as $table => $code) {
            self::assertSame(0, (int)$this->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM $table WHERE (language_id = 0 AND $code NOT IN ('gsw-CH', 'ita-IT'))"
                . " OR (language_id <> 0 AND $code IN ('gsw-CH', 'ita-IT'))"
            ), $table);
        }
    }

    /**
     * As another process, which has read nothing yet.
     */
    private function restart(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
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
