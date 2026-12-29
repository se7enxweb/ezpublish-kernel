<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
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

    private const TABLES = ['ezsite_data'];

    /** Seconds for which the answer is kept in the cache, and in a process that runs long. */
    private const CACHE_LIFETIME = 300;
    private const MEMORY_LIFETIME = 60;

    /** @var Connection */
    private $connection;

    /** @var CacheItemPoolInterface|null */
    private $cache;

    /** @var bool */
    private $isEnabled = false;

    /** @var int */
    private $validUntil = 0;

    public function __construct(
        Connection $connection,
        ?CacheItemPoolInterface $cache = null
    ) {
        $this->connection = $connection;
        $this->cache = $cache;
    }

    /**
     * @throws RuntimeException if the database has more than 62 languages switched on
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
     * When the state cannot be read, saving goes on as before.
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
            return false;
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
        $schemaManager = $this->connection->getSchemaManager();
        foreach (self::TABLES as $table) {
            // A failed query would end the transaction on PostgreSQL
            if ($schemaManager->tablesExist([$table])) {
                $state = $this->connection->fetchOne(
                    'SELECT value FROM ' . $table . ' WHERE name = ?',
                    [self::STATE_NAME]
                );

                return in_array($state, [self::STATE_ENABLED, self::STATE_PENDING], true);
            }
        }

        return false;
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
