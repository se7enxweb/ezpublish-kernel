<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use eZ\Publish\Core\Persistence\Legacy\Content;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard
 */
final class ExtraLanguagesGuardTest extends TestCase
{
    private const TABLE = 'ezsite_data';

    public function testOrdinaryDatabase(): void
    {
        $this->assertSaves(new ExtraLanguagesGuard($this->createDatabase(null)));
        $this->assertSaves(new ExtraLanguagesGuard($this->createDatabase('disabled')));
    }

    public function testEnabled(): void
    {
        $this->assertRefuses(new ExtraLanguagesGuard($this->createDatabase('enabled')));
        $this->assertRefuses(new ExtraLanguagesGuard($this->createDatabase('pending')));
    }

    public function testSavingGoesOnWhenTheStateCannotBeRead(): void
    {
        $this->assertSaves(new ExtraLanguagesGuard(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])
        ));

        $connection = $this->createMock(Connection::class);
        $connection->method('getSchemaManager')->willThrowException(new RuntimeException('No connection'));
        $this->assertSaves(new ExtraLanguagesGuard($connection));
    }

    public function testStateIsReadOnce(): void
    {
        $connection = $this->createDatabase(null);
        $cache = new ArrayAdapter();
        $guard = new ExtraLanguagesGuard($connection, $cache);
        $this->assertSaves($guard);

        // Neither the same process nor the next one asks the database again
        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        $this->createTable($connection, 'enabled');
        $this->assertSaves($guard);
        $this->assertSaves(new ExtraLanguagesGuard($connection, $cache));

        $cache->clear();
        $next = new ExtraLanguagesGuard($connection, $cache);
        $this->assertRefuses($next);
        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        $this->assertRefuses(new ExtraLanguagesGuard($connection, $cache));
    }

    /**
     * With such an entry Exponential would allow more than 62 languages next to a version that cannot save them.
     *
     * @dataProvider provideStates
     */
    public function testNeverClaimsToKnowTheLanguages(?string $state): void
    {
        $connection = $this->createDatabase($state);
        $before = $connection->fetchAllKeyValue('SELECT name, value FROM ' . self::TABLE);

        try {
            (new ExtraLanguagesGuard($connection, new ArrayAdapter()))->refuseSaving();
        } catch (RuntimeException $e) {
            // Whether it refuses is tested above
        }

        self::assertSame($before, $connection->fetchAllKeyValue('SELECT name, value FROM ' . self::TABLE));
        self::assertArrayNotHasKey(ExtraLanguagesGuard::PLATFORM_NAME, $before);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideStates(): iterable
    {
        yield 'no entry' => [null];
        yield 'pending' => [ExtraLanguagesGuard::STATE_PENDING];
        yield 'enabled' => [ExtraLanguagesGuard::STATE_ENABLED];
    }

    /**
     * @dataProvider provideDatabases
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     */
    public function testTheAnswerInTheCacheBelongsToOneDatabase(
        array $first,
        array $second,
        bool $isSame
    ): void {
        $cache = new ArrayAdapter();
        $this->assertRefuses(new ExtraLanguagesGuard($this->createConnection($first, 'enabled'), $cache));

        // Another state shows whether the answer comes from the cache or from the database
        $guard = new ExtraLanguagesGuard($this->createConnection($second, null), $cache);
        $isSame ? $this->assertRefuses($guard) : $this->assertSaves($guard);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function provideDatabases(): iterable
    {
        $url = 'mysql://%s@%s/%s';
        yield 'another password in the URL' => [
            ['url' => sprintf($url, 'user:one', 'db:3306', 'site')],
            ['url' => sprintf($url, 'user:two', 'db:3306', 'site')],
            true,
        ];
        yield 'another host in the URL' => [
            ['url' => sprintf($url, 'user:one', 'db:3306', 'site')],
            ['url' => sprintf($url, 'user:one', 'other:3306', 'site')],
            false,
        ];
        yield 'another database in the URL' => [
            ['url' => sprintf($url, 'user:one', 'db:3306', 'site')],
            ['url' => sprintf($url, 'user:one', 'db:3306', 'shop')],
            false,
        ];
        yield 'another file in the URL' => [['url' => 'sqlite:///one.db'], ['url' => 'sqlite:///two.db'], false];
        yield 'another password' => [
            ['host' => 'db', 'dbname' => 'site', 'password' => 'one'],
            ['host' => 'db', 'dbname' => 'site', 'password' => 'two'],
            true,
        ];
        yield 'another database with read replicas' => [
            ['primary' => ['host' => 'db', 'dbname' => 'site']],
            ['primary' => ['host' => 'db', 'dbname' => 'shop']],
            false,
        ];
    }

    public function testBrokenCache(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new RuntimeException('No cache'));

        $this->assertSaves(new ExtraLanguagesGuard($this->createDatabase(null), $cache));
        $this->assertRefuses(new ExtraLanguagesGuard($this->createDatabase('enabled'), $cache));
    }

    /**
     * Also finds a method that is added later and changes data without asking the guard.
     */
    public function testEveryGatewayRefuses(): void
    {
        $guard = new ExtraLanguagesGuard($this->createDatabase('enabled'));

        foreach ($this->createGateways($guard) as $wrapper => $harmless) {
            $class = get_class($wrapper);
            $refused = 0;

            foreach ((new ReflectionClass($wrapper))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getName();
                $reads = preg_match('/^(__construct|load|list|count|find|is|can|get(?!FieldIdsByType))/', $name) === 1;
                if ($reads || in_array($name, $harmless, true)) {
                    continue;
                }

                try {
                    $method->invokeArgs($wrapper, $this->createArguments($method));
                    self::fail("$class::$name() saves");
                } catch (RuntimeException $e) {
                    self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage(), "$class::$name()");
                }
                ++$refused;
            }

            self::assertGreaterThan(2, $refused, $class);
        }
    }

    /**
     * @return iterable<object, list<string>> gateway => methods that change something in which no translation can be lost
     */
    private function createGateways(ExtraLanguagesGuard $guard): iterable
    {
        yield new Content\Gateway\ExceptionConversion($this->createMock(Content\Gateway::class), $guard) => [
            'insertRelation', 'deleteRelation', 'deleteRelations', 'copyRelations', 'removeReverseFieldRelations',
            'removeRelationsByFieldDefinitionId',
        ];
        yield new Content\Type\Gateway\ExceptionConversion($this->createMock(Content\Type\Gateway::class), $guard) => [
            'insertGroup', 'updateGroup', 'deleteGroup', 'insertGroupAssignment', 'deleteGroupAssignment',
            'deleteGroupAssignmentsForType',
        ];
        yield new Content\Language\Gateway\ExceptionConversion(
            $this->createMock(Content\Language\Gateway::class),
            $guard
        ) => [];
        yield new Content\ObjectState\Gateway\ExceptionConversion(
            $this->createMock(Content\ObjectState\Gateway::class),
            $guard
        ) => ['setContentState', 'updateObjectStatePriority', 'updateObjectStateLinks', 'deleteObjectStateLinks'];
        yield new Content\UrlAlias\Gateway\ExceptionConversion(
            $this->createMock(Content\UrlAlias\Gateway::class),
            $guard
        ) => ['setTable'];
    }

    private function assertSaves(ExtraLanguagesGuard $guard): void
    {
        $guard->refuseSaving();
        $this->addToAssertionCount(1);
    }

    private function assertRefuses(ExtraLanguagesGuard $guard): void
    {
        try {
            $guard->refuseSaving();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());

            return;
        }
        self::fail('Saving was not refused');
    }

    /**
     * @param array<string, mixed> $params
     */
    private function createConnection(
        array $params,
        ?string $state
    ): Connection {
        $database = $this->createDatabase($state);
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn($params);
        $connection->method('getSchemaManager')->willReturn($database->getSchemaManager());
        $connection->method('fetchOne')->willReturnCallback([$database, 'fetchOne']);

        return $connection;
    }

    private function createDatabase(?string $state): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createTable($connection, $state);

        return $connection;
    }

    private function createTable(
        Connection $connection,
        ?string $state
    ): void {
        $connection->executeStatement('CREATE TABLE ' . self::TABLE . ' (name VARCHAR(60) PRIMARY KEY, value TEXT)');
        if ($state !== null) {
            $connection->insert(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }
    }

    /**
     * @return array<mixed>
     */
    private function createArguments(ReflectionMethod $method): array
    {
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isOptional()) {
                break;
            }
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : 'int';
            $values = ['int' => 1, 'string' => '', 'array' => [], 'bool' => false, 'float' => 1.0];
            if (isset($values[$name])) {
                $arguments[] = $values[$name];
            } elseif (class_exists($name) || interface_exists($name)) {
                $arguments[] = $this->createMock($name);
            } else {
                self::fail("No value for the type $name");
            }
        }

        return $arguments;
    }
}
