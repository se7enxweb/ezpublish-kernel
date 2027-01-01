<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;
use eZ\Publish\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;

/**
 * @internal
 */
final class DoctrineDatabase extends Gateway
{
    /** Oracle allows 1000 values in a list */
    private const MAX_VALUES = 900;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function find(
        string $table,
        array $filter
    ): array {
        $language = $table === self::TABLE ? 'language_id' : 'lang_mask';
        $rows = [];
        $parts = $this->split($filter);
        foreach ($parts as $part) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select($language, ...self::COLUMNS)
                ->from($table)
                ->orderBy('parent')
                ->addOrderBy('text_md5')
                ->addOrderBy($language);
            $this->addFilter($query, $part);
            foreach ($query->execute()->fetchAllAssociative() as $row) {
                $rows[] = $this->convert($row);
            }
        }
        if (count($parts) > 1) {
            usort($rows, static function (array $a, array $b) use ($language): int {
                return [$a['parent'], $a['text_md5'], $a[$language]]
                    <=> [$b['parent'], $b['text_md5'], $b[$language]];
            });
        }

        return $rows;
    }

    public function insert(array $row): void
    {
        $this->connection->insert(self::TABLE, $row, $this->getTypes($row));
    }

    public function update(
        int $parentId,
        string $textMD5,
        int $languageId,
        array $values
    ): void {
        $query = $this->connection->createQueryBuilder()->update(self::TABLE);
        foreach ($values as $column => $value) {
            $query->set($column, $query->createNamedParameter($value, $this->getType($column), ':new_' . $column));
        }
        $this->addFilter($query, ['parent' => $parentId, 'text_md5' => $textMD5, 'language_id' => $languageId]);
        $query->execute();
    }

    public function delete(array $filter): int
    {
        $count = 0;
        foreach ($this->split($filter) as $part) {
            $query = $this->connection->createQueryBuilder()->delete(self::TABLE);
            $this->addFilter($query, $part);
            /** @var int $rows */
            $rows = $query->execute();
            $count += $rows;
        }

        return $count;
    }

    public function deleteWithoutLocation(): int
    {
        $platform = $this->connection->getDatabasePlatform();

        return (int)$this->connection->executeStatement(
            sprintf(
                'DELETE FROM %1$s WHERE action_type = ? AND NOT EXISTS'
                . ' (SELECT 1 FROM %2$s t WHERE t.node_id = CAST(%3$s AS %4$s))',
                self::TABLE,
                'ezcontentobject_tree',
                $platform->getSubstringExpression(self::TABLE . '.action', 8),
                $platform instanceof MySqlPlatform ? 'SIGNED' : 'INTEGER'
            ),
            ['eznode']
        );
    }

    public function deleteWithoutParent(): int
    {
        $ids = $this->getColumnOfBothTables('id');

        return $this->deleteFromBothTables('parent <> 0 AND parent NOT IN (' . $ids . ')');
    }

    public function deleteWithBrokenLink(): int
    {
        $ids = $this->getColumnOfBothTables('id');

        return $this->deleteFromBothTables('id <> link AND link NOT IN (' . $ids . ')');
    }

    public function deletePlacesWithoutChildren(): int
    {
        return (int)$this->connection->executeStatement(
            sprintf(
                'DELETE FROM %s WHERE action_type = ? AND id NOT IN (%s)',
                self::MAIN_TABLE,
                $this->getColumnOfBothTables('parent')
            ),
            [UrlAliasGateway::NOP]
        );
    }

    private function deleteFromBothTables(string $condition): int
    {
        $count = 0;
        foreach ([self::MAIN_TABLE, self::TABLE] as $table) {
            $count += (int)$this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE %s', $table, $condition)
            );
        }

        return $count;
    }

    /**
     * Nested, because MySQL refuses to read the table of the statement otherwise.
     */
    private function getColumnOfBothTables(string $column): string
    {
        return sprintf(
            'SELECT tmp.%1$s FROM (SELECT %1$s FROM %2$s UNION SELECT %1$s FROM %3$s) tmp',
            $column,
            self::MAIN_TABLE,
            self::TABLE
        );
    }

    /**
     * Makes several filters of one with a long list.
     *
     * @param array<string, int|string|list<int>|list<string>> $filter
     *
     * @return list<array<string, int|string|list<int>|list<string>>>
     */
    private function split(array $filter): array
    {
        $parts = [$filter];
        foreach ($filter as $column => $value) {
            if (!is_array($value)) {
                continue;
            }
            $split = [];
            foreach ($parts as $part) {
                foreach (array_chunk(array_values(array_unique($value)), self::MAX_VALUES) as $chunk) {
                    $split[] = [$column => $chunk] + $part;
                }
            }
            $parts = $split;
        }

        return $parts;
    }

    /**
     * @param array<string, int|string|list<int>|list<string>> $filter
     */
    private function addFilter(
        QueryBuilder $query,
        array $filter
    ): void {
        foreach ($filter as $column => $value) {
            if (is_array($value)) {
                $query->andWhere($query->expr()->in($column, ':' . $column))->setParameter(
                    $column,
                    $value,
                    $this->getType($column) === ParameterType::INTEGER
                        ? Connection::PARAM_INT_ARRAY
                        : Connection::PARAM_STR_ARRAY
                );
            } else {
                $query
                    ->andWhere($query->expr()->eq($column, ':' . $column))
                    ->setParameter($column, $value, $this->getType($column));
            }
        }
    }

    /**
     * @param array<string, int|string> $row
     *
     * @return array<string, int>
     */
    private function getTypes(array $row): array
    {
        $types = [];
        foreach (array_keys($row) as $column) {
            $types[$column] = $this->getType($column);
        }

        return $types;
    }

    private function getType(string $column): int
    {
        return in_array($column, self::TEXT_COLUMNS, true) ? ParameterType::STRING : ParameterType::INTEGER;
    }
}
