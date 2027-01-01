<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use eZ\Publish\Core\Base\Exceptions\InvalidArgumentException;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\SPI\Persistence\Content\Language;

/**
 * What exists in the content languages beyond the 62 with a bit in the language masks, for the classes that make objects
 * from rows and for those that save them. While a website has no such language, nothing is asked or written here and
 * every list is empty.
 *
 * @internal
 *
 * @phpstan-type TContentTranslations array{languageCodes: list<string>, initialLanguageCode: string|null, names: array<string, string>}
 */
final class ExtraLanguages
{
    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard
     */
    private $guard;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway
     */
    private $gateway;

    public function __construct(
        ExtraLanguagesGuard $guard,
        Gateway $gateway
    ) {
        $this->guard = $guard;
        $this->gateway = $gateway;
    }

    /**
     * @return list<array{id: int, locale: string, name: string, disabled: int}> as rows of the table with the other
     *         languages
     */
    public function loadLanguages(): array
    {
        return $this->guard->hasExtraLanguages() ? $this->gateway->loadLanguages() : [];
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, array<int, TContentTranslations>> by content id and version number; "initialLanguageCode" is
     *         null if the version was made for a language with a bit
     */
    public function loadContentTranslations(array $contentIds): array
    {
        if ($contentIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $translations = [];
        foreach ($this->gateway->loadContentTranslations($contentIds) as $row) {
            $version = $translations[$row['contentobject_id']][$row['version']]
                ?? ['languageCodes' => [], 'initialLanguageCode' => null, 'names' => []];
            $version['languageCodes'][] = $row['locale'];
            if ($row['is_edited'] === 1) {
                $version['initialLanguageCode'] = $row['locale'];
            }
            if ($row['name'] !== null) {
                $version['names'][$row['locale']] = $row['name'];
            }
            $translations[$row['contentobject_id']][$row['version']] = $version;
        }

        return $translations;
    }

    /**
     * @param int[] $contentTypeIds
     *
     * @return array<int, array<int, array<string, string>>> names by content type id, status and language code
     */
    public function loadContentTypeNames(array $contentTypeIds): array
    {
        if ($contentTypeIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $names = [];
        foreach ($this->gateway->loadContentTypeTranslations($contentTypeIds) as $row) {
            $names[$row['contentclass_id']][$row['contentclass_version']][$row['locale']] = $row['name'];
        }

        return $names;
    }

    /**
     * @param int $ownerType Gateway::OBJECT_STATE or Gateway::OBJECT_STATE_GROUP
     * @param int[] $ownerIds
     *
     * @return array<int, array<string, array{name: string, description: string}>> by id and language code
     */
    public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array {
        if ($ownerIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $translations = [];
        foreach ($this->gateway->loadObjectStateTranslations($ownerType, $ownerIds) as $row) {
            $translations[$row['owner_id']][$row['locale']] = [
                'name' => $row['name'],
                'description' => $row['description'],
            ];
        }

        return $translations;
    }

    public function isEnabled(): bool
    {
        return $this->guard->hasExtraLanguages();
    }

    /**
     * @return int the id of the new language
     */
    public function createLanguage(Language $language): int
    {
        $this->guard->refuseSaving();

        return $this->gateway->insertLanguage($language);
    }

    public function updateLanguage(Language $language): void
    {
        $this->guard->refuseSaving();
        $this->gateway->updateLanguage($language);
    }

    public function deleteLanguage(int $languageId): void
    {
        $this->guard->refuseSaving();
        $this->gateway->deleteLanguage($languageId);
    }

    public function isLanguageUsed(int $languageId): bool
    {
        return $this->gateway->isLanguageUsed($languageId);
    }

    /**
     * The main language is the one that is always there, in Exponential too, and therefore needs a bit.
     *
     * @param string $subject of the message, such as "content type"
     * @param int|string $languageIdOrCode
     *
     * @throws InvalidArgumentException if the language is an extra one
     */
    public function requireMainLanguage(
        string $argumentName,
        string $subject,
        $languageIdOrCode
    ): void {
        foreach ($this->loadLanguages() as $language) {
            if ($language['id'] === $languageIdOrCode || $language['locale'] === $languageIdOrCode) {
                throw new InvalidArgumentException($argumentName, sprintf(
                    '%s cannot be the main language of the %s: only the first 62 languages of a website can. Choose '
                    . 'another main language and add %1$s as a translation',
                    $language['locale'],
                    $subject
                ));
            }
        }
    }

    public function isExtraLanguage(string $languageCode): bool
    {
        return $this->findId($languageCode) !== null;
    }

    /**
     * Saves which extra languages a version has; other languages are left out.
     *
     * @param string[] $languageCodes
     * @param string $initialLanguageCode the language the version was made for
     */
    public function saveContentTranslations(
        int $contentId,
        int $versionNo,
        array $languageCodes,
        string $initialLanguageCode
    ): void {
        if (!$this->startSaving()) {
            return;
        }

        $codes = array_fill_keys(array_merge($languageCodes, [$initialLanguageCode]), '');
        $languages = array_fill_keys(array_keys($this->filter($codes)), false);
        $initialLanguageId = $this->findId($initialLanguageCode);
        if ($initialLanguageId !== null) {
            $languages[$initialLanguageId] = true;
        }
        $this->gateway->replaceContentTranslations($contentId, $versionNo, $languages);
    }

    /**
     * @param int|null $versionNo null for all versions
     */
    public function deleteContentTranslations(
        int $contentId,
        ?int $versionNo = null
    ): void {
        if ($this->startSaving()) {
            $this->gateway->deleteContentTranslations($contentId, $versionNo);
        }
    }

    /**
     * @param int|null $versionNo null for all versions
     *
     * @return bool false for a language with a bit, which is not kept here
     */
    public function deleteContentTranslation(
        int $contentId,
        string $languageCode,
        ?int $versionNo = null
    ): bool {
        $languageId = $this->startSaving() ? $this->findId($languageCode) : null;
        if ($languageId === null) {
            return false;
        }
        $this->gateway->deleteContentTranslations($contentId, $versionNo, $languageId);

        return true;
    }

    /**
     * Saves the names of a content type in extra languages; others among the names are left out.
     *
     * @param array<string, string> $names by language code
     */
    public function saveContentTypeNames(
        int $contentTypeId,
        int $status,
        array $names
    ): void {
        if ($this->startSaving()) {
            $this->gateway->replaceContentTypeTranslations($contentTypeId, $status, $this->filter($names));
        }
    }

    public function deleteContentTypeNames(
        int $contentTypeId,
        int $status
    ): void {
        if ($this->startSaving()) {
            $this->gateway->replaceContentTypeTranslations($contentTypeId, $status, []);
        }
    }

    public function publishContentTypeNames(
        int $contentTypeId,
        int $fromStatus,
        int $toStatus
    ): void {
        if ($this->startSaving()) {
            $this->gateway->moveContentTypeTranslations($contentTypeId, $fromStatus, $toStatus);
        }
    }

    public function deleteNamesWithoutContentType(): void
    {
        if ($this->startSaving()) {
            $this->gateway->deleteTranslationsWithoutContentType();
        }
    }

    /**
     * Saves the translations of an object state or a group in extra languages; other languages are left out.
     *
     * @param int $ownerType Gateway::OBJECT_STATE or Gateway::OBJECT_STATE_GROUP
     * @param array<string, string> $names by language code
     * @param array<string, string> $descriptions by language code
     */
    public function saveObjectStateTranslations(
        int $ownerType,
        int $ownerId,
        array $names,
        array $descriptions
    ): void {
        if (!$this->startSaving()) {
            return;
        }

        $translations = [];
        $descriptions = $this->filter($descriptions);
        foreach ($this->filter($names) as $languageId => $name) {
            $translations[$languageId] = ['name' => $name, 'description' => $descriptions[$languageId] ?? ''];
        }
        $this->gateway->replaceObjectStateTranslations($ownerType, $ownerId, $translations);
    }

    public function deleteObjectStateTranslations(
        int $ownerType,
        int $ownerId
    ): void {
        if ($this->startSaving()) {
            $this->gateway->replaceObjectStateTranslations($ownerType, $ownerId, []);
        }
    }

    private function findId(string $languageCode): ?int
    {
        foreach ($this->loadLanguages() as $language) {
            if ($language['locale'] === $languageCode) {
                return $language['id'];
            }
        }

        return null;
    }

    /**
     * @return bool whether there is something to save here
     */
    private function startSaving(): bool
    {
        $this->guard->refuseSaving();

        return $this->guard->hasExtraLanguages();
    }

    /**
     * @param array<string, string|null> $texts by language code
     *
     * @return array<int, string> those in extra languages, by language id
     */
    private function filter(array $texts): array
    {
        $filtered = [];
        foreach ($this->loadLanguages() as $language) {
            if (isset($texts[$language['locale']])) {
                $filtered[$language['id']] = $texts[$language['locale']];
            }
        }

        return $filtered;
    }
}
