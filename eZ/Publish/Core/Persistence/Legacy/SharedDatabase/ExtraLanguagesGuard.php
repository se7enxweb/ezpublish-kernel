<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Refuses to save on a database in which Exponential keeps more than 62 languages.
 *
 * This version does not know the tables of the languages from the 63rd on. It would leave them out of every new
 * version of a content item, without an error. Reading is safe.
 *
 * A platform that knows these tables says so in the entry PLATFORM_NAME, and Exponential then allows more than 62
 * languages next to it. This version only refuses to save, so it must never write that entry.
 *
 * @internal
 */
class ExtraLanguagesGuard
{
    public const STATE_NAME = 'exp-extra-languages';
    public const STATE_ENABLED = 'enabled';

    /** Being switched on: refused too, so that no "allowed" of this moment stays in a cache afterwards. */
    public const STATE_PENDING = 'pending';

    /** Only for a version that knows the tables of the languages from the 63rd on. Never written here. */
    public const PLATFORM_NAME = 'exp-extra-languages-platform';

    public const MESSAGE = 'Nothing was saved. This website uses more than 62 languages, and this version of ' .
        'Exponential Platform does not support that: saving here would remove translations. Make the change in ' .
        'Exponential, or update Exponential Platform to a version that supports more than 62 languages.';

    public const UNREADABLE_MESSAGE = 'It could not be read from the database whether this website uses more than 62 ' .
        'languages. Going on without knowing it could lose translations, so nothing was saved. This is usually ' .
        'temporary: try again in a moment. If it stays, the log of the website names the reason.';

    public const MISSING_RIGHT_MESSAGE = 'The database user is not allowed to read the table ezsite_data. ' .
        'It says whether this website uses more than 62 languages, and going on without knowing it could lose ' .
        'translations, so nothing was saved. Give the database user the right to read this table.';

    private const TABLES = ['ezsite_data'];

    /** The state of PostgreSQL for a missing right */
    private const SQL_STATE_NO_RIGHT = '42501';

    /** The errors of MySQL and MariaDB for a table and a column */
    private const ERRORS_NO_RIGHT = [1142, 1143];

    /** Seconds for which the answer is kept in the cache, and in a process that runs long. */
    private const CACHE_LIFETIME = 300;
    private const MEMORY_LIFETIME = 60;

    /** @var Connection */
    private $connection;

    /** @var CacheItemPoolInterface|null */
    private $cache;

    /** @var LoggerInterface|null */
    private $logger;

    /** @var bool */
    private $isFailureLogged = false;

    /** @var bool */
    private $isEnabled = false;

    /** @var int */
    private $validUntil = 0;

    public function __construct(
        Connection $connection,
        ?CacheItemPoolInterface $cache = null,
        ?LoggerInterface $logger = null
    ) {
        $this->connection = $connection;
        $this->cache = $cache;
        $this->logger = $logger;
    }

    /**
     * @throws RuntimeException if the database has more than 62 languages switched on, or if that cannot be read
     */
    public function refuseSaving(): void
    {
        if ($this->validUntil <= time()) {
            $this->isEnabled = $this->find();
            $this->validUntil = time() + self::MEMORY_LIFETIME;
        }

        if ($this->isEnabled) {
            throw new RuntimeException(self::MESSAGE);
        }
    }

    /**
     * A database without the table for the state has no such languages.
     *
     * @throws RuntimeException if the state cannot be read. The next one to save asks again.
     */
    private function find(): bool
    {
        $item = null;
        try {
            if ($this->cache !== null) {
                $item = $this->cache->getItem($this->getCacheKey());
                if ($item->isHit()) {
                    return $item->get() === self::STATE_ENABLED;
                }
            }
        } catch (Throwable $e) {
            $item = null;
        }

        try {
            $isEnabled = $this->read();
        } catch (Throwable $e) {
            if ($this->logger !== null && !$this->isFailureLogged) {
                $this->isFailureLogged = true;
                $this->logger->warning(
                    'It could not be read whether this website uses more than 62 languages: {message}. Until it can be ' .
                    'read, nothing is saved.',
                    ['message' => $e->getMessage(), 'exception' => $e]
                );
            }

            throw new RuntimeException(
                $this->isMissingRight($e) ? self::MISSING_RIGHT_MESSAGE : self::UNREADABLE_MESSAGE,
                0,
                $e
            );
        }

        try {
            if ($this->cache !== null && $item !== null) {
                $item->set($isEnabled ? self::STATE_ENABLED : '');
                $item->expiresAfter(self::CACHE_LIFETIME);
                $this->cache->save($item);
            }
        } catch (Throwable $e) {
            // Asked again by the next process
        }

        return $isEnabled;
    }

    private function read(): bool
    {
        $missingRight = null;
        foreach (self::TABLES as $table) {
            if (!$this->canExist($table)) {
                continue;
            }

            try {
                $state = $this->connection->fetchOne(
                    'SELECT value FROM ' . $table . ' WHERE name = ?',
                    [self::STATE_NAME]
                );
            } catch (TableNotFoundException $e) {
                continue;
            } catch (DriverException $e) {
                // On PostgreSQL the table is there for certain, and the transaction can read no other one
                if (!$this->isMissingRight($e) || $this->connection->getDatabasePlatform() instanceof PostgreSqlPlatform) {
                    throw $e;
                }
                // MySQL says the same of a table that does not exist when the user has rights on single tables only
                $missingRight = $e;
                continue;
            }

            return in_array($state, [self::STATE_ENABLED, self::STATE_PENDING], true);
        }

        if ($missingRight !== null) {
            throw $missingRight;
        }

        return false;
    }

    /**
     * MySQL and PostgreSQL leave a table out of their lists that the user is not allowed to read.
     */
    private function canExist(string $table): bool
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof MySqlPlatform) {
            // The query itself tells: when it fails, it does no harm there
            return true;
        }
        if ($platform instanceof PostgreSqlPlatform) {
            // A failed query would end the transaction. This function finds the table without a right to it.
            return $this->connection->fetchOne('SELECT to_regclass(?)', [$table]) !== null;
        }

        return $this->connection->getSchemaManager()->tablesExist([$table]);
    }

    private function isMissingRight(Throwable $e): bool
    {
        return $e instanceof DriverException && (
            $e->getSQLState() === self::SQL_STATE_NO_RIGHT
            || in_array((int)$e->getErrorCode(), self::ERRORS_NO_RIGHT, true)
        );
    }

    /**
     * Repositories with databases of their own may share one cache.
     */
    private function getCacheKey(): string
    {
        $params = $this->connection->getParams();
        // With read replicas the address of the database is one level deeper
        $params = ($params['primary'] ?? $params['master'] ?? []) + $params;
        $database = [$this->getAddress((string)($params['url'] ?? ''))];
        foreach (['host', 'port', 'unix_socket', 'dbname', 'path'] as $name) {
            $database[] = (string)($params[$name] ?? '');
        }

        return 'exp-extra-languages-' . md5(implode('|', $database));
    }

    /**
     * Scheme, host, port and path of a URL. The user, the password and the options are left out.
     */
    private function getAddress(string $url): string
    {
        // parse_url() refuses a URL without a host, such as sqlite:///path
        $parts = parse_url((string)preg_replace('#^([a-z][a-z0-9+.-]*):///#i', '$1://localhost/', $url));
        if ($parts === false) {
            return '';
        }

        $address = [];
        foreach (['scheme', 'host', 'port', 'path'] as $name) {
            $address[] = (string)($parts[$name] ?? '');
        }

        return implode('|', $address);
    }
}
