<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\IO;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use eZ\Publish\Core\IO\Exception\BinaryFileNotFoundException;
use eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use eZ\Publish\SPI\IO\BinaryFileCreateStruct;
use PHPUnit\Framework\TestCase;

/**
 * Runs the file cluster on the database of the tests, with its table as the platform and as Exponential creates it.
 */
final class ClusterTableTest extends TestCase
{
    private const FILE = 'images/a.png';

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster */
    private $handler;

    protected function setUp(): void
    {
        $url = getenv('DATABASE');
        $this->connection = DriverManager::getConnection([
            'url' => $url === false || $url === '' || strpos($url, 'sqlite') === 0 ? 'sqlite:///:memory:' : $url,
        ]);
        $this->handler = new LegacyDFSCluster($this->connection);
    }

    protected function tearDown(): void
    {
        // The temporary table ends with the connection
        $this->connection->close();
    }

    /**
     * @dataProvider provideTables
     */
    public function testAWrittenFileIsFound(string $no, string $yes, string $columns): void
    {
        $this->createTable($columns);
        self::assertFalse($this->handler->exists(self::FILE));

        $this->createFile(123, 1307155200);

        $this->assertFileIsFound(123, 1307155200);
    }

    /**
     * Exponential keeps the row of a file it deletes: "expired" is set and the time becomes negative.
     *
     * @dataProvider provideTables
     */
    public function testAFileExponentialDeletedIsNotFoundUntilItIsWrittenAgain(string $no, string $yes, string $columns): void
    {
        $this->createTable($columns);
        $this->createFile(123, 1307155200);

        $this->connection->executeStatement("UPDATE ezdfsfile SET expired = $yes");
        $this->assertFileIsNotFound();
        $this->connection->executeStatement("UPDATE ezdfsfile SET expired = $no, mtime = -ABS(mtime)");
        $this->assertFileIsNotFound();

        $this->connection->executeStatement("UPDATE ezdfsfile SET expired = $yes");
        $this->createFile(456, 1307155300);
        $this->assertFileIsFound(456, 1307155300);
    }

    /**
     * The repository stores images inside its transaction. PostgreSQL ends one in which a statement failed.
     *
     * @dataProvider provideTables
     */
    public function testAFileExponentialDeletedIsWrittenInsideATransaction(string $no, string $yes, string $columns): void
    {
        $this->createTable($columns);
        $this->createFile(123, 1307155200);
        $this->connection->executeStatement("UPDATE ezdfsfile SET expired = $yes, mtime = -ABS(mtime)");

        $this->connection->beginTransaction();
        $this->createFile(456, 1307155300);
        $this->assertFileIsFound(456, 1307155300);
        $this->connection->commit();

        $this->assertFileIsFound(456, 1307155300);
    }

    /**
     * MySQL counts no changed row when a row has the values already.
     *
     * @dataProvider provideTables
     */
    public function testAFileIsWrittenTwiceWithEqualValues(string $no, string $yes, string $columns): void
    {
        $this->createTable($columns);
        $this->connection->beginTransaction();
        $this->createFile(123, 1307155200);
        $this->createFile(123, 1307155200);
        $this->connection->commit();

        $this->assertFileIsFound(123, 1307155200);
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM ezdfsfile'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public function provideTables(): iterable
    {
        yield 'table of the platform' => [
            'FALSE',
            'TRUE',
            'expired BOOLEAN DEFAULT FALSE NOT NULL, status BOOLEAN DEFAULT FALSE NOT NULL',
        ];
        yield 'table of Exponential' => ['0', '1', 'expired SMALLINT DEFAULT 0 NOT NULL'];
    }

    private function createTable(string $columns): void
    {
        $this->connection->executeStatement(
            'CREATE TEMPORARY TABLE ezdfsfile (name_hash VARCHAR(34) NOT NULL PRIMARY KEY, name TEXT NOT NULL, '
            . 'name_trunk TEXT NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL, '
            . "size BIGINT NOT NULL, mtime INTEGER NOT NULL, $columns)"
        );
    }

    private function createFile(int $size, int $time): void
    {
        $file = new BinaryFileCreateStruct();
        $file->id = self::FILE;
        $file->mimeType = 'image/png';
        $file->size = $size;
        $file->mtime = new DateTime('@' . $time);
        $this->handler->create($file);
    }

    private function assertFileIsFound(int $size, int $time): void
    {
        self::assertTrue($this->handler->exists(self::FILE));
        self::assertSame('image/png', $this->handler->getMimeType(self::FILE));
        $file = $this->handler->load(self::FILE);
        self::assertEquals($size, $file->size);
        self::assertEquals(new DateTime('@' . $time), $file->mtime);
    }

    private function assertFileIsNotFound(): void
    {
        self::assertFalse($this->handler->exists(self::FILE));
        try {
            $this->handler->load(self::FILE);
            self::fail('The file was found.');
        } catch (BinaryFileNotFoundException $e) {
            self::assertStringContainsString(self::FILE, $e->getMessage());
        }
    }
}
