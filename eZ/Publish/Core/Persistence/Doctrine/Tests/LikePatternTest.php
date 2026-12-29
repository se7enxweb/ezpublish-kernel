<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Doctrine\Tests;

use Doctrine\DBAL\DriverManager;
use eZ\Publish\Core\Persistence\Doctrine\LikePattern;
use PHPUnit\Framework\TestCase;

/**
 * Runs on SQLite, which knows no escape character unless the condition names one.
 *
 * @covers \eZ\Publish\Core\Persistence\Doctrine\LikePattern
 */
final class LikePatternTest extends TestCase
{
    private const TEXTS = [
        '100% cotton',
        '100x cotton',
        'web_admin',
        'webxadmin',
        'C:\Temp',
        'C:\_Temp',
        'C:xTemp',
        'Hello!',
        'Hello!_',
        'Hello',
    ];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE test_text (content VARCHAR(255) NOT NULL)');
        foreach (self::TEXTS as $text) {
            $this->connection->insert('test_text', ['content' => $text]);
        }
    }

    public function testEscapedTextMatchesOnlyItself(): void
    {
        foreach (self::TEXTS as $text) {
            self::assertSame([$text], $this->find(LikePattern::escape($text)));
        }
    }

    /**
     * @dataProvider provideDataForTestWildcards
     *
     * @param list<string> $expectedTexts
     */
    public function testWildcards(string $text, array $expectedTexts): void
    {
        self::assertSame($expectedTexts, $this->find(LikePattern::fromWildcards($text)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideDataForTestWildcards(): iterable
    {
        yield 'everything' => ['*', self::TEXTS];
        yield 'percent sign' => ['100%*', ['100% cotton']];
        yield 'underscore' => ['web_*', ['web_admin']];
        yield 'backslash' => ['c:\*', ['C:\Temp', 'C:\_Temp']];
        yield 'backslash in front of an underscore' => ['c:\_*', ['C:\_Temp']];
        yield 'the escape character' => ['*!*', ['Hello!', 'Hello!_']];
        yield 'the escape character in front of an underscore' => ['*!_', ['Hello!_']];
    }

    /**
     * @return list<string>
     */
    private function find(string $pattern): array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('content')
            ->from('test_text')
            ->where(
                $query->expr()->like('content', $query->createNamedParameter($pattern), LikePattern::ESCAPE)
            )
            ->orderBy('rowid');

        /** @var list<string> */
        return $query->execute()->fetchFirstColumn();
    }
}
