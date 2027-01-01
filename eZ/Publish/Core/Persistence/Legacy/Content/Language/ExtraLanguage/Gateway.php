<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use eZ\Publish\SPI\Persistence\Content\Language;
use RuntimeException;

/**
 * The tables that list what exists in the content languages beyond the 62 with a bit. Exponential has the same
 * ones. Values and names of content are in the tables of the other languages, with the language code and 0 as id.
 *
 * @internal
 */
abstract class Gateway
{
    public const LANGUAGE_TABLE = 'exp_language';
    public const CONTENT_TABLE = 'exp_content_translation';
    public const CONTENT_TYPE_TABLE = 'exp_class_translation';
    public const OBJECT_STATE_TABLE = 'exp_state_translation';
    public const URL_ALIAS_TABLE = 'exp_urlalias';

    /** The entry with the highest id ever given, so that the id of a removed language is not used again */
    public const LAST_ID_NAME = 'exp-extra-languages-last-id';

    public const TABLES = [
        self::LANGUAGE_TABLE,
        self::CONTENT_TABLE,
        self::CONTENT_TYPE_TABLE,
        self::OBJECT_STATE_TABLE,
        self::URL_ALIAS_TABLE,
    ];

    /** Values of the column "owner_type" of OBJECT_STATE_TABLE */
    public const OBJECT_STATE = 1;
    public const OBJECT_STATE_GROUP = 2;

    /**
     * @return list<array{id: int, locale: string, name: string, disabled: int}> sorted by id
     */
    abstract public function loadLanguages(): array;

    /**
     * The extra languages of all versions of content items, and the name of the version in each of them. "is_edited" is 1
     * for the language a draft was made for.
     *
     * @param int[] $contentIds
     *
     * @return list<array{contentobject_id: int, version: int, language_id: int, is_edited: int, locale: string, name: string|null}>
     *         sorted by the first three columns
     */
    abstract public function loadContentTranslations(array $contentIds): array;

    /**
     * The names of content types in extra languages, in all their versions.
     *
     * @param int[] $contentTypeIds
     *
     * @return list<array{contentclass_id: int, contentclass_version: int, language_id: int, locale: string, name: string}>
     *         sorted by the first three columns
     */
    abstract public function loadContentTypeTranslations(array $contentTypeIds): array;

    /**
     * @param int $ownerType OBJECT_STATE or OBJECT_STATE_GROUP
     * @param int[] $ownerIds
     *
     * @return list<array{owner_id: int, language_id: int, locale: string, name: string, description: string}> sorted by
     *         the first two columns; a missing description is an empty one, Oracle knows no difference
     */
    abstract public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array;

    /**
     * Adds a language with an id that no other one ever had.
     *
     * @return int the id
     *
     * @throws RuntimeException if such languages are not switched on completely yet, or another one was added at the
     *         same time
     */
    abstract public function insertLanguage(Language $language): int;

    abstract public function updateLanguage(Language $language): void;

    abstract public function deleteLanguage(int $languageId): void;

    /**
     * Whether something exists in the language, also a draft or an old version: nothing could show it without the
     * language.
     */
    abstract public function isLanguageUsed(int $languageId): bool;

    /**
     * Makes these the extra languages of a version, instead of those it had.
     *
     * @param array<int, bool> $languages by language id, whether the version was made for the language
     */
    abstract public function replaceContentTranslations(
        int $contentId,
        int $versionNo,
        array $languages
    ): void;

    /**
     * @param int|null $versionNo null for all versions
     * @param int|null $languageId null for all extra languages
     */
    abstract public function deleteContentTranslations(
        int $contentId,
        ?int $versionNo = null,
        ?int $languageId = null
    ): void;

    /**
     * Makes these the names of a content type in extra languages, instead of those it had.
     *
     * @param array<int, string> $names by language id
     */
    abstract public function replaceContentTypeTranslations(
        int $contentTypeId,
        int $status,
        array $names
    ): void;

    /**
     * Gives the names of one status of a content type to another one, which loses its own.
     */
    abstract public function moveContentTypeTranslations(
        int $contentTypeId,
        int $fromStatus,
        int $toStatus
    ): void;

    /**
     * Removes the names of content types that do not exist (any more).
     */
    abstract public function deleteTranslationsWithoutContentType(): void;

    /**
     * Makes these the translations of an object state or a group in extra languages, instead of those it had.
     *
     * @param int $ownerType OBJECT_STATE or OBJECT_STATE_GROUP
     * @param array<int, array{name: string, description: string}> $translations by language id
     */
    abstract public function replaceObjectStateTranslations(
        int $ownerType,
        int $ownerId,
        array $translations
    ): void;
}
