<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs the kernel of Exponential on the database of the test, see _fixtures/ExponentialSteps.php.
 */
final class ExponentialProcess
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    private $connection;

    /**
     * @var string
     */
    private $directory;

    public function __construct(
        Connection $connection,
        string $directory
    ) {
        $this->connection = $connection;
        $this->directory = $directory;
    }

    /**
     * @param array{0: string, ...} ...$steps the name of a step and its arguments
     *
     * @return list<mixed> the answer of each step
     */
    public function run(array ...$steps): array
    {
        $parameters = $this->connection->getParams();
        $engine = $this->connection->getDatabasePlatform()->getName();
        if ($engine === 'postgresql') {
            // Every installation of Exponential has it: its driver needs digest()
            $this->connection->executeStatement('CREATE EXTENSION IF NOT EXISTS pgcrypto');
        }
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/_fixtures/ExponentialSteps.php', $this->directory]);
        $process->setInput(json_encode([
            'engine' => $engine,
            'connection' => [
                'server' => $parameters['host'] ?? '',
                'port' => (string)($parameters['port'] ?? ''),
                'user' => $parameters['user'] ?? '',
                'password' => $parameters['password'] ?? '',
                'database' => $engine === 'sqlite' ? realpath($parameters['path'] ?? '') : $parameters['dbname'] ?? '',
            ],
            'steps' => $steps,
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(300);
        $process->run();
        $parts = explode("\n=====\n", $process->getOutput());
        if (!$process->isSuccessful() || count($parts) !== 2 || trim($parts[0]) !== '') {
            throw new RuntimeException('Exponential: ' . $process->getOutput() . $process->getErrorOutput());
        }

        return json_decode($parts[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
