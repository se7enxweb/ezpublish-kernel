<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\FieldType\Tests\Image\ImageStorage\Gateway;

use Doctrine\DBAL\DriverManager;
use eZ\Publish\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage;
use eZ\Publish\Core\IO\UrlRedecoratorInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \eZ\Publish\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage
 */
final class DoctrineStorageTest extends TestCase
{
    private const FIELD_ID = 125;
    private const DIRECTORY = 'var/site/storage/images/5/2/1/0/125-1-eng-GB/';

    /**
     * @dataProvider provideFileNames
     *
     * Two images saved one after the other in the same draft lie in the same directory.
     */
    public function testReferenceToAnotherImageStaysWhenOneIsRemoved(string $removedFile, string $otherFile): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE ezimagefile (id INTEGER PRIMARY KEY, contentobject_attribute_id INTEGER, filepath TEXT)'
        );
        $connection->executeStatement('CREATE TABLE ezcontentobject_attribute (id INTEGER, version INTEGER, data_text TEXT)');
        $redecorator = $this->createMock(UrlRedecoratorInterface::class);
        $redecorator->method('redecorateFromSource')->willReturnArgument(0);

        $gateway = new DoctrineStorage($redecorator, $connection);
        $gateway->storeImageReference(self::DIRECTORY . $removedFile, self::FIELD_ID);
        $gateway->storeImageReference(self::DIRECTORY . $otherFile, self::FIELD_ID);

        $gateway->removeImageReferences(self::DIRECTORY . $removedFile, 1, self::FIELD_ID);

        self::assertFalse($gateway->isImageReferenced(self::DIRECTORY . $removedFile));
        self::assertTrue($gateway->isImageReferenced(self::DIRECTORY . $otherFile));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFileNames(): iterable
    {
        yield 'underscore' => ['summer_sale.jpg', 'summer-sale.jpg'];
        yield 'percent sign' => ['50%off.jpg', '50-percent-off.jpg'];
        yield 'names without either' => ['summer.jpg', 'winter.jpg'];
    }
}
