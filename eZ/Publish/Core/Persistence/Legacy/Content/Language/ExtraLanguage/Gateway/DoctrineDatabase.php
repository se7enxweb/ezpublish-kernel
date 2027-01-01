<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use eZ\Publish\SPI\Persistence\Content\Language;
use RuntimeException;

/**
 * @internal
 */
final class DoctrineDatabase extends Gateway
{
    /** Oracle allows 1000 values in a list */
    private const MAX_IDS = 900;

    private const SITE_DATA_TABLE = 'ezsite_data';

    /** Tags have the code of an extra language, and 0 as its id */
    private const TAG_TABLE = 'eztags_keyword';

    /**
     * @var \Doctrine\DBAL\Connection
     */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function loadLanguages(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'locale', 'name', 'disabled')
            ->from(self::LANGUAGE_TABLE)
            ->orderBy('id')
            ->execute()
            ->fetchAllAssociative();

        return array_values(array_map(
            static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'locale' => (string)$row['locale'],
                    'name' => (string)$row['name'],
                    'disabled' => (int)$row['disabled'],
                ];
            },
            $rows
        ));
    }

    public function loadContentTranslations(array $contentIds): array
    {
        // Databases that were upgraded over the years have tables with different collations. MySQL and MariaDB refuse to
        // compare their texts, unless the statement names a collation.
        $locale = $this->connection->getDatabasePlatform() instanceof MySqlPlatform
            ? 'CONVERT(l.locale USING utf8mb4) COLLATE utf8mb4_general_ci'
            : 'l.locale';

        return array_map(
            static function (array $row): array {
                return [
                    'contentobject_id' => (int)$row['contentobject_id'],
                    'version' => (int)$row['version'],
                    'language_id' => (int)$row['language_id'],
                    'is_edited' => (int)$row['is_edited'],
                    'locale' => (string)$row['locale'],
                    'name' => $row['name'] === null ? null : (string)$row['name'],
                ];
            },
            $this->load(
                self::CONTENT_TABLE,
                ['contentobject_id', 'version', 'language_id'],
                ['t.is_edited', 'n.name'],
                $contentIds,
                static function (QueryBuilder $query) use ($locale): void {
                    $query->leftJoin(
                        't',
                        'ezcontentobject_name',
                        'n',
                        'n.contentobject_id = t.contentobject_id AND n.content_version = t.version AND n.content_translation = ' . $locale
                    );
                }
            )
        );
    }

    public function loadContentTypeTranslations(array $contentTypeIds): array
    {
        return array_map(
            static function (array $row): array {
                return [
                    'contentclass_id' => (int)$row['contentclass_id'],
                    'contentclass_version' => (int)$row['contentclass_version'],
                    'language_id' => (int)$row['language_id'],
                    'locale' => (string)$row['locale'],
                    'name' => (string)$row['name'],
                ];
            },
            $this->load(
                self::CONTENT_TYPE_TABLE,
                ['contentclass_id', 'contentclass_version', 'language_id'],
                ['t.name'],
                $contentTypeIds
            )
        );
    }

    public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array {
        return array_map(
            static function (array $row): array {
                return [
                    'owner_id' => (int)$row['owner_id'],
                    'language_id' => (int)$row['language_id'],
                    'locale' => (string)$row['locale'],
                    'name' => (string)$row['name'],
                    'description' => (string)$row['description'],
                ];
            },
            $this->load(
                self::OBJECT_STATE_TABLE,
                ['owner_id', 'language_id'],
                ['t.name', 't.description'],
                $ownerIds,
                static function (QueryBuilder $query) use ($ownerType): void {
                    $query
                        ->andWhere('t.owner_type = :owner_type')
                        ->setParameter('owner_type', $ownerType, ParameterType::INTEGER);
                }
            )
        );
    }

    public function insertLanguage(Language $language): int
    {
        if ($this->getSiteData(ExtraLanguagesGuard::STATE_NAME) !== ExtraLanguagesGuard::STATE_ENABLED) {
            throw new RuntimeException(
                'More than 62 languages are not switched on completely yet. Please try again in a few minutes.'
            );
        }

        $lastId = $this->getSiteData(self::LAST_ID_NAME);
        $id = max(LanguageSet::FIRST_EXTRA_ID, max((int)$lastId, $this->getHighestId()) + 2);
        if (!LanguageSet::isExtraId($id)) {
            // The bit of a language, with the one for "always available"
            $id += 2;
        }

        try {
            // Only one of two that read the same last id can change it
            $isNoted = $lastId === null
                ? $this->connection->insert(self::SITE_DATA_TABLE, ['name' => self::LAST_ID_NAME, 'value' => (string)$id])
                : $this->connection->update(
                    self::SITE_DATA_TABLE,
                    ['value' => (string)$id],
                    ['name' => self::LAST_ID_NAME, 'value' => $lastId]
                );
            if ((int)$isNoted === 0) {
                throw $this->createConflict();
            }
            $this->connection->insert(
                self::LANGUAGE_TABLE,
                ['id' => $id] + $this->getLanguageColumns($language),
                ['id' => ParameterType::INTEGER, 'disabled' => ParameterType::INTEGER]
            );
        } catch (UniqueConstraintViolationException $e) {
            throw $this->createConflict($e);
        }

        return $id;
    }

    public function updateLanguage(Language $language): void
    {
        $this->connection->update(
            self::LANGUAGE_TABLE,
            $this->getLanguageColumns($language),
            ['id' => $language->id],
            ['disabled' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
        );
    }

    public function deleteLanguage(int $languageId): void
    {
        $this->connection->delete(self::LANGUAGE_TABLE, ['id' => $languageId], ['id' => ParameterType::INTEGER]);
    }

    public function isLanguageUsed(int $languageId): bool
    {
        foreach (array_diff(self::TABLES, [self::LANGUAGE_TABLE]) as $table) {
            $count = $this->connection->fetchOne(
                'SELECT COUNT(1) FROM ' . $table . ' WHERE language_id = ?',
                [$languageId],
                [ParameterType::INTEGER]
            );
            if ((int)$count > 0) {
                return true;
            }
        }
        if (!ExponentialDatabase::hasTables($this->connection, [self::TAG_TABLE])) {
            return false;
        }

        // The code is a value here: the two tables can have different collations
        $languageCode = $this->connection->fetchOne(
            'SELECT locale FROM ' . self::LANGUAGE_TABLE . ' WHERE id = ?',
            [$languageId],
            [ParameterType::INTEGER]
        );

        return $languageCode !== false && (int)$this->connection->fetchOne(
            'SELECT COUNT(1) FROM ' . self::TAG_TABLE . ' WHERE language_id = 0 AND locale = ?',
            [$languageCode]
        ) > 0;
    }

    public function replaceContentTranslations(
        int $contentId,
        int $versionNo,
        array $languages
    ): void {
        $this->replace(
            self::CONTENT_TABLE,
            ['contentobject_id' => $contentId, 'version' => $versionNo],
            array_map(static function (bool $isEdited): array {
                return ['is_edited' => (int)$isEdited];
            }, $languages)
        );
    }

    public function deleteContentTranslations(
        int $contentId,
        ?int $versionNo = null,
        ?int $languageId = null
    ): void {
        $key = ['contentobject_id' => $contentId]
            + ($versionNo === null ? [] : ['version' => $versionNo])
            + ($languageId === null ? [] : ['language_id' => $languageId]);
        $this->connection->delete(self::CONTENT_TABLE, $key, array_fill_keys(array_keys($key), ParameterType::INTEGER));
    }

    public function replaceContentTypeTranslations(
        int $contentTypeId,
        int $status,
        array $names
    ): void {
        $this->replace(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $status],
            array_map(static function (string $name): array {
                return ['name' => $name];
            }, $names)
        );
    }

    public function moveContentTypeTranslations(
        int $contentTypeId,
        int $fromStatus,
        int $toStatus
    ): void {
        $types = array_fill(0, 3, ParameterType::INTEGER);
        $this->connection->delete(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $toStatus],
            $types
        );
        $this->connection->update(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_version' => $toStatus],
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $fromStatus],
            $types
        );
    }

    public function deleteTranslationsWithoutContentType(): void
    {
        $this->connection->executeStatement(sprintf(
            'DELETE FROM %1$s WHERE NOT EXISTS (SELECT 1 FROM %2$s WHERE %2$s.id = %1$s.contentclass_id'
            . ' AND %2$s.version = %1$s.contentclass_version)',
            self::CONTENT_TYPE_TABLE,
            'ezcontentclass'
        ));
    }

    public function replaceObjectStateTranslations(
        int $ownerType,
        int $ownerId,
        array $translations
    ): void {
        $this->replace(self::OBJECT_STATE_TABLE, ['owner_type' => $ownerType, 'owner_id' => $ownerId], $translations);
    }

    /**
     * @param array<string, int> $key without the language
     * @param array<int, array<string, int|string>> $rows the other columns by language id
     */
    private function replace(
        string $table,
        array $key,
        array $rows
    ): void {
        $types = array_fill_keys(array_keys($key), ParameterType::INTEGER);
        $this->connection->delete($table, $key, $types);
        foreach ($rows as $languageId => $row) {
            $this->connection->insert(
                $table,
                $key + ['language_id' => $languageId] + $row,
                $types + ['language_id' => ParameterType::INTEGER]
            );
        }
    }

    /**
     * The highest id in use. A save at the moment its language is removed can leave rows behind, which must not turn up
     * in the next language.
     */
    private function getHighestId(): int
    {
        $highest = 0;
        foreach (self::TABLES as $table) {
            $column = $table === self::LANGUAGE_TABLE ? 'id' : 'language_id';
            $highest = max($highest, (int)$this->connection->fetchOne('SELECT MAX(' . $column . ') FROM ' . $table));
        }

        return $highest;
    }

    private function getSiteData(string $name): ?string
    {
        $value = $this->connection->fetchOne('SELECT value FROM ' . self::SITE_DATA_TABLE . ' WHERE name = ?', [$name]);

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * @return array{locale: string, name: string, disabled: int}
     */
    private function getLanguageColumns(Language $language): array
    {
        return [
            'locale' => $language->languageCode,
            'name' => $language->name,
            'disabled' => (int)!$language->isEnabled,
        ];
    }

    private function createConflict(?UniqueConstraintViolationException $previous = null): RuntimeException
    {
        return new RuntimeException('Another language was added at the same time. Please try again.', 0, $previous);
    }

    /**
     * Rows of a language that is not in the list of languages are left out.
     *
     * @param non-empty-list<string> $keyColumns the rows are sorted by them; the ids are those of the first one
     * @param list<string> $columns with the alias of their table
     * @param int[] $ids
     * @param (callable(QueryBuilder): void)|null $complete
     *
     * @return list<array<string, mixed>>
     */
    private function load(
        string $table,
        array $keyColumns,
        array $columns,
        array $ids,
        ?callable $complete = null
    ): array {
        // each id once and in order, so that the blocks together are sorted as well
        $ids = array_unique($ids);
        sort($ids);
        $keyColumns = array_map(static function (string $column): string {
            return 't.' . $column;
        }, $keyColumns);

        $rows = [];
        foreach (array_chunk($ids, self::MAX_IDS) as $block) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select('l.locale', ...$keyColumns, ...$columns)
                ->from($table, 't')
                ->innerJoin('t', self::LANGUAGE_TABLE, 'l', 'l.id = t.language_id')
                ->where($query->expr()->in($keyColumns[0], ':ids'))
                ->setParameter('ids', $block, Connection::PARAM_INT_ARRAY);
            if ($complete !== null) {
                $complete($query);
            }
            foreach ($keyColumns as $column) {
                $query->addOrderBy($column);
            }
            $rows[] = $query->execute()->fetchAllAssociative();
        }

        return array_merge([], ...$rows);
    }
}
