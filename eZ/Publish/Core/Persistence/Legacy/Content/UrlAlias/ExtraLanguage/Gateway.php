<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage;

use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as LanguageGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;

/**
 * The URL aliases in the content languages beyond the 62 with a bit. Their rows are those of the table with the other
 * URL aliases, with the id of a language instead of a mask. Many rules need both tables, so both can be read here.
 *
 * @internal
 *
 * @phpstan-type TRow array{id: int, link: int, parent: int, text: string, text_md5: string, action: string, action_type: string, is_alias: int, is_original: int, alias_redirects: int, lang_mask: int, language_id: int}
 */
abstract class Gateway
{
    public const TABLE = LanguageGateway::URL_ALIAS_TABLE;
    public const MAIN_TABLE = UrlAliasGateway::TABLE;

    protected const COLUMNS = [
        'id', 'link', 'parent', 'text', 'text_md5', 'action', 'action_type', 'is_alias', 'is_original',
        'alias_redirects',
    ];

    protected const TEXT_COLUMNS = ['text', 'text_md5', 'action', 'action_type'];

    /**
     * @param self::TABLE|self::MAIN_TABLE $table
     * @param array<string, int|string|list<int>|list<string>> $filter column => value, or a list of values one of which
     *        it has; at least one column
     *
     * @return list<TRow> sorted by parent, text_md5 and language; 0 as "lang_mask" of the one table and as "language_id"
     *         of the other
     */
    abstract public function find(
        string $table,
        array $filter
    ): array;

    /**
     * @param array<string, int|string> $row of TABLE
     */
    abstract public function insert(array $row): void;

    /**
     * @param array<string, int|string> $values
     */
    abstract public function update(
        int $parentId,
        string $textMD5,
        int $languageId,
        array $values
    ): void;

    /**
     * @param array<string, int|string|list<int>|list<string>> $filter as for find()
     *
     * @return int the number of rows of TABLE that were there
     */
    abstract public function delete(array $filter): int;

    /**
     * Deletes the rows of TABLE that lead to a location which does not exist.
     */
    abstract public function deleteWithoutLocation(): int;

    /**
     * Deletes the rows of both tables whose parent is in none of them.
     */
    abstract public function deleteWithoutParent(): int;

    /**
     * Deletes the former addresses of both tables that lead to an entry which is in none of them.
     */
    abstract public function deleteWithBrokenLink(): int;

    /**
     * Deletes the places without a destination that have nothing below them in any of the two tables.
     */
    abstract public function deletePlacesWithoutChildren(): int;

    /**
     * @param array<string, mixed> $row
     *
     * @return TRow
     */
    protected function convert(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'link' => (int)$row['link'],
            'parent' => (int)$row['parent'],
            'text' => (string)$row['text'],
            'text_md5' => (string)$row['text_md5'],
            'action' => (string)$row['action'],
            'action_type' => (string)$row['action_type'],
            'is_alias' => (int)$row['is_alias'],
            'is_original' => (int)$row['is_original'],
            'alias_redirects' => (int)$row['alias_redirects'],
            'lang_mask' => (int)($row['lang_mask'] ?? 0),
            'language_id' => (int)($row['language_id'] ?? 0),
        ];
    }
}
