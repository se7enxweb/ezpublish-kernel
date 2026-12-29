<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Parallel;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Tests\BaseTest;
use Jenner\SimpleFork\Process;

abstract class BaseParallelTestCase extends BaseTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getRawDatabaseConnection();
        $dbms = $connection->getDatabasePlatform()->getName();

        if ($dbms == 'sqlite') {
            $this->markTestSkipped('Can not run parallel test on sqlite');
        }
    }

    protected function addParallelProcess(ParallelProcessList $list, callable $callback): void
    {
        $connection = $this->getRawDatabaseConnection();

        $process = new Process(function () use ($callback, $connection) {
            $connection->connect();
            $callback();
            $connection->close();
        });

        $list->addProcess($process);
    }

    /**
     * @param (callable(Connection): void)|null $whileRunning called in this process while the others run
     */
    protected function runParallelProcesses(
        ParallelProcessList $list,
        ?callable $whileRunning = null
    ): void {
        $connection = $this->getRawDatabaseConnection();
        // @see https://www.php.net/manual/en/function.pcntl-fork.php#70721
        $connection->close();

        foreach ($list as $process) {
            $process->start();
        }

        try {
            if ($whileRunning !== null) {
                $whileRunning($connection);
            }
        } finally {
            foreach ($list as $process) {
                $process->wait();
            }
        }

        $connection->executeQuery('SELECT 1');
    }

    /**
     * Waits until the given number of other connections is held up in an UPDATE of the given table.
     *
     * The caller holds a lock on the row they want to change, so none of them can get past that statement.
     */
    protected function waitForBlockedUpdates(
        Connection $connection,
        string $table,
        int $count
    ): bool {
        $platform = $connection->getDatabasePlatform()->getName();
        if ($platform === 'mysql') {
            // Lists the connections of the own user, needs no further privilege
            $sql = 'SELECT COUNT(*) FROM information_schema.processlist'
                . " WHERE db = DATABASE() AND command <> 'Sleep' AND info LIKE :statement";
        } elseif ($platform === 'postgresql') {
            // PostgreSQL 9.5 has another column for it
            $waiting = (int)$connection->fetchOne('SHOW server_version_num') < 90600
                ? 'waiting'
                : "wait_event_type = 'Lock'";
            $sql = 'SELECT COUNT(*) FROM pg_stat_activity'
                . " WHERE datname = current_database() AND $waiting AND query LIKE :statement";
        } else {
            // The list of connections needs special privileges on other databases
            sleep(5);

            return true;
        }

        $deadline = microtime(true) + 30;
        do {
            // PostgreSQL keeps one picture of the activity per transaction otherwise
            if ($platform === 'postgresql') {
                $connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            }
            $blocked = (int)$connection->fetchOne($sql, ['statement' => 'UPDATE%' . $table . '%']);
            if ($blocked >= $count) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
