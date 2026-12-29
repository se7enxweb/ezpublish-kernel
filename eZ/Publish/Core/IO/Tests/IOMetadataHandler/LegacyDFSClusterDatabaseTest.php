<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\IO\Tests\IOMetadataHandler;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use eZ\Publish\SPI\IO\BinaryFileCreateStruct;
use eZ\Publish\Core\IO\Exception\BinaryFileNotFoundException;
use eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use PHPUnit\Framework\TestCase;

/**
 * Runs the file cluster on a real database: SQLite does not report how many rows a SELECT found.
 */
final class LegacyDFSClusterDatabaseTest extends TestCase
{
    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster */
    private $handler;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(
            'CREATE TABLE ezdfsfile (name_hash VARCHAR(34) PRIMARY KEY NOT NULL, name TEXT NOT NULL, '
            . 'name_trunk TEXT NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL, '
            . 'size BIGINT NOT NULL DEFAULT 0, mtime INTEGER NOT NULL DEFAULT 0, expired BOOLEAN NOT NULL DEFAULT 0, '
            . 'status BOOLEAN NOT NULL DEFAULT 0)'
        );
        $this->handler = new LegacyDFSCluster($this->connection);

        $this->store(123, 1307155200);
    }

    public function testAStoredFileIsFound(): void
    {
        self::assertTrue($this->handler->exists('images/a.png'));
        self::assertSame('image/png', $this->handler->getMimeType('images/a.png'));

        $file = $this->handler->load('images/a.png');
        self::assertSame('images/a.png', $file->id);
        self::assertEquals(123, $file->size);
        self::assertEquals(new DateTime('@1307155200'), $file->mtime);
    }

    public function testAMissingFileDoesNotExist(): void
    {
        self::assertFalse($this->handler->exists('images/b.png'));
    }

    public function testLoadingAMissingFileFails(): void
    {
        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->load('images/b.png');
    }

    public function testMimeTypeOfAMissingFileFails(): void
    {
        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->getMimeType('images/b.png');
    }

    /**
     * Exponential keeps the row of a file it deletes: expired is 1 and the time becomes negative.
     */
    public function testAFileExponentialDeletedIsFoundWhenItIsWrittenAgain(): void
    {
        $this->connection->executeStatement('UPDATE ezdfsfile SET mtime = -ABS(mtime), expired = 1');
        self::assertFalse($this->handler->exists('images/a.png'));

        $this->store(456, 1307155300);

        self::assertTrue($this->handler->exists('images/a.png'));
        self::assertSame('image/png', $this->handler->getMimeType('images/a.png'));
        $file = $this->handler->load('images/a.png');
        self::assertEquals(456, $file->size);
        self::assertEquals(new DateTime('@1307155300'), $file->mtime);
    }

    /**
     * The table that Exponential creates has numbers instead of booleans, and no column "status".
     */
    public function testAFileInTheTableOfExponentialIsFound(): void
    {
        $this->connection->executeStatement('DROP TABLE ezdfsfile');
        $this->connection->executeStatement(
            'CREATE TABLE ezdfsfile (name_hash VARCHAR(34) PRIMARY KEY NOT NULL, name TEXT NOT NULL, '
            . 'name_trunk TEXT NOT NULL, datatype VARCHAR(255) NOT NULL, scope VARCHAR(25) NOT NULL, '
            . 'size BIGINT NOT NULL DEFAULT 0, mtime BIGINT NOT NULL DEFAULT 0, expired SMALLINT NOT NULL DEFAULT 0)'
        );
        $this->store(123, 1307155200);

        self::assertTrue($this->handler->exists('images/a.png'));
        self::assertEquals(123, $this->handler->load('images/a.png')->size);
    }

    private function store(
        int $size,
        int $time
    ): void {
        $file = new BinaryFileCreateStruct();
        $file->id = 'images/a.png';
        $file->mimeType = 'image/png';
        $file->size = $size;
        $file->mtime = new DateTime('@' . $time);
        $this->handler->create($file);
    }
}
