<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What tells Exponential that this version can save in more than 62 languages.
 */
final class ExtraLanguagesSupportTest extends TestCase
{
    /**
     * @var string
     */
    private $directory;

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
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $this->directory))->drop();
        }
        parent::tearDown();
    }

    public function testCommandAddsTablesAndNotesIt(): void
    {
        // Exponential has the tables already
        self::assertNull($this->getEntry());
        self::assertStringContainsString('The tables were there already.', $this->prepare());
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());

        // A second time it has nothing to do
        self::assertStringContainsString('says already', $this->prepare());

        // The entry of another line does not count
        $this->getConnection()->update('ezsite_data', ['value' => '4.6 4.6.99.1'], ['name' => ExtraLanguagesGuard::PLATFORM_NAME]);
        $this->prepare();
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());
    }

    public function testCommandAddsOnlyMissingTables(): void
    {
        $connection = $this->getConnection();
        $connection->insert('exp_language', ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Swiss German']);
        $connection->executeStatement('DROP TABLE exp_urlalias');
        $connection->executeStatement('DROP TABLE exp_state_translation');

        self::assertStringContainsString('Added the tables exp_state_translation, exp_urlalias.', $this->prepare());

        self::assertSame('gsw-CH', $connection->fetchOne('SELECT locale FROM exp_language'));
        foreach (Gateway::TABLES as $table) {
            self::assertTrue($connection->getSchemaManager()->tablesExist([$table]), $table);
        }
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());
    }

    public function testExponentialAcceptsTheForm(): void
    {
        $file = file_get_contents($this->directory . '/kernel/classes/expextralanguageswitch.php');
        self::assertIsString($file);
        self::assertSame(1, preg_match("/const PLATFORM_PATTERN = '([^']+)';/", $file, $match));

        self::assertRegExp($match[1], ExtraLanguagesSupport::getEntry());
        self::assertStringStartsWith('7.5 ', ExtraLanguagesSupport::getEntry());
    }

    private function prepare(): string
    {
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:languages:prepare'));
        $command->execute([]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());

        return $command->getDisplay();
    }

    /** @phpstan-impure */
    private function getEntry(): ?string
    {
        $value = $this->getConnection()->fetchOne(
            'SELECT value FROM ezsite_data WHERE name = ?',
            [ExtraLanguagesGuard::PLATFORM_NAME]
        );

        return $value === false ? null : (string)$value;
    }

    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
