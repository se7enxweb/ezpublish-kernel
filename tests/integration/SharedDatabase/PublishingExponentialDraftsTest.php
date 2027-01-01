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
use eZ\Publish\Core\Base\Exceptions\ContentFieldValidationException;
use eZ\Publish\Core\Repository\Values\User\UserReference;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * One side makes the draft of a folder, the other one publishes it. A draft of Exponential has only the fields of its own
 * language, also those that are not translatable, such as "show_children".
 */
final class PublishingExponentialDraftsTest extends TestCase
{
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
        $this->exponential->run(['addLanguages', ['ger-DE', 'ita-IT']]);
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $this->directory))->drop();
        }
        parent::tearDown();
    }

    public function testDraftForATranslation(): void
    {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'ita-IT' => 'Ciao']]);
        [$draft] = $this->exponential->run(['draft', $id, 'ger-DE', 'Servus']);

        $this->publish($id, $draft);

        $this->assertBothRead(['eng-US' => ['Hello', true], 'ger-DE' => ['Servus', true], 'ita-IT' => ['Ciao', true]], $id);
    }

    /**
     * @param string[] $languages
     *
     * @dataProvider provideDataForOnlySomeLanguagesArePublished
     */
    public function testOnlySomeLanguagesArePublished(array $languages): void
    {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'ita-IT' => 'Ciao']]);
        [$draft] = $this->exponential->run(['draft', $id, 'ger-DE', 'Servus']);

        $this->publish($id, $draft, $languages);

        $this->assertBothRead(['eng-US' => ['Hello', true], 'ger-DE' => ['Servus', true], 'ita-IT' => ['Ciao', true]], $id);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForOnlySomeLanguagesArePublished(): iterable
    {
        yield [['ger-DE']];
        yield [['eng-US', 'ger-DE']];
        yield [['eng-US', 'ger-DE', 'ita-IT']];
    }

    /**
     * The value of the field that is not translatable was changed after the draft was made.
     */
    public function testDraftOlderThanThePublishedVersion(): void
    {
        $names = ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'ita-IT' => 'Ciao'];
        [$first, $second] = $this->exponential->run(['create', 2, $names], ['create', 2, $names]);
        [$firstDraft, $secondDraft] = $this->exponential->run(
            ['draft', $first, 'ger-DE', 'Servus'],
            ['draft', $second, 'ger-DE', 'Servus']
        );
        $this->exponential->run(['edit', $first, 'eng-US', 'Hello again', false]);
        $this->restart();
        $this->publishDraftOfPlatform($second, 'eng-US', 'Hello again', false);

        $this->publish($first, $firstDraft);
        $this->publish($second, $secondDraft);

        $expected = ['eng-US' => ['Hello again', false], 'ger-DE' => ['Servus', false], 'ita-IT' => ['Ciao', false]];
        $this->assertBothRead($expected, $first);
        $this->assertBothRead($expected, $second);
    }

    /**
     * The field became required after the content was published, or Exponential published it, which does not check again.
     *
     * @dataProvider provideDataForRequiredFieldThatIsEmptyInThePublishedVersion
     */
    public function testRequiredFieldThatIsEmptyInThePublishedVersion(
        string $default,
        string $inDraft,
        string $expected
    ): void {
        [$id, $draft] = $this->createDraftWithRequiredField($default, $inDraft);

        $this->publish($id, $draft);

        $content = $this->getRepository()->getContentService()->loadContent($id, Language::ALL);
        self::assertSame($expected, (string)$content->getFieldValue('short_name', 'eng-US'));
        self::assertSame($expected, (string)$content->getFieldValue('short_name', 'ger-DE'));
        self::assertSame('Servus', (string)$content->getFieldValue('name', 'ger-DE'));
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForRequiredFieldThatIsEmptyInThePublishedVersion(): iterable
    {
        yield ['Default', '', 'Default'];
        yield ['Default', 'Of the draft', 'Default'];
        yield ['', 'Of the draft', 'Of the draft'];
    }

    public function testRequiredFieldWithoutAnyValue(): void
    {
        [$id, $draft] = $this->createDraftWithRequiredField('', '');

        try {
            $this->publish($id, $draft);
            self::fail('A required field has no value.');
        } catch (ContentFieldValidationException $e) {
            $messages = [];
            foreach ($e->getFieldErrors() as $errors) {
                foreach ($errors as $error) {
                    $messages[] = (string)$error->getTranslatableMessage();
                }
            }
            self::assertStringContainsString("required field definition 'short_name'", implode("\n", $messages));
        }

        self::assertSame(2, $this->getRepository()->getContentService()->loadContentInfo($id)->currentVersionNo);
    }

    /** @return array{int, int} the content item and the version */
    private function createDraftWithRequiredField(
        string $default,
        string $inDraft
    ): array {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello', 'ger-DE' => 'Hallo']]);
        [$draft] = $this->exponential->run(['draft', $id, 'ger-DE', 'Servus']);
        $connection = $this->getConnection();
        $connection->update(
            'ezcontentclass_attribute',
            ['can_translate' => 0, 'is_required' => 1, 'data_text1' => $default],
            ['contentclass_id' => 1, 'version' => 0, 'identifier' => 'short_name']
        );
        $connection->update(
            'ezcontentobject_attribute',
            ['data_text' => $inDraft],
            ['contentobject_id' => $id, 'version' => $draft, 'contentclassattribute_id' => 155]
        );

        return [$id, $draft];
    }

    public function testDraftInTheMainLanguage(): void
    {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello', 'ger-DE' => 'Hallo']]);
        [$draft] = $this->exponential->run(['draft', $id, 'eng-US', 'Hello again', false]);

        $this->publish($id, $draft);

        $this->assertBothRead(['eng-US' => ['Hello again', false], 'ger-DE' => ['Hallo', false]], $id);
    }

    public function testDraftForANewTranslation(): void
    {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello']]);
        [$draft] = $this->exponential->run(['draft', $id, 'ger-DE', 'Hallo']);

        $this->publish($id, $draft);

        $this->assertBothRead(['eng-US' => ['Hello', true], 'ger-DE' => ['Hallo', true]], $id);
    }

    public function testExponentialPublishesADraftOfThePlatform(): void
    {
        [$id] = $this->exponential->run(['create', 2, ['eng-US' => 'Hello', 'ger-DE' => 'Hallo', 'ita-IT' => 'Ciao']]);
        $this->restart();
        $draft = $this->createDraftOfPlatform($id, 'ger-DE', 'Servus');

        $this->exponential->run(['publish', $id, $draft]);

        $this->restart();
        $this->assertBothRead(['eng-US' => ['Hello', true], 'ger-DE' => ['Servus', true], 'ita-IT' => ['Ciao', true]], $id);
    }

    /**
     * @param string[] $languages
     */
    private function publish(
        int $id,
        int $version,
        array $languages = []
    ): void {
        $this->restart();
        $service = $this->getRepository()->getContentService();
        $service->publishVersion($service->loadVersionInfoById($id, $version), $languages);
    }

    private function publishDraftOfPlatform(
        int $id,
        string $code,
        string $name,
        bool $showsChildren
    ): void {
        $this->publish($id, $this->createDraftOfPlatform($id, $code, $name, $showsChildren));
    }

    /**
     * @return int the number of the version
     */
    private function createDraftOfPlatform(
        int $id,
        string $code,
        string $name,
        ?bool $showsChildren = null
    ): int {
        $service = $this->getRepository()->getContentService();
        $language = $this->getRepository()->getContentLanguageService()->loadLanguage($code);
        $draft = $service->createContentDraft($service->loadContentInfo($id), null, null, $language);
        $update = $service->newContentUpdateStruct();
        $update->initialLanguageCode = $code;
        $update->setField('name', $name, $code);
        if ($showsChildren !== null) {
            $update->setField('show_children', $showsChildren);
        }

        return $service->updateContent($draft->getVersionInfo(), $update)->getVersionInfo()->versionNo;
    }

    /**
     * @param array<string, array{string, bool}> $expected the name and "show_children" by language
     */
    private function assertBothRead(
        array $expected,
        int $id
    ): void {
        $content = $this->getRepository()->getContentService()->loadContent($id, Language::ALL);
        $read = [];
        foreach ($content->getVersionInfo()->languageCodes as $code) {
            self::assertSame($content->getName($code), (string)$content->getFieldValue('name', $code));
            $read[$code] = [(string)$content->getName($code), (string)$content->getFieldValue('show_children', $code) === '1'];
        }
        ksort($read);
        self::assertSame($expected, $read);

        [$rows] = $this->exponential->run(['read', $id]);
        self::assertSame($expected, array_map(
            static function (array $row): array {
                return [$row['field'], $row['shows_children']];
            },
            $rows
        ));
        // One row for each of the five fields in each language
        self::assertSame(array_fill(0, count($expected), 5), array_map('intval', $this->getConnection()->fetchFirstColumn(
            'SELECT COUNT(*) FROM ezcontentobject_attribute WHERE contentobject_id = ? AND version ='
            . ' (SELECT current_version FROM ezcontentobject WHERE id = ?) GROUP BY language_code',
            [$id, $id]
        )));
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
