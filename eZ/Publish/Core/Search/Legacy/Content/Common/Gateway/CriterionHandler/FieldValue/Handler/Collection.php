<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler;

use eZ\Publish\Core\Persistence\Database\DatabaseHandler;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\Core\Persistence\TransformationProcessor;
use eZ\Publish\Core\Persistence\Database\SelectQuery;
use eZ\Publish\Core\Persistence\Doctrine\LikePattern;

/**
 * Content locator gateway implementation using the DoctrineDatabase.
 *
 * Collection value handler is used for creating a filter on a value that is in fact a collection of values,
 * separated by a character.
 * Eg. list of countries, list of Selection options, list of RelationList Content ids
 */
class Collection extends Handler
{
    /**
     * Character separating indexed values.
     *
     * @var string
     */
    protected $separator;

    /**
     * Creates a new criterion handler.
     *
     * @param \eZ\Publish\Core\Persistence\Database\DatabaseHandler $dbHandler
     * @param \eZ\Publish\Core\Persistence\TransformationProcessor $transformationProcessor
     * @param string $separator
     */
    public function __construct(DatabaseHandler $dbHandler, TransformationProcessor $transformationProcessor, $separator)
    {
        $this->dbHandler = $dbHandler;
        $this->transformationProcessor = $transformationProcessor;
        $this->separator = $separator;
    }

    /**
     * Generates query expression for operator and value of a Field Criterion.
     *
     * @param \eZ\Publish\Core\Persistence\Database\SelectQuery $query
     * @param \eZ\Publish\API\Repository\Values\Content\Query\Criterion $criterion
     * @param string $column
     *
     * @return \eZ\Publish\Core\Persistence\Database\Expression
     */
    public function handle(SelectQuery $query, Criterion $criterion, $column)
    {
        switch ($criterion->operator) {
            case Criterion\Operator::LIKE:
            case Criterion\Operator::CONTAINS:
                $value = $this->lowerCase($criterion->value);
                $quotedColumn = $this->dbHandler->quoteColumn($column);
                $separator = LikePattern::escape($this->separator);
                $escape = ' ESCAPE ' . LikePattern::ESCAPE;

                if ($criterion->operator === Criterion\Operator::CONTAINS) {
                    $pattern = LikePattern::escape($value);
                    // Compared with the value itself: "=" knows no escape character
                    $isSingleValue = $query->expr->eq(
                        $quotedColumn,
                        $query->bindValue($value, null, \PDO::PARAM_STR)
                    );
                } else {
                    if (strpos($value, '%') !== false) {
                        // @deprecated In 6.13.x/7.3.x and higher, to be removed in 8.0
                        @trigger_error(
                            "Usage of '%' in Operator::LIKE criteria with Legacy Search Engine was never intended, " .
                            "and is deprecated for removal in 8.0. Please use '*' like in FullText, works across engines",
                            E_USER_DEPRECATED
                        );
                        $pattern = $value;
                        $separator = $this->separator;
                        $escape = '';
                    } else {
                        // Allow usage of * as wildcards in ::LIKE
                        $pattern = LikePattern::fromWildcards($value);
                    }
                    $isSingleValue = $query->expr->like(
                        $quotedColumn,
                        $query->bindValue($pattern, null, \PDO::PARAM_STR) . $escape
                    );
                }

                $filter = $query->expr->lOr(
                    [
                        $isSingleValue,
                        $query->expr->like(
                            $quotedColumn,
                            $query->bindValue('%' . $separator . $pattern, null, \PDO::PARAM_STR) . $escape
                        ),
                        $query->expr->like(
                            $quotedColumn,
                            $query->bindValue($pattern . $separator . '%', null, \PDO::PARAM_STR) . $escape
                        ),
                        $query->expr->like(
                            $quotedColumn,
                            $query->bindValue(
                                '%' . $separator . $pattern . $separator . '%',
                                null,
                                \PDO::PARAM_STR
                            ) . $escape
                        ),
                    ]
                );
                break;

            default:
                $filter = parent::handle($query, $criterion, $column);
        }

        return $filter;
    }
}
