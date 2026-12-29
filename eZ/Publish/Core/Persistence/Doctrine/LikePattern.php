<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Doctrine;

/**
 * Makes a text safe for the pattern of a LIKE condition.
 *
 * Databases do not agree on how "%" and "_" are escaped: MySQL and PostgreSQL take a backslash unless told otherwise,
 * SQLite, Oracle and SQL Server know no escape character of their own. The condition therefore has to name it, always
 * pass {@see LikePattern::ESCAPE} together with a pattern of this class:
 *
 * ```
 * $expr->like('login', $query->createNamedParameter(LikePattern::escape($login) . '%'), LikePattern::ESCAPE)
 * ```
 *
 * The own "like" expression of the kernel has no third argument, there it follows the pattern:
 *
 * ```
 * $query->expr->like('login', $query->bindValue(LikePattern::escape($login) . '%') . ' ESCAPE ' . LikePattern::ESCAPE)
 * ```
 *
 * The character is not the backslash, as MySQL already reads that one as an escape inside a quoted text.
 */
final class LikePattern
{
    /**
     * The escape character as an SQL text, for the third argument of the "like" and "notLike" expressions.
     */
    public const ESCAPE = "'!'";

    /**
     * Returns the pattern that matches exactly the given text.
     */
    public static function escape(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /**
     * Returns the pattern for a text in which "*" stands for any characters, and everything else for itself.
     */
    public static function fromWildcards(string $text): string
    {
        return str_replace('*', '%', self::escape($text));
    }
}
