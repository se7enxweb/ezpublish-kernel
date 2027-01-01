<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Exceptions\InvalidArgumentException;
use eZ\Publish\API\Repository\Exceptions\NotFoundException;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\Core\Persistence\Legacy\Content\Handler;
use eZ\Publish\Core\Repository\Values\User\UserReference;
use eZ\Publish\SPI\Persistence\Content\Handler as ContentHandler;
use eZ\Publish\SPI\Persistence\Content\MetadataUpdateStruct;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Saves content, content types, object states and languages where Exponential keeps more than 62 languages, and compares the rows
 * with the form in which Exponential writes them.
 */
final class SavingExtraLanguagesTest extends TestCase
{
    private const GSW = 1000000001;
    private const ITA = 1000000003;

    protected static function getKernelClass(): string
    {
        return SavingTestKernel::class;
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

    public function testDraftForAnExtraLanguage(): void
    {
        $service = $this->getRepository()->getContentService();
        $gsw = $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH');
        $before = $this->getContentRows(700002);
        $draft = $service->createContentDraft($service->loadContentInfo(700002), null, null, $gsw);

        self::assertSame('gsw-CH', $draft->getVersionInfo()->initialLanguageCode);
        self::assertSame([[2, self::GSW, 1], [3, self::GSW, 1]], $this->getTranslationRows(700002, 2));
        self::assertEquals(
            [['initial_language_id' => 2, 'language_mask' => 3]],
            $this->fetch('SELECT initial_language_id, language_mask FROM ezcontentobject_version WHERE contentobject_id = 700002 AND version = 3')
        );

        $update = $service->newContentUpdateStruct();
        $update->initialLanguageCode = 'ita-IT';
        $update->setField('name', 'Importazione', 'ita-IT');
        $draft = $service->updateContent($draft->getVersionInfo(), $update);
        self::assertSame('Importazione', (string)$draft->getFieldValue('name', 'ita-IT'));
        self::assertSame('Importiert', (string)$draft->getFieldValue('name', 'gsw-CH'));
        self::assertSame(
            [[2, self::GSW, 1], [3, self::GSW, 0], [3, self::ITA, 1]],
            $this->getTranslationRows(700002, 2)
        );
        self::assertEquals(
            [['initial_language_id' => 2, 'language_mask' => 3]],
            $this->fetch('SELECT initial_language_id, language_mask FROM ezcontentobject_version WHERE contentobject_id = 700002 AND version = 3')
        );
        $this->assertLanguageIdsFitToCodes(700002);
        // The versions that were there before are the same
        self::assertEquals($before, $this->getContentRows(700002, 2));

        $draft = $service->deleteTranslationFromDraft($draft->getVersionInfo(), 'ita-IT');
        self::assertSame(['eng-US', 'gsw-CH'], $this->sort($draft->getVersionInfo()->languageCodes));
        self::assertSame([[2, self::GSW, 1], [3, self::GSW, 0]], $this->getTranslationRows(700002, 2));
        $service->deleteVersion($draft->getVersionInfo());
        self::assertEquals($before, $this->getContentRows(700002));
    }

    public function testPublishAndRemoveTranslation(): void
    {
        // In the rows of the fixture, the first version is still a published one
        $this->getConnection()->update('ezcontentobject_version', ['status' => 3], ['contentobject_id' => 700002, 'version' => 1]);
        $handler = $this->getContentHandler();
        $draft = $handler->createDraftFromVersion(700002, 2, 14, 'gsw-CH');
        $published = $handler->publish(700002, $draft->versionInfo->versionNo, new MetadataUpdateStruct([
            'modificationDate' => 1798700000,
            'publicationDate' => 1798700000,
        ]));
        self::assertSame(['eng-US', 'gsw-CH'], $this->sort($published->versionInfo->languageCodes));
        self::assertSame(['eng-US' => 'Import', 'gsw-CH' => 'Importiert'], $this->sortKeys($published->versionInfo->names));
        self::assertEquals(
            [['current_version' => 3, 'initial_language_id' => 2, 'language_mask' => 3, 'name' => 'Import']],
            $this->fetch('SELECT current_version, initial_language_id, language_mask, name FROM ezcontentobject WHERE id = 700002')
        );

        foreach ([false, true] as $isAlwaysAvailable) {
            $handler->updateMetadata(700002, new MetadataUpdateStruct(['alwaysAvailable' => $isAlwaysAvailable]));
            self::assertSame($isAlwaysAvailable, $handler->loadContentInfo(700002)->alwaysAvailable);
            $this->assertLanguageIdsFitToCodes(700002);
        }

        $handler->deleteTranslationFromContent(700002, 'gsw-CH');
        self::assertSame(['eng-US'], $handler->load(700002)->versionInfo->languageCodes);
        self::assertSame([], $this->getTranslationRows(700002));
        self::assertEquals([['number' => 0]], $this->fetch(
            "SELECT COUNT(*) AS number FROM ezcontentobject_attribute WHERE contentobject_id = 700002 AND language_code = 'gsw-CH'"
        ));
        self::assertEquals([['number' => 0]], $this->fetch(
            "SELECT COUNT(*) AS number FROM ezcontentobject_name WHERE contentobject_id = 700002 AND content_translation = 'gsw-CH'"
        ));
        self::assertEquals([['number' => 0]], $this->fetch(
            'SELECT COUNT(*) AS number FROM ezcontentobject_version WHERE contentobject_id = 700002 AND initial_language_id <> 2'
        ));
        self::assertNotSame([], $this->getTranslationRows(700001));
    }

    public function testCopyAndDeleteContent(): void
    {
        $handler = $this->getContentHandler();
        $before = $this->getContentRows(700001);
        $rows = $this->getTranslationRows(700001);
        self::assertContains([2, self::GSW, 1], $rows);

        $copy = $handler->copy(700001);
        $copyId = $copy->versionInfo->contentInfo->id;
        self::assertSame($rows, $this->getTranslationRows($copyId));
        self::assertEquals(
            $this->fetch('SELECT version, initial_language_id FROM ezcontentobject_version WHERE contentobject_id = 700001 ORDER BY version'),
            $this->fetch('SELECT version, initial_language_id FROM ezcontentobject_version WHERE contentobject_id = ' . $copyId . ' ORDER BY version')
        );
        $this->assertLanguageIdsFitToCodes($copyId);

        $handler->deleteContent($copyId);
        self::assertSame([], $this->getTranslationRows($copyId));
        self::assertEquals($before, $this->getContentRows(700001));
        self::assertSame($rows, $this->getTranslationRows(700001));
    }

    public function testAnExtraLanguageIsNotTheMainOneOfContent(): void
    {
        $service = $this->getRepository()->getContentService();
        $before = $this->fetch('SELECT * FROM ezcontentobject ORDER BY id');
        $update = new MetadataUpdateStruct(['mainLanguageId' => self::GSW]);
        try {
            $this->getContentHandler()->updateMetadata(700002, $update);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language of the content item', $e->getMessage());
        }

        $create = $service->newContentCreateStruct(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder'),
            'gsw-CH'
        );
        $create->setField('name', 'Hoi');
        try {
            $service->createContent($create);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language of the content item', $e->getMessage());
        }
        self::assertEquals($before, $this->fetch('SELECT * FROM ezcontentobject ORDER BY id'));
    }

    public function testContentType(): void
    {
        $service = $this->getRepository()->getContentTypeService();
        $folder = $service->loadContentTypeByIdentifier('folder');
        $before = $this->fetch('SELECT language_mask, initial_language_id FROM ezcontentclass WHERE id = 1 AND version = 0');
        $namesBefore = $this->fetch('SELECT * FROM ezcontentclass_name WHERE contentclass_id = 1');

        $draft = $service->createContentTypeDraft($folder);
        self::assertSame([[0, self::GSW], [1, self::GSW]], $this->getTypeRows(1));
        $update = $service->newContentTypeUpdateStruct();
        $update->names = $draft->getNames();
        $update->names['ita-IT'] = 'Cartella';
        $service->updateContentTypeDraft($draft, $update);
        self::assertSame([[0, self::GSW], [1, self::GSW], [1, self::ITA]], $this->getTypeRows(1));

        $service->publishContentTypeDraft($service->loadContentTypeDraft(1));
        $folder = $service->loadContentTypeByIdentifier('folder');
        self::assertSame('Cartella', $folder->getName('ita-IT'));
        self::assertSame('Ordner uf Schwiizerdütsch', $folder->getName('gsw-CH'));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows(1));
        self::assertEquals(
            $before,
            $this->fetch('SELECT language_mask, initial_language_id FROM ezcontentclass WHERE id = 1 AND version = 0')
        );
        self::assertEquals($namesBefore, $this->fetch('SELECT * FROM ezcontentclass_name WHERE contentclass_id = 1'));

        $copy = $service->copyContentType($folder);
        self::assertSame('Cartella', $copy->getName('ita-IT'));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows($copy->id));

        $draft = $service->createContentTypeDraft($copy);
        $draft = $service->removeContentTypeTranslation($draft, 'ita-IT');
        self::assertNull($draft->getNames()['ita-IT'] ?? null);
        $service->publishContentTypeDraft($draft);
        self::assertSame([[0, self::GSW]], $this->getTypeRows($copy->id));

        $service->deleteContentType($service->loadContentType($copy->id));
        self::assertSame([], $this->getTypeRows($copy->id));
        self::assertSame([[0, self::GSW], [0, self::ITA]], $this->getTypeRows(1));
    }

    /**
     * Exponential marks the main language of every class, whatever the class says about its content. Content types that
     * were saved before the platform knew this have no mark.
     *
     * @dataProvider provideContentTypes
     */
    public function testMainLanguageOfAContentTypeIsMarked(
        int $mark,
        int $isContentAlwaysAvailable
    ): void {
        $marked = ['eng-US' => 'Folder', 'always-available' => 'eng-US', 'gsw-CH' => 'Ordner uf Schwiizerdütsch'];
        $names = $mark === 1 ? $marked : array_diff_key($marked, ['always-available' => true]);
        $this->getConnection()->update(
            'ezcontentclass',
            [
                'language_mask' => 2 | $mark,
                'serialized_name_list' => serialize($names),
                'always_available' => $isContentAlwaysAvailable,
            ],
            ['id' => 1, 'version' => 0]
        );
        $this->getConnection()->update('ezcontentclass_name', ['language_id' => 2 | $mark], ['contentclass_id' => 1]);

        $service = $this->getRepository()->getContentTypeService();
        $service->publishContentTypeDraft(
            $service->createContentTypeDraft($service->loadContentTypeByIdentifier('folder'))
        );

        self::assertEquals(
            [[
                'language_mask' => 3,
                'initial_language_id' => 2,
                'serialized_name_list' => serialize($marked),
                'always_available' => $isContentAlwaysAvailable,
            ]],
            $this->fetch(
                'SELECT language_mask, initial_language_id, serialized_name_list, always_available FROM ezcontentclass'
                . ' WHERE id = 1'
            )
        );
        self::assertEquals(
            [['language_id' => 3, 'name' => 'Folder']],
            $this->fetch('SELECT language_id, name FROM ezcontentclass_name WHERE contentclass_id = 1')
        );
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideContentTypes(): iterable
    {
        yield 'of Exponential, content always available' => [1, 1];
        yield 'of Exponential, content not always available' => [1, 0];
        yield 'saved without the mark, content always available' => [0, 1];
        yield 'saved without the mark, content not always available' => [0, 0];
    }

    public function testNamesOfFieldsAreKept(): void
    {
        $service = $this->getRepository()->getContentTypeService();
        $draft = $service->createContentTypeDraft($service->loadContentTypeByIdentifier('folder'));
        $field = $draft->getFieldDefinition('name');
        self::assertNotNull($field);
        $update = $service->newFieldDefinitionUpdateStruct();
        $update->names = $field->getNames() + ['gsw-CH' => 'Name uf Schwiizerdütsch'];
        $service->updateFieldDefinition($draft, $field, $update);
        $service->publishContentTypeDraft($service->loadContentTypeDraft(1));

        $field = $service->loadContentTypeByIdentifier('folder')->getFieldDefinition('name');
        self::assertNotNull($field);
        self::assertSame('Name uf Schwiizerdütsch', $field->getName('gsw-CH'));
        self::assertSame(
            [],
            $this->fetch('SELECT * FROM ezcontentclass_attribute_ml WHERE language_id NOT IN (SELECT id FROM ezcontent_language)')
        );
    }

    public function testObjectStates(): void
    {
        $service = $this->getRepository()->getObjectStateService();
        $create = $service->newObjectStateGroupCreateStruct('stage');
        $create->defaultLanguageCode = 'eng-US';
        $create->names = ['eng-US' => 'Stage', 'gsw-CH' => 'Stand'];
        $create->descriptions = ['gsw-CH' => 'Text'];
        $group = $service->createObjectStateGroup($create);
        self::assertSame('Stand', $service->loadObjectStateGroup($group->id)->getName('gsw-CH'));
        self::assertSame([[self::GSW, 'Stand', 'Text']], $this->getStateRows(2, $group->id));
        self::assertEquals(
            [['language_mask' => 3]],
            $this->fetch('SELECT language_mask FROM ezcobj_state_group WHERE id = ' . $group->id)
        );
        self::assertCount(
            1,
            $this->fetch('SELECT * FROM ezcobj_state_group_language WHERE contentobject_state_group_id = ' . $group->id)
        );

        $create = $service->newObjectStateCreateStruct('new');
        $create->defaultLanguageCode = 'eng-US';
        $create->names = ['eng-US' => 'New', 'gsw-CH' => 'Nöi', 'ita-IT' => 'Nuovo'];
        $state = $service->createObjectState($group, $create);
        self::assertSame([[self::GSW, 'Nöi', ''], [self::ITA, 'Nuovo', '']], $this->getStateRows(1, $state->id));

        $update = $service->newObjectStateUpdateStruct();
        $update->names = ['eng-US' => 'New', 'gsw-CH' => 'Frisch'];
        $state = $service->updateObjectState($service->loadObjectState($state->id), $update);
        self::assertSame('Frisch', $state->getName('gsw-CH'));
        self::assertSame([[self::GSW, 'Frisch', '']], $this->getStateRows(1, $state->id));

        $service->deleteObjectState($state);
        self::assertSame([], $this->getStateRows(1, $state->id));
        $service->deleteObjectStateGroup($service->loadObjectStateGroup($group->id));
        self::assertSame([], $this->getStateRows(2, $group->id));
        self::assertCount(1, $this->getStateRows(2, 700001));
    }

    public function testAnExtraLanguageIsNotTheMainOne(): void
    {
        $service = $this->getRepository()->getObjectStateService();
        $create = $service->newObjectStateGroupCreateStruct('stage');
        $create->defaultLanguageCode = 'gsw-CH';
        $create->names = ['gsw-CH' => 'Stand'];
        $groups = $this->fetch('SELECT id FROM ezcobj_state_group');

        try {
            $service->createObjectStateGroup($create);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('gsw-CH cannot be the main language', $e->getMessage());
        }
        self::assertEquals($groups, $this->fetch('SELECT id FROM ezcobj_state_group'));
    }

    public function testLanguages(): void
    {
        $service = $this->getRepository()->getContentLanguageService();
        $this->fillPlaces();

        $create = $service->newLanguageCreateStruct();
        $create->languageCode = 'nds-DE';
        $create->name = 'Plattdeutsch';
        $language = $service->createLanguage($create);
        self::assertSame(1000000005, $language->id);
        self::assertSame(1000000005, $service->loadLanguage('nds-DE')->id);
        self::assertSame('Platt', $service->updateLanguageName($language, 'Platt')->name);
        self::assertFalse($service->disableLanguage($language)->enabled);
        $service->deleteLanguage($language);

        // The id is not given again, and a language in use stays
        self::assertSame(1000000007, $service->createLanguage($create)->id);
        $this->expectException(InvalidArgumentException::class);
        $service->deleteLanguage($service->loadLanguage('gsw-CH'));
    }

    /**
     * The list of languages has been read before each change, as in a process that runs long.
     */
    public function testAChangedLanguageIsKnownAtOnce(): void
    {
        $this->fillPlaces();
        $languages = $this->getRepository()->getContentLanguageService();
        $types = $this->getRepository()->getContentTypeService();
        self::assertSame([[0, self::GSW]], $this->getTypeRows(1));
        self::assertNull($types->loadContentTypeByIdentifier('folder')->getName('nds-DE'));

        $create = $languages->newLanguageCreateStruct();
        $create->languageCode = 'nds-DE';
        $create->name = 'Plattdeutsch';
        $language = $languages->createLanguage($create);
        self::assertContains('nds-DE', $this->getLanguageCodes());

        $draft = $types->createContentTypeDraft($types->loadContentTypeByIdentifier('folder'));
        $update = $types->newContentTypeUpdateStruct();
        $update->names = ['nds-DE' => 'Mapp'] + $draft->getNames();
        $types->updateContentTypeDraft($draft, $update);
        self::assertContains([1, $language->id], $this->getTypeRows(1));
        self::assertSame('Mapp', $types->loadContentTypeDraft(1)->getName('nds-DE'));
        $types->deleteContentType($types->loadContentTypeDraft(1));

        $languages->updateLanguageName($language, 'Platt');
        self::assertSame('Platt', $languages->loadLanguage('nds-DE')->name);
        self::assertSame('Platt', $languages->loadLanguageById($language->id)->name);

        $languages->deleteLanguage($language);
        self::assertNotContains('nds-DE', $this->getLanguageCodes());
        $this->expectException(NotFoundException::class);
        $languages->loadLanguage('nds-DE');
    }

    /**
     * @return string[]
     */
    private function getLanguageCodes(): array
    {
        $codes = [];
        foreach ($this->getRepository()->getContentLanguageService()->loadLanguages() as $language) {
            $codes[] = $language->languageCode;
        }

        return $codes;
    }

    /**
     * Gives every place of the mask to a language, so that the next one gets a number of its own.
     */
    private function fillPlaces(): void
    {
        $existing = array_map('intval', $this->getConnection()->fetchFirstColumn('SELECT id FROM ezcontent_language'));
        for ($bit = 1; $bit <= 62; ++$bit) {
            if (!in_array(1 << $bit, $existing, true)) {
                $this->getConnection()->insert(
                    'ezcontent_language',
                    ['id' => 1 << $bit, 'locale' => sprintf('l%02d-XX', $bit), 'name' => 'Language ' . $bit, 'disabled' => 0]
                );
            }
        }
    }

    /**
     * @return list<array{int, int, int}> version, language and whether the version was made for it
     */
    private function getTranslationRows(
        int $contentId,
        int $fromVersion = 1
    ): array {
        return array_map(
            static function (array $row): array {
                return [(int)$row['version'], (int)$row['language_id'], (int)$row['is_edited']];
            },
            $this->fetch(sprintf(
                'SELECT version, language_id, is_edited FROM exp_content_translation WHERE contentobject_id = %d'
                . ' AND version >= %d ORDER BY version, language_id',
                $contentId,
                $fromVersion
            ))
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>> the rows of a content item in all its versions up to the given one
     */
    private function getContentRows(
        int $contentId,
        int $toVersion = 1000
    ): array {
        $rows = [];
        foreach ([
            'ezcontentobject_version' => ['version', 'version'],
            'ezcontentobject_attribute' => ['version', 'version, id'],
            'ezcontentobject_name' => ['content_version', 'content_version, content_translation'],
            'exp_content_translation' => ['version', 'version, language_id'],
        ] as $table => [$column, $order]) {
            $rows[$table] = $this->fetch(sprintf(
                'SELECT * FROM %s WHERE contentobject_id = %d AND %s <= %d ORDER BY %s',
                $table,
                $contentId,
                $column,
                $toVersion,
                $order
            ));
        }

        return $rows;
    }

    /**
     * The rows in an extra language have 0, whatever else was saved, and the others the bit of their language.
     */
    private function assertLanguageIdsFitToCodes(int $contentId): void
    {
        foreach (['ezcontentobject_attribute' => 'language_code', 'ezcontentobject_name' => 'content_translation'] as $table => $column) {
            $rows = $this->fetch(sprintf(
                'SELECT DISTINCT %s AS code, language_id FROM %s WHERE contentobject_id = %d',
                $column,
                $table,
                $contentId
            ));
            self::assertNotSame([], $rows);
            foreach ($rows as $row) {
                $expected = $row['code'] === 'eng-US' ? 2 : 0;
                self::assertSame($expected, (int)$row['language_id'] & ($expected === 0 ? -1 : ~1), $table . ' ' . $row['code']);
            }
        }
    }

    /**
     * @param string[] $values
     *
     * @return list<string>
     */
    private function sort(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function sortKeys(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * @return list<array{int, int}> version and language of each name
     */
    private function getTypeRows(int $contentTypeId): array
    {
        return array_map(
            static function (array $row): array {
                return [(int)$row['contentclass_version'], (int)$row['language_id']];
            },
            $this->fetch(
                'SELECT contentclass_version, language_id FROM exp_class_translation WHERE contentclass_id = '
                . $contentTypeId . ' ORDER BY contentclass_version, language_id'
            )
        );
    }

    /**
     * @return list<array{int, string, string}> language, name and description
     */
    private function getStateRows(
        int $ownerType,
        int $ownerId
    ): array {
        return array_map(
            static function (array $row): array {
                return [(int)$row['language_id'], (string)$row['name'], (string)$row['description']];
            },
            $this->fetch(sprintf(
                'SELECT language_id, name, description FROM exp_state_translation WHERE owner_type = %d AND owner_id = %d'
                . ' ORDER BY language_id',
                $ownerType,
                $ownerId
            ))
        );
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

    /**
     * Publishing through the repository also writes URL aliases, which are not part of these tests.
     */
    private function getContentHandler(): ContentHandler
    {
        $handler = self::getContainer()->get('test.' . Handler::class);
        self::assertInstanceOf(ContentHandler::class, $handler);

        return $handler;
    }

    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
