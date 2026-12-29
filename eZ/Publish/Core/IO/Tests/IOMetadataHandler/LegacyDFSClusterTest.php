<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\IO\Tests\IOMetadataHandler;

use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use eZ\Publish\SPI\IO\BinaryFile as SPIBinaryFile;
use eZ\Publish\SPI\IO\BinaryFileCreateStruct as SPIBinaryFileCreateStruct;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use eZ\Publish\Core\IO\Exception\BinaryFileNotFoundException;
use eZ\Publish\Core\IO\UrlDecorator;
use PHPUnit\Framework\TestCase;
use DateTime;

class LegacyDFSClusterTest extends TestCase
{
    /** @var \eZ\Publish\Core\IO\IOMetadataHandler|\PHPUnit\Framework\MockObject\MockObject */
    private $handler;

    /** @var \Doctrine\DBAL\Connection|\PHPUnit\Framework\MockObject\MockObject */
    private $dbalMock;

    /** @var \eZ\Publish\Core\IO\UrlDecorator|\PHPUnit\Framework\MockObject\MockObject */
    private $urlDecoratorMock;

    public function setUp(): void
    {
        $this->dbalMock = $this->createMock(Connection::class);
        $this->urlDecoratorMock = $this->createMock(UrlDecorator::class);

        $this->handler = new LegacyDFSCluster(
            $this->dbalMock,
            $this->urlDecoratorMock,
            ['prefix' => 'var/test']
        );
    }

    public function providerCreate()
    {
        return [
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')],
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155200'), new DateTime('@1307155200')], // Duplicate, should not fail
            ['prefix/my/file.png', 'image/png', 123, new DateTime('@1307155242'), new DateTime('@1307155242')],
        ];
    }

    /**
     * @dataProvider providerCreate
     */
    public function testCreate($id, $mimeType, $size, $mtime, $mtimeExpected)
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('insert')
            ->with('ezdfsfile');

        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = $id;
        $spiCreateStruct->mimeType = $mimeType;
        $spiCreateStruct->size = $size;
        $spiCreateStruct->mtime = $mtime;

        $spiBinary = $this->handler->create($spiCreateStruct);

        $this->assertInstanceOf(SPIBinaryFile::class, $spiBinary);

        $this->assertEquals($mtimeExpected, $spiBinary->mtime);
    }

    /**
     * PostgreSQL ends the transaction of the caller when an INSERT meets a row.
     */
    public function testCreateWritesAnExistingRowWithoutAnInsert()
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('update')
            ->with('ezdfsfile', $this->callback(static function (array $values): bool {
                return $values['expired'] === 0;
            }))
            ->willReturn(1);
        $this->dbalMock
            ->expects($this->never())
            ->method('insert');

        $this->handler->create($this->getCreateStruct());
    }

    public function testCreateWritesTheRowOfAFasterProcess()
    {
        $this->dbalMock
            ->expects($this->exactly(2))
            ->method('update')
            ->willReturnOnConsecutiveCalls(0, 1);
        $this->dbalMock
            ->expects($this->once())
            ->method('insert')
            ->willThrowException($this->createMock(UniqueConstraintViolationException::class));

        $this->handler->create($this->getCreateStruct());
    }

    public function testCreateFailsOnAnErrorOfTheDatabase()
    {
        $this->dbalMock
            ->method('insert')
            ->willThrowException(new DBALException('no space left'));

        $this->expectException(\RuntimeException::class);
        $this->handler->create($this->getCreateStruct());
    }

    private function getCreateStruct(): SPIBinaryFileCreateStruct
    {
        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = 'prefix/my/file.png';
        $spiCreateStruct->mimeType = 'image/png';
        $spiCreateStruct->size = 123;
        $spiCreateStruct->mtime = new DateTime('@1307155200');

        return $spiCreateStruct;
    }

    /**
     * @expectedException \eZ\Publish\API\Repository\Exceptions\InvalidArgumentException
     */
    public function testCreateInvalidArgument()
    {
        $this->dbalMock
            ->expects($this->never())
            ->method('insert');

        $spiCreateStruct = new SPIBinaryFileCreateStruct();
        $spiCreateStruct->id = 'prefix/my/file.png';
        $spiCreateStruct->mimeType = 'image/png';
        $spiCreateStruct->size = 123;
        $spiCreateStruct->mtime = 1307155242; // Invalid, should be a DateTime

        $this->handler->create($spiCreateStruct);
    }

    public function testDelete()
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturn(1);

        $this->handler->delete('prefix/my/file.png');
    }

    public function testDeleteNotFound()
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturn(0);

        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->delete('prefix/my/file.png');
    }

    public function testLoad()
    {
        $this->setRow(['size' => 123, 'datatype' => 'image/png', 'mtime' => 1307155200]);

        $expectedSpiBinaryFile = new SPIBinaryFile();
        $expectedSpiBinaryFile->id = 'prefix/my/file.png';
        $expectedSpiBinaryFile->size = 123;
        $expectedSpiBinaryFile->mtime = new DateTime('@1307155200');
        $expectedSpiBinaryFile->mimeType = 'image/png';

        self::assertEquals(
            $expectedSpiBinaryFile,
            $this->handler->load('prefix/my/file.png')
        );
    }

    public function testLoadNotFound()
    {
        $this->setRow(false);

        $this->expectException(BinaryFileNotFoundException::class);
        $this->handler->load('prefix/my/file.png');
    }

    public function testExists()
    {
        $this->setRow(['name_hash' => md5('prefix/my/file.png')]);

        self::assertTrue($this->handler->exists('prefix/my/file.png'));
    }

    public function testExistsNot()
    {
        $this->setRow(false);

        self::assertFalse($this->handler->exists('prefix/my/file.png'));
    }

    /**
     * The column is a boolean or a number, depending on who created the table, and PostgreSQL does not compare the two.
     */
    public function testExpiredIsReadAndNotComparedInTheQuery()
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('fetchAssociative')
            ->with($this->logicalNot($this->matchesRegularExpression('/WHERE.*expired/')))
            ->willReturn(['name_hash' => md5('prefix/my/file.png'), 'expired' => 1]);

        self::assertFalse($this->handler->exists('prefix/my/file.png'));
    }

    public function testDeletedirectory()
    {
        $this->urlDecoratorMock
            ->expects($this->once())
            ->method('decorate')
            ->will($this->returnValue('prefix/images/_alias/subfolder'));

        $queryBuilderMock = $this
            ->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->getMock();

        $queryBuilderMock->expects($this->at(0))
            ->method('delete')
            ->with('ezdfsfile')
            ->willReturn($queryBuilderMock);

        $queryBuilderMock->expects($this->at(1))
            ->method('where')
            ->with('name LIKE :spiPath ESCAPE :esc')
            ->willReturn($queryBuilderMock);

        $queryBuilderMock->expects($this->at(2))
            ->method('setParameter')
            ->with(':esc', '\\')
            ->willReturn($queryBuilderMock);

        $queryBuilderMock->expects($this->at(3))
            ->method('setParameter')
            ->with(':spiPath', 'prefix/images/\_alias/subfolder/%')
            ->willReturn($queryBuilderMock);

        $queryBuilderMock->expects($this->once())
            ->method('execute')
            ->willReturn(1);

        $this->dbalMock
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilderMock);

        $this->handler->deleteDirectory('images/_alias/subfolder/');
    }

    /**
     * @param array|false $row
     */
    private function setRow($row)
    {
        $this->dbalMock
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn($row);
    }
}
