<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests;

use Doctrine\DBAL\DriverManager;
use eZ\Publish\API\Repository\Values\URL\Query\Criterion\Pattern;
use eZ\Publish\Core\Persistence\Doctrine\ConnectionHandler;
use eZ\Publish\Core\Persistence\Legacy\URL\Query\CriteriaConverter as UrlCriteriaConverter;
use eZ\Publish\Core\Persistence\Legacy\URL\Query\CriterionHandler\Pattern as PatternHandler;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The list of URLs finds what contains the typed text: "%", "_", "*" and a backslash stand for themselves.
 *
 * Runs on SQLite, which knows no escape character unless the condition names one.
 *
 * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Query\CriterionHandler\Pattern
 */
final class UrlSearchWithWildcardsTest extends TestCase
{
    private const URLS = ['/50%25/sale', '/50125/sale', '/my_page', '/my-page', '/blog/*', '/blog/old', '/a\b'];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE test_url (url VARCHAR(255))'
        );
        foreach (self::URLS as $url) {
            $this->connection->insert('test_url', ['url' => $url]);
        }
    }

    /**
     * @dataProvider provideTypedTexts
     *
     * @param list<string> $expectedUrls
     */
    public function testUrlPattern(string $text, array $expectedUrls): void
    {
        $query = ConnectionHandler::createFromConnection($this->connection)->createSelectQuery();
        $query->select('url')->from('test_url')->orderBy('rowid')->where(
            (new PatternHandler())->handle(new UrlCriteriaConverter(), $query, new Pattern($text))
        );

        $statement = $query->prepare();
        $statement->execute();

        self::assertSame($expectedUrls, $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideTypedTexts(): iterable
    {
        yield 'percent sign' => ['50%25', ['/50%25/sale']];
        yield 'underscore' => ['my_page', ['/my_page']];
        yield 'asterisk' => ['blog/*', ['/blog/*']];
        yield 'backslash' => ['a\b', ['/a\b']];
        yield 'nothing to escape' => ['blog', ['/blog/*', '/blog/old']];
    }
}
