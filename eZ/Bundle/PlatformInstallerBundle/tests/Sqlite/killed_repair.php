<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * Repairs the database given as the first argument and is killed when the last table has been rebuilt, before the commit.
 */

namespace EzSystems\PlatformInstallerBundleTests\Sqlite;

use EzSystems\PlatformInstallerBundle\Sqlite\KeyRepair;

[, $database, $autoload, $copy] = $_SERVER['argv'];
require $autoload;
require_once __DIR__ . '/TestDatabase.php';
require_once dirname(__DIR__, 2) . '/src/Sqlite/KeyRepair.php';

$connection = TestDatabase::connect($database);
// SQLite then writes changed pages to the database file before the commit, as it does in a big database
$connection->executeStatement('PRAGMA cache_size = 5');
(new KeyRepair($connection, TestDatabase::schemaBuilder()))->repair(
    $copy,
    static function (string $message): void {
        if (strpos($message, 'ezcontentobject_attribute') === 0) {
            posix_kill((int)getmypid(), 9);
        }
    }
);
