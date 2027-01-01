<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage;

use eZ\Publish\Core\Base\Exceptions\BadStateException;
use eZ\Publish\Core\Base\Exceptions\InvalidArgumentException;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;

/**
 * URL aliases in the content languages beyond the 62 with a bit, by the rules of Exponential.
 *
 * The address of a location has the same id in both tables, so what is below it has one parent and a path can go through
 * both. Below one parent a text belongs to one destination in both tables together; former addresses give way. A
 * translation has an address only next to the one of the main language, and goes with it when it moves.
 *
 * While a website has no such language, nothing is asked or written here.
 *
 * @internal
 *
 * @phpstan-import-type TRow from Gateway
 */
final class ExtraLanguageAliases
{
    private const EMPTY_TEXT_MD5 = 'd41d8cd98f00b204e9800998ecf8427e';

    /** In bytes: a database may count them and not the characters */
    private const MAX_ACTION_LENGTH = 255;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard
     */
    private $guard;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages
     */
    private $languages;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway
     */
    private $gateway;

    /**
     * @var UrlAliasGateway
     */
    private $urlAliasGateway;

    public function __construct(
        ExtraLanguagesGuard $guard,
        ExtraLanguages $languages,
        Gateway $gateway,
        UrlAliasGateway $urlAliasGateway
    ) {
        $this->guard = $guard;
        $this->languages = $languages;
        $this->gateway = $gateway;
        $this->urlAliasGateway = $urlAliasGateway;
    }

    public function isEnabled(): bool
    {
        return $this->guard->hasExtraLanguages();
    }

    // ---- Reading ----

    /**
     * @param list<string> $textHashes of the elements of a path
     *
     * @return array<string, mixed> data for the mapper, empty if the path leads nowhere
     */
    public function loadByPath(array $textHashes): array
    {
        $chains = [0 => []];
        $lastLevel = count($textHashes) - 1;
        foreach ($textHashes as $level => $textHash) {
            $rows = $this->findInBoth(['parent' => array_keys($chains), 'text_md5' => $textHash]);
            usort($rows, function (array $a, array $b): int {
                return $this->getRank($a) <=> $this->getRank($b);
            });
            $longer = [];
            foreach ($rows as $row) {
                $chain = array_merge($chains[$row['parent']], [$row]);
                // The last element: the address in use before a former one, wherever its parents are
                $key = $level === $lastLevel ? $row['parent'] . '-' . $row['id'] : $row['link'];
                if (!isset($longer[$key]) || $this->countFormer($chain) < $this->countFormer($longer[$key])) {
                    $longer[$key] = $chain;
                }
            }
            $chains = $longer;
        }
        if ($chains === []) {
            return [];
        }

        $chains = array_values($chains);
        usort($chains, function (
            array $a,
            array $b
        ): int {
            $lastA = $a[count($a) - 1];
            $lastB = $b[count($b) - 1];

            return [$lastA['action'] === UrlAliasGateway::NOP_ACTION, $this->countFormer($a), $this->getRank($lastA)]
                <=> [$lastB['action'] === UrlAliasGateway::NOP_ACTION, $this->countFormer($b), $this->getRank($lastB)];
        });
        $chain = $chains[0];
        $data = $chain[$lastLevel];
        $data['is_path_history'] = $this->countFormer($chain) > 0;

        return $this->complete(
            $data,
            $data['action_type'] === 'eznode' && $data['is_alias'] === 0 ? $this->loadPathDataOfChain($chain) : null
        );
    }

    /**
     * The entry at a place, whichever table it is in: the one in use if there are several.
     *
     * @return array<string, mixed> data for the mapper, empty if there is none
     */
    public function loadAt(
        int $parentId,
        string $textMD5
    ): array {
        $rows = $this->findInBoth(['parent' => $parentId, 'text_md5' => $textMD5]);
        usort($rows, function (array $a, array $b): int {
            return $this->getRank($a) <=> $this->getRank($b);
        });

        return $rows === [] ? [] : $this->complete($rows[0]);
    }

    /**
     * @param array<int, array<string, mixed>> $entries those of the other table
     *
     * @return list<array<string, mixed>> data for the mapper, one for each place
     */
    public function addLocationEntries(
        int $locationId,
        bool $isCustom,
        array $entries
    ): array {
        $places = [];
        foreach ($entries as $entry) {
            $places[$entry['parent'] . '-' . $entry['text_md5']] = $entry;
        }
        foreach ($this->gateway->find(Gateway::TABLE, [
            'action' => 'eznode:' . $locationId,
            'is_original' => 1,
            'is_alias' => (int)$isCustom,
        ]) as $row) {
            $places[$row['parent'] . '-' . $row['text_md5']] = $places[$row['parent'] . '-' . $row['text_md5']] ?? $row;
        }
        if (!$isCustom && count($places) > 1) {
            // The empty path stands for the start page of the site and only counts if there is no other one
            $places = array_filter($places, static function (array $entry): bool {
                return (string)$entry['text'] !== '';
            });
        }

        $codes = $this->getLanguageCodes();

        return array_values(array_map(
            function (array $entry) use ($codes): array {
                return $this->complete($entry, null, $codes);
            },
            $places
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $entries those of the other table, from the first one on
     *
     * @return list<array<string, mixed>> data for the mapper, one for each place
     */
    public function addGlobalEntries(
        array $entries,
        ?int $languageId,
        int $offset,
        int $limit
    ): array {
        $filter = ['action_type' => 'module', 'is_original' => 1, 'is_alias' => 1];
        $rows = $languageId === 0
            ? []
            : $this->gateway->find(
                Gateway::TABLE,
                $languageId === null ? $filter : $filter + ['language_id' => $languageId]
            );
        $places = [];
        foreach (array_merge($entries, $rows) as $entry) {
            $places[$entry['parent'] . '-' . $entry['text_md5']] = [(int)$entry['parent'], (string)$entry['text_md5']];
        }
        uasort($places, static function (array $a, array $b): int {
            return $a <=> $b;
        });

        return array_values(array_filter(array_map(
            function (array $place): array {
                return $this->loadAt(...$place);
            },
            array_slice($places, $offset, $limit === -1 ? null : $limit)
        )));
    }

    /**
     * Adds to an entry what it needs to become a URL alias: its other languages and the texts of its path.
     *
     * @param array<string, mixed> $entry of one of the two tables
     * @param list<list<array<string, mixed>>>|null $pathData
     * @param array<int, string>|null $codes of the extra languages by id
     *
     * @return array<string, mixed>
     */
    public function complete(
        array $entry,
        ?array $pathData = null,
        ?array $codes = null
    ): array {
        $codes = $codes ?? $this->getLanguageCodes();
        $pathData = $pathData ?? $this->loadPathData((int)$entry['id']);
        $lastRows = array_pop($pathData) ?? [];
        $entry['extra_language_codes'] = [];
        foreach ($this->gateway->find(Gateway::TABLE, [
            'parent' => (int)$entry['parent'],
            'text_md5' => (string)$entry['text_md5'],
            'action' => (string)$entry['action'],
            'is_alias' => (int)$entry['is_alias'],
            'is_original' => (int)$entry['is_original'],
        ]) as $row) {
            if (isset($codes[$row['language_id']])) {
                $entry['extra_language_codes'][] = $codes[$row['language_id']];
                // Added to an alias that was there first, the same alias in another language can have an id of its own
                $lastRows[] = $row;
            }
        }
        $pathData[] = $lastRows;
        $entry['raw_path_data'] = array_map(
            static function (array $rows) use ($codes): array {
                return array_map(
                    static function (array $row) use ($codes): array {
                        return ($row['language_id'] ?? 0) === 0
                            ? $row
                            : $row + ['extra_language_code' => $codes[$row['language_id']] ?? null];
                    },
                    $rows
                );
            },
            $pathData
        );

        return $entry;
    }

    /**
     * @return list<list<TRow>> the rows of both tables for each element of the path
     *
     * @throws BadStateException if there is no entry with the id of a parent
     */
    private function loadPathData(int $id): array
    {
        $pathData = [];
        while ($id !== 0) {
            $rows = $this->findInBoth(['id' => $id]);
            if ($rows === []) {
                $path = implode('/', array_map(static function (array $level): string {
                    return $level[0]['text'];
                }, $pathData));

                throw new BadStateException(
                    'id',
                    "Unable to load path data, path '{$path}' is broken, alias with ID '{$id}' not found. " .
                    'To fix all broken paths run the ezplatform:urls:regenerate-aliases command'
                );
            }
            array_unshift($pathData, $rows);
            $id = $rows[0]['parent'];
        }

        return $pathData;
    }

    /**
     * @param list<TRow> $chain
     *
     * @return list<list<TRow>>
     */
    private function loadPathDataOfChain(array $chain): array
    {
        return array_map(
            function (array $row): array {
                return $this->findInBoth([
                    'parent' => $row['parent'],
                    'action' => $row['action'],
                    'id' => $row['id'],
                ]);
            },
            $chain
        );
    }

    // ---- Saving ----

    /**
     * Whether another destination has a text in an extra language. Former addresses give way.
     */
    public function isTaken(
        int $parentId,
        string $textMD5,
        string $action
    ): bool {
        return $this->isEnabled() && $this->hasOther(
            $this->gateway->find(Gateway::TABLE, ['parent' => $parentId, 'text_md5' => $textMD5]),
            $action
        );
    }

    /**
     * The same in both tables, for an address in an extra language.
     */
    public function isTakenInBoth(
        int $parentId,
        string $textMD5,
        string $action
    ): bool {
        return $this->hasOther($this->findInBoth(['parent' => $parentId, 'text_md5' => $textMD5]), $action);
    }

    /**
     * Makes a text the address of a location in an extra language; the one before stays as a former one that leads to it.
     * Without an address in a language with a bit nothing is saved, as in Exponential.
     */
    public function publish(
        string $action,
        int $parentId,
        string $text,
        int $languageId
    ): void {
        $this->guard->refuseSaving();
        $id = null;
        foreach ($this->findAddresses([$action]) as $row) {
            if ($id === null || $row['parent'] === $parentId) {
                $id = $row['id'];
            }
            if ($row['parent'] === $parentId) {
                break;
            }
        }
        if ($id !== null) {
            $this->storeAddress($action, $parentId, $text, $languageId, $id);
        }
    }

    /**
     * After the address of a location was saved in a language with a bit: those in extra languages go with it, and so does
     * what is below them. Changes nothing when it stayed where it was.
     */
    public function follow(
        string $action,
        int $parentId,
        int $id
    ): void {
        if (!$this->startSaving()) {
            return;
        }
        foreach ($this->gateway->find(
            Gateway::TABLE,
            ['action' => $action, 'is_original' => 1, 'is_alias' => 0]
        ) as $row) {
            if ($row['parent'] !== $parentId || $row['id'] !== $id) {
                $text = $this->findFreeText($parentId, $row['text'], $action);
                $this->storeAddress($action, $parentId, $text, $row['language_id'], $id);
            }
        }
        foreach ($this->gateway->find(
            Gateway::MAIN_TABLE,
            ['action' => $action, 'link' => $id, 'is_original' => 0]
        ) as $row) {
            $this->moveBelow($row['id'], $id);
        }
    }

    /**
     * What is below one entry goes below another.
     */
    public function moveBelow(
        int $fromId,
        int $toId
    ): void {
        if ($fromId === $toId || !$this->startSaving()) {
            return;
        }
        $rows = $this->gateway->find(Gateway::TABLE, ['parent' => $fromId]);
        if ($rows === []) {
            return;
        }
        $there = [];
        foreach ($this->gateway->find(Gateway::TABLE, ['parent' => $toId]) as $row) {
            $there[$row['text_md5'] . '-' . $row['language_id']] = $row;
        }
        foreach ($rows as $row) {
            $this->gateway->delete(['parent' => $fromId] + $this->getKey($row));
            $other = $there[$row['text_md5'] . '-' . $row['language_id']] ?? null;
            // A former address gives way, and of two of the same destination one is enough
            if (
                $other !== null
                && $other['is_original'] === 1
                && ($row['is_original'] === 0 || $other['action'] === $row['action'])
            ) {
                continue;
            }
            $row['parent'] = $toId;
            if ($row['is_original'] === 1) {
                $row['text'] = $this->findFreeText($toId, $row['text'], $row['action']);
                $row['text_md5'] = $this->getHash($row['text']);
            }
            $this->store($row);
        }
    }

    /**
     * @throws InvalidArgumentException if a destination does not fit, which a database may cut without an error
     */
    public function checkAction(string $action): void
    {
        if (strlen($action) > self::MAX_ACTION_LENGTH) {
            throw new InvalidArgumentException('$resource', sprintf(
                'The destination of a URL alias in this language can have %d bytes, and this one has %d',
                self::MAX_ACTION_LENGTH,
                strlen($action)
            ));
        }
    }

    /**
     * @return bool false if the place has another destination, or this one in the same language already
     */
    public function createAlias(
        int $parentId,
        string $text,
        string $action,
        int $languageId,
        bool $isForward
    ): bool {
        $this->guard->refuseSaving();
        $textMD5 = $this->getHash($text);
        $rows = $this->findInBoth(['parent' => $parentId, 'text_md5' => $textMD5]);
        if ($this->hasOther($rows, $action)) {
            return false;
        }
        $id = null;
        foreach ($rows as $row) {
            if ($row['language_id'] === $languageId && $row['is_original'] === 1) {
                return false;
            }
            // The same alias in another language is the same element
            if ($row['action'] === $action && $row['is_alias'] === 1) {
                $id = $id ?? $row['id'];
            }
        }
        $id = $id ?? $this->urlAliasGateway->getNextId();
        $this->store([
            'id' => $id,
            'link' => $id,
            'parent' => $parentId,
            'text' => $text,
            'text_md5' => $textMD5,
            'action' => $action,
            'action_type' => explode(':', $action, 2)[0],
            'is_alias' => 1,
            'is_original' => 1,
            'alias_redirects' => (int)$isForward,
            'language_id' => $languageId,
        ]);

        return true;
    }

    /**
     * @return array<string, mixed> data for the mapper
     */
    public function loadCreatedAlias(
        int $parentId,
        string $textMD5,
        int $languageId
    ): array {
        $rows = $this->findInBoth([
            'parent' => $parentId,
            'text_md5' => $textMD5,
            'is_alias' => 1,
            'is_original' => 1,
        ]);
        foreach ($rows as $row) {
            if ($row['language_id'] === $languageId) {
                // With its other languages, those with a bit too
                return $this->complete($rows[0]['action'] === $row['action'] ? $rows[0] : $row);
            }
        }

        throw new BadStateException('$path', 'The new URL alias was removed at the same time');
    }

    /**
     * Where the elements below a place are: the link of an entry in an extra language.
     */
    public function findParentId(
        int $parentId,
        string $textMD5
    ): ?int {
        if (!$this->isEnabled()) {
            return null;
        }
        $rows = $this->gateway->find(Gateway::TABLE, ['parent' => $parentId, 'text_md5' => $textMD5]);
        usort($rows, static function (array $a, array $b): int {
            return $b['is_original'] <=> $a['is_original'];
        });

        return $rows[0]['link'] ?? null;
    }

    /**
     * Rows of URL aliases that are about to be removed, for keepPlaces().
     *
     * @param array<string, int|string|list<int>|list<string>> $filter
     *
     * @return list<TRow>
     */
    public function findAliases(array $filter): array
    {
        return $this->startSaving() ? $this->findInBoth($filter + ['is_alias' => 1]) : [];
    }

    /**
     * After entries were removed: a place takes the one of those that still have something below them.
     *
     * @param list<TRow> $removed
     */
    public function keepPlaces(array $removed): void
    {
        $rows = array_column($removed, null, 'id');
        if ($rows === []) {
            return;
        }
        $ids = array_keys($rows);
        $parentIds = array_column($this->findInBoth(['parent' => $ids]), 'parent');
        $left = array_diff($parentIds, array_column($this->findInBoth(['id' => $ids]), 'id'));
        foreach (array_unique($left) as $id) {
            $row = $rows[$id];
            $key = ['parent' => $row['parent'], 'text_md5' => $row['text_md5']];
            if ($this->gateway->find(Gateway::MAIN_TABLE, $key) === []) {
                $this->urlAliasGateway->insertRow($key + [
                    'id' => $id,
                    'link' => $id,
                    'text' => $row['text'],
                    'action' => UrlAliasGateway::NOP_ACTION,
                    'lang_mask' => 1,
                ]);
            }
        }
    }

    public function removeAlias(
        int $parentId,
        string $textMD5
    ): bool {
        return $this->startSaving()
            && $this->gateway->delete(['parent' => $parentId, 'text_md5' => $textMD5, 'is_alias' => 1]) > 0;
    }

    /**
     * Removes the entries of a destination.
     *
     * @param int|null $id only its generated entries with this id
     */
    public function remove(
        string $action,
        ?int $id = null
    ): void {
        if ($this->startSaving()) {
            $this->gateway->delete(['action' => $action] + ($id === null ? [] : ['is_alias' => 0, 'id' => $id]));
        }
    }

    /**
     * Removes the addresses in one language, the former ones too. Custom aliases stay, as in Exponential.
     *
     * @param list<string> $actions
     */
    public function removeTranslation(
        array $actions,
        int $languageId
    ): void {
        if ($this->startSaving()) {
            $this->gateway->delete(['action' => $actions, 'language_id' => $languageId, 'is_alias' => 0]);
        }
    }

    /**
     * Makes the addresses in languages that a location no longer has former ones.
     *
     * @param array<string> $languageCodes those it has
     */
    public function archive(
        string $action,
        int $parentId,
        array $languageCodes
    ): void {
        if (!$this->startSaving()) {
            return;
        }
        $codes = $this->getLanguageCodes();
        $rows = array_filter(
            $this->gateway->find(Gateway::TABLE, ['action' => $action, 'is_original' => 1, 'is_alias' => 0]),
            static function (array $row) use ($codes, $languageCodes): bool {
                return !in_array($codes[$row['language_id']] ?? '', $languageCodes, true);
            }
        );
        if ($rows === []) {
            return;
        }
        $present = $this->urlAliasGateway->loadAutogeneratedEntry($action, $parentId);
        foreach ($rows as $row) {
            $this->makeFormer($row, (int)($present['id'] ?? $row['id']));
        }
    }

    /**
     * Makes the addresses of a location former ones before it changes places with another.
     *
     * @return list<TRow> what they were
     */
    public function archiveBeforeSwap(string $action): array
    {
        if (!$this->startSaving()) {
            return [];
        }
        $rows = $this->gateway->find(Gateway::TABLE, ['action' => $action, 'is_original' => 1, 'is_alias' => 0]);
        foreach ($rows as $row) {
            $this->makeFormer($row, $row['link']);
        }

        return $rows;
    }

    /**
     * Gives copied locations the addresses of the original ones. Their addresses in the other table are there already.
     *
     * @param array<string, string> $actionMap action of the original => action of the copy
     */
    public function copyAddresses(array $actionMap): void
    {
        if ($actionMap === [] || !$this->startSaving()) {
            return;
        }
        $rows = $this->gateway->find(
            Gateway::TABLE,
            ['action' => array_map('strval', array_keys($actionMap)), 'is_original' => 1, 'is_alias' => 0]
        );
        if ($rows === []) {
            return;
        }
        $addresses = [];
        foreach ($this->findAddresses(array_values($actionMap)) as $address) {
            $addresses[$address['action']] = $addresses[$address['action']] ?? $address;
        }
        foreach ($rows as $row) {
            $action = $actionMap[$row['action']];
            if (isset($addresses[$action])) {
                $parentId = $addresses[$action]['parent'];
                $this->storeAddress(
                    $action,
                    $parentId,
                    $this->findFreeText($parentId, $row['text'], $action),
                    $row['language_id'],
                    $addresses[$action]['id']
                );
            }
        }
    }

    /**
     * @return list<TRow> what is below an entry, former addresses too
     */
    public function loadBelow(
        int $parentId,
        bool $isAlias
    ): array {
        return $this->isEnabled()
            ? $this->gateway->find(
                Gateway::TABLE,
                ['parent' => $parentId, 'is_alias' => (int)$isAlias] + ($isAlias ? [] : ['action_type' => 'eznode'])
            )
            : [];
    }

    /**
     * Removes what leads nowhere from both tables, apart from the entries of the other table without a location.
     *
     * @return int the number of removed rows
     */
    public function deleteCorrupted(): int
    {
        $this->guard->refuseSaving();

        return $this->gateway->deleteWithoutLocation()
            + $this->gateway->deleteWithoutParent()
            + $this->gateway->deleteWithBrokenLink()
            + $this->gateway->deletePlacesWithoutChildren();
    }

    /**
     * Former addresses lead to the present one in their language again.
     */
    public function repair(string $action): void
    {
        if (!$this->startSaving()) {
            return;
        }
        $rows = $this->gateway->find(Gateway::TABLE, ['action' => $action, 'is_alias' => 0]);
        $existing = [0 => true] + array_fill_keys(
            array_column($this->findInBoth(['id' => array_column($rows, 'parent')]), 'id'),
            true
        );
        $present = [];
        foreach ($rows as $row) {
            if ($row['is_original'] === 1 && isset($existing[$row['parent']])) {
                $present[$row['language_id']] = $row;
            }
        }
        foreach ($rows as $row) {
            $address = $present[$row['language_id']] ?? null;
            if ($row['is_original'] === 1 || $address === null || $row['link'] === $address['link']) {
                continue;
            }
            $parentId = isset($existing[$row['parent']]) ? $row['parent'] : $address['parent'];
            if (
                $parentId !== $row['parent']
                && $this->gateway->find(Gateway::TABLE, ['parent' => $parentId] + $this->getKey($row)) !== []
            ) {
                // The address leads somewhere else by now, so this part of the past cannot come back
                $this->gateway->delete($this->getKey($row));
                continue;
            }
            $this->gateway->update(
                $row['parent'],
                $row['text_md5'],
                $row['language_id'],
                ['link' => $address['link'], 'parent' => $parentId]
            );
        }
    }

    /**
     * @return bool whether there is something to save here
     */
    private function startSaving(): bool
    {
        $this->guard->refuseSaving();

        return $this->guard->hasExtraLanguages();
    }

    private function storeAddress(
        string $action,
        int $parentId,
        string $text,
        int $languageId,
        int $id
    ): void {
        $textMD5 = $this->getHash($text);
        $isStored = false;
        foreach ($this->gateway->find(
            Gateway::TABLE,
            ['action' => $action, 'language_id' => $languageId, 'is_alias' => 0]
        ) as $row) {
            if ($row['parent'] === $parentId && $row['text_md5'] === $textMD5) {
                $isStored = $row['id'] === $id
                    && $row['link'] === $id
                    && $row['text'] === $text
                    && $row['is_original'] === 1;
            } elseif ($row['is_original'] === 1 || $row['id'] === $id) {
                $this->makeFormer($row, $id);
            } elseif ($row['link'] !== $id) {
                $this->gateway->update($row['parent'], $row['text_md5'], $languageId, ['link' => $id]);
            }
        }
        if ($isStored) {
            return;
        }
        // A former address or an alias at this place gives way: they have the same key
        $this->store([
            'id' => $id,
            'link' => $id,
            'parent' => $parentId,
            'text' => $text,
            'text_md5' => $textMD5,
            'action' => $action,
            'action_type' => explode(':', $action, 2)[0],
            'is_alias' => 0,
            'is_original' => 1,
            'alias_redirects' => 1,
            'language_id' => $languageId,
        ]);
    }

    /**
     * A former address has an id of its own: only those in use share the one of the element.
     *
     * @param TRow $row
     */
    private function makeFormer(
        array $row,
        int $link
    ): void {
        $this->gateway->update($row['parent'], $row['text_md5'], $row['language_id'], [
            'is_original' => 0,
            'link' => $link,
            'id' => $this->urlAliasGateway->getNextId(),
        ]);
    }

    /**
     * @param array<string, int|string> $row takes the place of the one with its key
     */
    private function store(array $row): void
    {
        unset($row['lang_mask']);
        $key = [
            'parent' => (int)$row['parent'],
            'text_md5' => (string)$row['text_md5'],
            'language_id' => (int)$row['language_id'],
        ];
        if ($this->gateway->find(Gateway::TABLE, $key) === []) {
            $this->gateway->insert($row);
        } else {
            $this->gateway->update(
                $key['parent'],
                $key['text_md5'],
                $key['language_id'],
                array_diff_key($row, $key)
            );
        }
    }

    private function findFreeText(
        int $parentId,
        string $text,
        string $action
    ): string {
        $freeText = $text;
        for ($number = 2; $this->isTakenInBoth($parentId, $this->getHash($freeText), $action); ++$number) {
            $freeText = $text . $number;
        }

        return $freeText;
    }

    /**
     * The addresses of locations in languages with a bit. The empty text only counts if there is no other one.
     *
     * @param list<string> $actions
     *
     * @return list<TRow>
     */
    private function findAddresses(array $actions): array
    {
        $rows = $this->gateway->find(
            Gateway::MAIN_TABLE,
            ['action' => $actions, 'is_original' => 1, 'is_alias' => 0]
        );
        usort(
            $rows,
            static function (array $a, array $b): int {
                return ($a['text_md5'] === self::EMPTY_TEXT_MD5)
                    <=> ($b['text_md5'] === self::EMPTY_TEXT_MD5);
            }
        );

        return $rows;
    }

    /**
     * @param array<string, int|string|list<int>|list<string>> $filter
     *
     * @return list<TRow> those of languages with a bit first
     */
    private function findInBoth(array $filter): array
    {
        return array_merge($this->gateway->find(Gateway::MAIN_TABLE, $filter), $this->gateway->find(Gateway::TABLE, $filter));
    }

    /**
     * @param list<TRow> $rows
     */
    private function hasOther(
        array $rows,
        string $action
    ): bool {
        foreach ($rows as $row) {
            if (
                $row['action'] !== $action
                && $row['action'] !== UrlAliasGateway::NOP_ACTION
                && $row['is_original'] === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param TRow $row
     *
     * @return int the lower, the better: an entry in use, a place without a destination, a former address
     */
    private function getRank(array $row): int
    {
        if ($row['action'] === UrlAliasGateway::NOP_ACTION) {
            return 1;
        }

        return $row['is_original'] === 1 ? 0 : 2;
    }

    /**
     * @param list<TRow> $chain
     */
    private function countFormer(array $chain): int
    {
        return count(array_filter($chain, static function (array $row): bool {
            return $row['id'] !== $row['link'];
        }));
    }

    /**
     * @param TRow $row
     *
     * @return array{parent: int, text_md5: string, language_id: int}
     */
    private function getKey(array $row): array
    {
        return ['parent' => $row['parent'], 'text_md5' => $row['text_md5'], 'language_id' => $row['language_id']];
    }

    /**
     * @return array<int, string> by id
     */
    private function getLanguageCodes(): array
    {
        return array_column($this->languages->loadLanguages(), 'locale', 'id');
    }

    private function getHash(string $text): string
    {
        return md5(mb_strtolower($text, 'UTF-8'));
    }
}
