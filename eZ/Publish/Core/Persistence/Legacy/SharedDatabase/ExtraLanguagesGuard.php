<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Knows whether Exponential keeps more than 62 languages in the database, and refuses to save where that is not safe.
 *
 * Code that does not know the tables of the languages from the 63rd on would leave them out of every new version of a
 * content item, without an error. This platform knows them, so it only refuses while the answer cannot be read.
 *
 * It says so in the entry PLATFORM_NAME, and Exponential then allows more than 62 languages next to it.
 *
 * @see ExtraLanguagesSupport
 *
 * @internal
 */
class ExtraLanguagesGuard
{
    public const STATE_NAME = 'exp-extra-languages';
    public const STATE_ENABLED = 'enabled';

    /** Being switched on: refused too, so that no "allowed" of this moment stays in a cache afterwards. */
    public const STATE_PENDING = 'pending';

    /** Only for a version that knows the tables of the languages from the 63rd on, see ExtraLanguagesSupport */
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

    /** Repositories with databases of their own may share one cache. */
    private const CACHE_KEY = 'exp-extra-languages-';

    /** Seconds for which the answer is kept in the cache, and in a process that runs long. */
    private const CACHE_LIFETIME = 300;
    private const MEMORY_LIFETIME = 60;

    /** @var SiteData */
    private $siteData;

    /** @var CacheItemPoolInterface|null */
    private $cache;

    /** @var LoggerInterface|null */
    private $logger;

    /** @var bool */
    private $isSavingSupported;

    /** @var bool */
    private $isFailureLogged = false;

    /** @var bool */
    private $isEnabled = false;

    /** @var RuntimeException|null why the last answer could not be read */
    private $failure;

    /** @var int */
    private $validUntil = 0;

    /**
     * @param bool $isSavingSupported true in the service of this platform; without it, saving in such languages is refused
     */
    public function __construct(
        SiteData $siteData,
        ?CacheItemPoolInterface $cache = null,
        ?LoggerInterface $logger = null,
        bool $isSavingSupported = false
    ) {
        $this->siteData = $siteData;
        $this->cache = $cache;
        $this->logger = $logger;
        $this->isSavingSupported = $isSavingSupported;
    }

    /**
     * @throws RuntimeException if the database has more than 62 languages switched on, or if that cannot be read
     */
    public function refuseSaving(): void
    {
        if ($this->failure !== null) {
            // Asked again, although reading may go by the last answer for a while
            $this->validUntil = 0;
        }

        $hasExtraLanguages = $this->hasExtraLanguages();
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if (!$this->isSavingSupported && $hasExtraLanguages) {
            throw new RuntimeException(self::MESSAGE);
        }
        if ($hasExtraLanguages) {
            $obstacle = $this->getObstacle();
            if ($obstacle !== null) {
                throw new RuntimeException('Nothing was saved. This website uses more than 62 languages. ' . $obstacle);
            }
        }
    }

    /**
     * The note in the database can be older than the packages. Looks at classes only, and only on such a website.
     */
    protected function getObstacle(): ?string
    {
        return ExtraLanguagesSupport::getObstacle();
    }

    /**
     * Whether the database has, or is just getting, more than 62 languages. Reading and saving go by the same answer.
     *
     * @throws RuntimeException if that cannot be read, and the website can save in such languages. What is read without
     *         them would stay in the cache, and the next one to save it would remove them.
     */
    public function hasExtraLanguages(): bool
    {
        if ($this->validUntil <= time()) {
            $this->isEnabled = $this->find();
            if ($this->failure !== null && $this->isSavingSupported) {
                throw $this->failure;
            }
            $this->validUntil = time() + self::MEMORY_LIFETIME;
        }

        return $this->isEnabled;
    }

    /**
     * A database without the table for the state has no such languages: it never had them, or is just being installed.
     */
    private function find(): bool
    {
        $this->failure = null;
        $item = null;
        try {
            if ($this->cache !== null) {
                $item = $this->cache->getItem(self::CACHE_KEY . $this->siteData->getDatabaseId());
                if ($item->isHit()) {
                    return $item->get() === self::STATE_ENABLED;
                }
            }
        } catch (Throwable $e) {
            $item = null;
        }

        try {
            $isEnabled = in_array(
                $this->siteData->getValue(self::STATE_NAME),
                [self::STATE_ENABLED, self::STATE_PENDING],
                true
            );
        } catch (Throwable $e) {
            $this->failure = new RuntimeException(
                $e instanceof MissingRightException ? self::MISSING_RIGHT_MESSAGE : self::UNREADABLE_MESSAGE,
                0,
                $e
            );
            if ($this->logger !== null && !$this->isFailureLogged) {
                $this->isFailureLogged = true;
                $this->logger->warning(
                    'It could not be read whether this website uses more than 62 languages: {message}. Until ' .
                    'it can be read, nothing is saved, and languages from the 63rd on are not shown.',
                    ['message' => $e->getMessage(), 'exception' => $e]
                );
            }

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
}
