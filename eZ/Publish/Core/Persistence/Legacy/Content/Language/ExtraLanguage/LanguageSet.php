<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use InvalidArgumentException;

/**
 * A set of content languages: the mask with the languages that have a bit, and the ids of the extra ones that have none.
 *
 * There are 62 bits. An extra language has an odd id from FIRST_EXTRA_ID upwards, which must never get into a mask: read
 * as one, it is several other languages. So a mask is only made here from ids whose kind has been looked at.
 *
 * A set never changes: with(), without() and union() return another one.
 *
 * @internal
 */
final class LanguageSet
{
    public const FIRST_EXTRA_ID = 1000000001;

    private const ALWAYS_AVAILABLE = 1;

    /**
     * @var int
     */
    private $mask;

    /** @var int[] sorted, each once */
    private $extraIds;

    /**
     * @param int[] $extraIds sorted, each once
     */
    private function __construct(
        int $mask,
        array $extraIds
    ) {
        $this->mask = $mask;
        $this->extraIds = $extraIds;
    }

    /**
     * @param int[] $extraIds
     *
     * @throws InvalidArgumentException if one of the ids is not that of an extra language
     */
    public static function fromMask(
        int $mask,
        array $extraIds = []
    ): self {
        foreach ($extraIds as $id) {
            if (!self::isExtraId($id)) {
                throw new InvalidArgumentException(sprintf('%d is not the id of an extra language', $id));
            }
        }

        return self::create($mask, $extraIds);
    }

    /**
     * @param int[] $languageIds of both kinds
     *
     * @throws InvalidArgumentException if one of the ids is not that of a language
     */
    public static function fromLanguageIds(
        array $languageIds,
        bool $isAlwaysAvailable = false
    ): self {
        $set = new self($isAlwaysAvailable ? self::ALWAYS_AVAILABLE : 0, []);
        foreach ($languageIds as $id) {
            $set = $set->with($id);
        }

        return $set;
    }

    /**
     * Whether a number is the id of an extra language; false for the bit of a language, with and without the one for
     * "always available" that a column "language_id" can have.
     */
    public static function isExtraId(int $id): bool
    {
        $bits = $id & ~self::ALWAYS_AVAILABLE;

        return $id >= self::FIRST_EXTRA_ID && $bits !== $id && ($bits & ($bits - 1)) !== 0;
    }

    /**
     * For a column "language_mask": no extra language is in it.
     */
    public function getMask(): int
    {
        return $this->mask;
    }

    /**
     * @return int[]
     */
    public function getExtraIds(): array
    {
        return $this->extraIds;
    }

    /**
     * @return int[] the ids of all languages, those with a bit first
     */
    public function getLanguageIds(): array
    {
        $ids = [];
        for ($bit = 1; $bit <= 8 * PHP_INT_SIZE - 2; ++$bit) {
            if (($this->mask & (1 << $bit)) !== 0) {
                $ids[] = 1 << $bit;
            }
        }

        return array_merge($ids, $this->extraIds);
    }

    public function isAlwaysAvailable(): bool
    {
        return ($this->mask & self::ALWAYS_AVAILABLE) !== 0;
    }

    /**
     * Whether no language is in it; "always available" is none.
     */
    public function isEmpty(): bool
    {
        return ($this->mask & ~self::ALWAYS_AVAILABLE) === 0 && $this->extraIds === [];
    }

    public function has(int $languageId): bool
    {
        return self::isExtraId($languageId)
            ? in_array($languageId, $this->extraIds, true)
            : ($this->mask & self::getBit($languageId)) !== 0;
    }

    public function with(int $languageId): self
    {
        return self::isExtraId($languageId)
            ? self::create($this->mask, array_merge($this->extraIds, [$languageId]))
            : new self($this->mask | self::getBit($languageId), $this->extraIds);
    }

    public function without(int $languageId): self
    {
        return self::isExtraId($languageId)
            ? self::create($this->mask, array_diff($this->extraIds, [$languageId]))
            : new self($this->mask & ~self::getBit($languageId), $this->extraIds);
    }

    public function union(self $other): self
    {
        return self::create($this->mask | $other->mask, array_merge($this->extraIds, $other->extraIds));
    }

    public function equals(self $other): bool
    {
        return $this->mask === $other->mask && $this->extraIds === $other->extraIds;
    }

    /**
     * @param int[] $extraIds
     */
    private static function create(
        int $mask,
        array $extraIds
    ): self {
        $extraIds = array_unique($extraIds);
        sort($extraIds);

        return new self($mask, $extraIds);
    }

    private static function getBit(int $languageId): int
    {
        if ($languageId < 2 || ($languageId & ($languageId - 1)) !== 0) {
            throw new InvalidArgumentException(sprintf('%d is not the id of a language', $languageId));
        }

        return $languageId;
    }
}
