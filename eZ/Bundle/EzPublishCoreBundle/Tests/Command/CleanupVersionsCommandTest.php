<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Bundle\EzPublishCoreBundle\Tests\Command;

use Closure;
use eZ\Bundle\EzPublishCoreBundle\ApiLoader\RepositoryConfigurationProvider;
use eZ\Bundle\EzPublishCoreBundle\Command\CleanupVersionsCommand;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;

/**
 * @covers \eZ\Bundle\EzPublishCoreBundle\Command\CleanupVersionsCommand
 */
final class CleanupVersionsCommandTest extends TestCase
{
    public function testContentWithMoreVersionsThanKeptIsFound(): void
    {
        $connection = $this->getDatabaseConnection();
        $connection->insert('ezcontentclass', ['id' => 4, 'identifier' => 'user', 'remote_id' => 'user']);
        foreach ([11 => 2, 14 => 1] as $contentId => $versionCount) {
            $connection->insert('ezcontentobject', ['id' => $contentId, 'contentclass_id' => 4]);
            for ($versionNo = 1; $versionNo <= $versionCount; ++$versionNo) {
                $connection->insert('ezcontentobject_version', [
                    'contentobject_id' => $contentId,
                    'version' => $versionNo,
                    // archived
                    'status' => 3,
                ]);
            }
        }

        self::assertSame([11, 14], $this->findContent(0));
        self::assertSame([11], $this->findContent(1));
        self::assertSame([], $this->findContent(2));
    }

    /**
     * @return int[]
     */
    private function findContent(int $keep): array
    {
        $command = new CleanupVersionsCommand(
            $this->createMock(Repository::class),
            $this->createMock(RepositoryConfigurationProvider::class),
            $this->getDatabaseConnection()
        );
        $find = Closure::bind(
            function (int $keep): array {
                return $this->getObjectsIds($keep, CleanupVersionsCommand::VERSION_ARCHIVED);
            },
            $command,
            CleanupVersionsCommand::class
        );
        $ids = array_map('intval', $find($keep));
        sort($ids);

        return $ids;
    }
}
