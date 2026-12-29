<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\Persistence\Legacy\Tests\Content\Language\Gateway;

use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase;
use eZ\Publish\SPI\Persistence\Content\Language;
use RuntimeException;

/**
 * Test case for eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase.
 */
class DoctrineDatabaseTest extends TestCase
{
    /**
     * Database gateway to test.
     *
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase
     */
    protected $databaseGateway;

    /**
     * Inserts DB fixture.
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->insertDatabaseFixture(
            __DIR__ . '/../../_fixtures/languages.php'
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::__construct
     */
    public function testCtor()
    {
        $handler = $this->getDatabaseHandler();
        $gateway = $this->getDatabaseGateway();

        $this->assertAttributeSame(
            $handler,
            'dbHandler',
            $gateway
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::insertLanguage
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::setCommonLanguageColumns
     */
    public function testInsertLanguage()
    {
        $gateway = $this->getDatabaseGateway();

        $gateway->insertLanguage($this->getLanguageFixture());

        $this->assertQueryResult(
            [
                [
                    'id' => '8',
                    'locale' => 'de-DE',
                    'name' => 'Deutsch (Deutschland)',
                    'disabled' => '0',
                ],
            ],
            $this->getDatabaseHandler()->createSelectQuery()
                ->select('id', 'locale', 'name', 'disabled')
                ->from('ezcontent_language')
                ->where('id=8')
        );
    }

    public function testInsertLanguageUsesTheFreePlaceOfARemovedLanguage(): void
    {
        $gateway = $this->getDatabaseGateway();
        $this->addLanguageRow(16, 'fre-FR');

        self::assertSame(8, $gateway->insertLanguage($this->getLanguageFixture()));
    }

    /**
     * @dataProvider provideRowsLeftByARemovedLanguage
     *
     * @param array<string, int|string> $row
     */
    public function testInsertLanguageSkipsAPlaceWithContentOfARemovedLanguage(string $tableName, array $row): void
    {
        $gateway = $this->getDatabaseGateway();
        $this->addLanguageRow(16, 'fre-FR');
        $this->getDatabaseHandler()->getConnection()->insert($tableName, $row);

        self::assertSame(32, $gateway->insertLanguage($this->getLanguageFixture()));
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>}>
     */
    public function provideRowsLeftByARemovedLanguage(): iterable
    {
        yield 'mask of a draft' => ['ezcontentobject_version', ['id' => 1, 'contentobject_id' => 1, 'language_mask' => 11, 'initial_language_id' => 2]];
        yield 'main language of a draft' => ['ezcontentobject_version', ['id' => 1, 'contentobject_id' => 1, 'language_mask' => 3, 'initial_language_id' => 8]];
        yield 'always available name' => ['ezcontentobject_name', ['contentobject_id' => 1, 'content_version' => 1, 'content_translation' => 'ger-DE', 'language_id' => 9]];
        yield 'URL alias' => ['ezurlalias_ml', ['id' => 1, 'parent' => 0, 'text_md5' => 'x', 'action' => 'eznode:2', 'action_type' => 'eznode', 'link' => 1, 'text' => 'x', 'lang_mask' => 8]];
        yield 'object state group' => ['ezcobj_state_group_language', ['contentobject_state_group_id' => 1, 'language_id' => 2, 'real_language_id' => 8, 'description' => '', 'name' => 'x']];
    }

    public function testInsertLanguageReadsTheTablesOfTags(): void
    {
        $gateway = $this->getDatabaseGateway();
        $connection = $this->getDatabaseHandler()->getConnection();
        $connection->executeStatement('CREATE TABLE eztags (id INTEGER, main_language_id BIGINT, language_mask BIGINT)');
        $connection->executeStatement('CREATE TABLE eztags_keyword (keyword_id INTEGER, language_id BIGINT)');

        try {
            $connection->insert('eztags', ['id' => 1, 'main_language_id' => 2, 'language_mask' => 10]);
            $connection->insert('eztags_keyword', ['keyword_id' => 1, 'language_id' => 16]);

            self::assertSame(32, $gateway->insertLanguage($this->getLanguageFixture()));
        } finally {
            // the connection is shared with the other tests
            $connection->executeStatement('DROP TABLE eztags');
            $connection->executeStatement('DROP TABLE eztags_keyword');
        }
    }

    /**
     * On a database shared with Exponential an approval or multiplexer event may be limited to a removed language.
     */
    public function testInsertLanguageReadsTheWorkflowEventsOfExponential(): void
    {
        $gateway = $this->getDatabaseGateway();
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement('CREATE TABLE ezworkflow_event (id INTEGER, workflow_type_string VARCHAR(50), data_int2 INTEGER)');

        try {
            $connection->insert('ezworkflow_event', ['id' => 1, 'workflow_type_string' => 'event_ezapprove', 'data_int2' => 10]);
            $connection->insert('ezworkflow_event', ['id' => 2, 'workflow_type_string' => 'event_ezmultiplexer', 'data_int2' => 16]);
            // no languages
            $connection->insert('ezworkflow_event', ['id' => 3, 'workflow_type_string' => 'event_ezwaituntildate', 'data_int2' => 32]);

            self::assertSame(32, $gateway->insertLanguage($this->getLanguageFixture()));
        } finally {
            // the connection is shared with the other tests
            $connection->executeStatement('DROP TABLE ezworkflow_event');
        }
    }

    public function testInsertLanguageStartsWithTheFirstPlace(): void
    {
        $gateway = $this->getDatabaseGateway();
        $connection = $this->getDatabaseHandler()->getConnection();
        $connection->executeStatement('DELETE FROM ezcontent_language');
        $connection->insert('ezcontentobject_version', ['id' => 1, 'contentobject_id' => 1, 'language_mask' => 3, 'initial_language_id' => 2]);

        self::assertSame(2, $gateway->insertLanguage($this->getLanguageFixture()));
    }

    public function testInsertLanguageGivesTheLastFreePlaceAndThenRefuses(): void
    {
        $gateway = $this->getDatabaseGateway();
        for ($bit = 4; $bit <= 62; ++$bit) {
            $this->addLanguageRow(1 << $bit, 'x' . $bit);
        }

        self::assertSame(8, $gateway->insertLanguage($this->getLanguageFixture()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Maximum number of languages reached!');
        $gateway->insertLanguage($this->getLanguageFixture());
    }

    public function testInsertLanguageNamesTheTablesWhenOnlyPlacesWithContentAreLeft(): void
    {
        $message = $this->getMessageWhenOnlyAPlaceWithContentIsLeft();

        self::assertStringContainsString('content of removed languages is left in the other places (1).', $message);
        self::assertStringEndsWith('Tables and rows: ezcontentobject_version (1).', $message);
    }

    public function testInsertLanguageNamesTheCommandOfExponentialWhereItIsInstalled(): void
    {
        $connection = $this->getDatabaseHandler()->getConnection();
        $connection->executeStatement('CREATE TABLE exp_migration (id INTEGER)');

        try {
            self::assertStringContainsString(
                'Tables and rows: ezcontentobject_version (1). In Exponential, "./console exp:language:purge-leftovers"',
                $this->getMessageWhenOnlyAPlaceWithContentIsLeft()
            );
        } finally {
            $connection->executeStatement('DROP TABLE exp_migration');
        }
    }

    private function getMessageWhenOnlyAPlaceWithContentIsLeft(): string
    {
        $gateway = $this->getDatabaseGateway();
        for ($bit = 4; $bit <= 62; ++$bit) {
            $this->addLanguageRow(1 << $bit, 'x' . $bit);
        }
        $this->getDatabaseHandler()->getConnection()->insert(
            'ezcontentobject_version',
            ['id' => 1, 'contentobject_id' => 1, 'language_mask' => 10, 'initial_language_id' => 8]
        );

        try {
            $gateway->insertLanguage($this->getLanguageFixture());
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        self::fail('A language was added on a place with content of a removed one.');
    }

    public function testInsertLanguageRefusesAPlaceAnotherAdministratorTookMeanwhile(): void
    {
        $gateway = $this->getDatabaseGateway();
        $connection = $this->getDatabaseHandler()->getConnection();
        if (stripos(get_class($connection->getDatabasePlatform()), 'sqlite') === false) {
            self::markTestSkipped('The second language is added by a trigger of SQLite');
        }

        // after the place was chosen and before the language is stored
        $connection->executeStatement(
            'CREATE TRIGGER another_administrator BEFORE INSERT ON ezcontent_language WHEN NEW.locale = \'de-DE\' '
            . "BEGIN INSERT INTO ezcontent_language (id, locale, name, disabled) VALUES (NEW.id, 'fre-FR', 'French', 0); END"
        );

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Another language was added at the same time. Please try again.');
            $gateway->insertLanguage($this->getLanguageFixture());
        } finally {
            $connection->executeStatement('DROP TRIGGER another_administrator');
        }
    }

    private function addLanguageRow(int $id, string $languageCode): void
    {
        $this->getDatabaseHandler()->getConnection()->insert(
            'ezcontent_language',
            ['id' => $id, 'locale' => $languageCode, 'name' => $languageCode, 'disabled' => 0]
        );
    }

    /**
     * Returns a Language fixture.
     *
     * @return \eZ\Publish\SPI\Persistence\Content\Language
     */
    protected function getLanguageFixture()
    {
        $language = new Language();

        $language->languageCode = 'de-DE';
        $language->name = 'Deutsch (Deutschland)';
        $language->isEnabled = true;

        return $language;
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::updateLanguage
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::setCommonLanguageColumns
     */
    public function testUpdateLanguage()
    {
        $gateway = $this->getDatabaseGateway();

        $language = $this->getLanguageFixture();
        $language->id = 2;

        $gateway->updateLanguage($language);

        $this->assertQueryResult(
            [
                [
                    'id' => '2',
                    'locale' => 'de-DE',
                    'name' => 'Deutsch (Deutschland)',
                    'disabled' => '0',
                ],
            ],
            $this->getDatabaseHandler()->createSelectQuery()
                ->select('id', 'locale', 'name', 'disabled')
                ->from('ezcontent_language')
                ->where('id=2')
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::loadLanguageListData
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::createFindQuery
     */
    public function testLoadLanguageListData()
    {
        $gateway = $this->getDatabaseGateway();

        $result = $gateway->loadLanguageListData([2]);

        $this->assertEquals(
            [
                [
                    'id' => '2',
                    'locale' => 'eng-US',
                    'name' => 'English (American)',
                    'disabled' => '0',
                ],
            ],
            $result
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::loadAllLanguagesData
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::createFindQuery
     */
    public function testLoadAllLanguagesData()
    {
        $gateway = $this->getDatabaseGateway();

        $result = $gateway->loadAllLanguagesData();

        $this->assertEquals(
            [
                [
                    'id' => '2',
                    'locale' => 'eng-US',
                    'name' => 'English (American)',
                    'disabled' => '0',
                ],
                [
                    'id' => '4',
                    'locale' => 'eng-GB',
                    'name' => 'English (United Kingdom)',
                    'disabled' => '0',
                ],
            ],
            $result
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase::deleteLanguage
     */
    public function testDeleteLanguage()
    {
        $gateway = $this->getDatabaseGateway();

        $result = $gateway->deleteLanguage(2);

        $this->assertQueryResult(
            [
                [
                    'count' => '1',
                ],
            ],
            $this->getDatabaseHandler()->createSelectQuery()
                ->select('COUNT( * ) AS count')
                ->from('ezcontent_language')
        );

        $this->assertQueryResult(
            [
                [
                    'count' => '0',
                ],
            ],
            $this->getDatabaseHandler()->createSelectQuery()
                ->select('COUNT( * ) AS count')
                ->from('ezcontent_language')
                ->where('id=2')
        );
    }

    /**
     * Returns a ready to test DoctrineDatabase gateway.
     *
     * @return \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase
     */
    protected function getDatabaseGateway()
    {
        if (!isset($this->databaseGateway)) {
            $this->databaseGateway = new DoctrineDatabase(
                $this->getDatabaseHandler()
            );
        }

        return $this->databaseGateway;
    }
}
