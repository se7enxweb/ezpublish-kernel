<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;

/**
 * @internal
 */
final class ExponentialDatabase
{
    /**
     * Without the filter of the project ("schema_filter"), which may hide tables from Doctrine.
     *
     * @param string[] $tables
     */
    public static function hasTables(Connection $connection, array $tables): bool
    {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static function (): bool {
            return true;
        });
        try {
            return $connection->getSchemaManager()->tablesExist($tables);
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
