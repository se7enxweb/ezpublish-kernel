<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\Persistence\Legacy\Content\Language;

use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\NoFreePlaceException;
use eZ\Publish\SPI\Persistence\Content\Language;
use eZ\Publish\SPI\Persistence\Content\Language\Handler as BaseLanguageHandler;
use eZ\Publish\SPI\Persistence\Content\Language\CreateStruct;
use eZ\Publish\Core\Base\Exceptions\NotFoundException;
use LogicException;

/**
 * Language Handler.
 */
class Handler implements BaseLanguageHandler
{
    /**
     * Language Gateway.
     *
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway
     */
    protected $languageGateway;

    /**
     * Language Mapper.
     *
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\Mapper
     */
    protected $languageMapper;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages|null
     */
    private $extraLanguages;

    /**
     * Creates a new Language Handler.
     *
     * @param \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway $languageGateway
     * @param \eZ\Publish\Core\Persistence\Legacy\Content\Language\Mapper $languageMapper
     */
    public function __construct(
        Gateway $languageGateway,
        Mapper $languageMapper,
        ?ExtraLanguages $extraLanguages = null
    ) {
        $this->extraLanguages = $extraLanguages;
        $this->languageGateway = $languageGateway;
        $this->languageMapper = $languageMapper;
    }

    /**
     * Create a new language.
     *
     * @param \eZ\Publish\SPI\Persistence\Content\Language\CreateStruct $struct
     *
     * @return \eZ\Publish\SPI\Persistence\Content\Language
     */
    public function create(CreateStruct $struct)
    {
        $language = $this->languageMapper->createLanguageFromCreateStruct(
            $struct
        );
        try {
            $language->id = $this->languageGateway->insertLanguage($language);
        } catch (NoFreePlaceException $e) {
            if ($this->extraLanguages === null || $this->extraLanguages->isEnabled() !== true) {
                throw $e;
            }
            $language->id = $this->extraLanguages->createLanguage($language);
        }

        return $language;
    }

    /**
     * Update language.
     *
     * @param \eZ\Publish\SPI\Persistence\Content\Language $language
     */
    public function update(Language $language)
    {
        if ($this->extraLanguages !== null && LanguageSet::isExtraId((int)$language->id)) {
            $this->extraLanguages->updateLanguage($language);

            return;
        }

        $this->languageGateway->updateLanguage($language);
    }

    /**
     * Get language by id.
     *
     * @param mixed $id
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException If language could not be found by $id
     *
     * @return \eZ\Publish\SPI\Persistence\Content\Language
     */
    public function load($id)
    {
        $languages = $this->languageMapper->extractLanguagesFromRows($this->loadRowsByIds([$id]));

        if (count($languages) < 1) {
            throw new NotFoundException('Language', $id);
        }

        return reset($languages);
    }

    /**
     * {@inheritdoc}
     */
    public function loadList(array $ids): iterable
    {
        return $this->languageMapper->extractLanguagesFromRows(
            $this->loadRowsByIds($ids),
            'id'
        );
    }

    /**
     * Get language by Language Code (eg: eng-GB).
     *
     * @param string $languageCode
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException If language could not be found by $languageCode
     *
     * @return \eZ\Publish\SPI\Persistence\Content\Language
     */
    public function loadByLanguageCode($languageCode)
    {
        $languages = $this->languageMapper->extractLanguagesFromRows(
            $this->loadRowsByLanguageCodes([$languageCode])
        );

        if (count($languages) < 1) {
            throw new NotFoundException('Language', $languageCode);
        }

        return reset($languages);
    }

    /**
     * {@inheritdoc}
     */
    public function loadListByLanguageCodes(array $languageCodes): iterable
    {
        return $this->languageMapper->extractLanguagesFromRows(
            $this->loadRowsByLanguageCodes($languageCodes)
        );
    }

    /**
     * Get all languages.
     *
     * @return \eZ\Publish\SPI\Persistence\Content\Language[]
     */
    public function loadAll()
    {
        $rows = array_values($this->languageGateway->loadAllLanguagesData());
        $extraRows = $this->loadExtraRows();
        if ($extraRows !== []) {
            // Of two languages with one code, the one with a bit counts
            $codes = array_column($rows, 'locale');
            array_push($rows, ...array_filter($extraRows, static function (array $row) use ($codes): bool {
                return !in_array($row['locale'], $codes, true);
            }));
        }

        return $this->languageMapper->extractLanguagesFromRows($rows);
    }

    /**
     * @param int[] $ids
     *
     * @return array<array<string, mixed>>
     */
    private function loadRowsByIds(array $ids): array
    {
        $extraIds = array_filter($ids, static function ($id): bool {
            return LanguageSet::isExtraId((int)$id);
        });
        if ($extraIds === []) {
            return self::toList($this->languageGateway->loadLanguageListData($ids));
        }

        $rows = [];
        foreach ($this->loadExtraRows() as $row) {
            if (in_array($row['id'], array_map('intval', $extraIds), true)) {
                $rows[] = $row;
            }
        }
        $otherIds = array_values(array_diff($ids, $extraIds));

        return $otherIds === [] ? $rows : array_merge(self::toList($this->languageGateway->loadLanguageListData($otherIds)), $rows);
    }

    /**
     * @param string[] $languageCodes
     *
     * @return array<array<string, mixed>>
     */
    private function loadRowsByLanguageCodes(array $languageCodes): array
    {
        $rows = self::toList($this->languageGateway->loadLanguageListDataByLanguageCode($languageCodes));
        $missingCodes = array_diff($languageCodes, array_column($rows, 'locale'));
        foreach ($missingCodes === [] ? [] : $this->loadExtraRows() as $row) {
            if (in_array($row['locale'], $missingCodes, true)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadExtraRows(): array
    {
        return $this->extraLanguages === null ? [] : $this->extraLanguages->loadLanguages();
    }

    /**
     * Delete a language.
     *
     * @param mixed $id
     *
     * @throws LogicException If language could not be deleted
     */
    public function delete($id)
    {
        $extraLanguages = LanguageSet::isExtraId((int)$id) ? $this->extraLanguages : null;
        $canDelete = $extraLanguages !== null
            ? !$extraLanguages->isLanguageUsed((int)$id)
            : $this->languageGateway->canDeleteLanguage($id);
        if (!$canDelete) {
            throw new LogicException("Deleting language logic error, some content still references that language and therefore it can't be deleted");
        }
        if ($extraLanguages !== null) {
            $extraLanguages->deleteLanguage((int)$id);

            return;
        }

        $this->languageGateway->deleteLanguage($id);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private static function toList(iterable $rows): array
    {
        return is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
    }
}
