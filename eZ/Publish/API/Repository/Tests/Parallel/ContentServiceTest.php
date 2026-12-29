<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Parallel;

use Doctrine\DBAL\Connection;
use eZ\Publish\Core\Base\Exceptions\BadStateException;
use eZ\Publish\SPI\Persistence\Content\VersionInfo;

final class ContentServiceTest extends BaseParallelTestCase
{
    public function testPublishMultipleVersions(): void
    {
        $repository = $this->getRepository();

        $contentService = $repository->getContentService();
        $content = $this->createFolder(
            [
                'eng-US' => 'Content',
            ],
            $this->generateId('location', 2)
        );

        $version1 = $contentService->createContentDraft($content->contentInfo, $content->versionInfo);
        $version2 = $contentService->createContentDraft($content->contentInfo, $content->versionInfo);

        // Both processes start only after this one has locked the published version
        $gates = [$this->createGate(), $this->createGate()];

        $processList = new ParallelProcessList();
        foreach ([$version1, $version2] as $index => $version) {
            $gate = $gates[$index][1];
            $this->addParallelProcess($processList, static function () use ($version, $contentService, $gate): void {
                fread($gate, 1);
                try {
                    $contentService->publishVersion($version->versionInfo);
                } catch (BadStateException $e) {
                }
            });
        }

        $contentId = $content->id;
        $overlapped = false;
        $this->runParallelProcesses(
            $processList,
            function (Connection $connection) use ($contentId, $gates, &$overlapped): void {
                // To archive the published version is the first change of a publication. While its row is locked, both
                // processes have to stop there: each has seen the content as it was before the other one published.
                $connection->beginTransaction();
                try {
                    $connection->executeStatement(
                        'UPDATE ezcontentobject_version'
                        . ' SET status = status WHERE contentobject_id = :contentId AND version = 1',
                        ['contentId' => $contentId]
                    );
                } finally {
                    foreach ($gates as $gate) {
                        fwrite($gate[0], '1');
                    }
                }
                try {
                    $overlapped = $this->waitForBlockedUpdates($connection, 'ezcontentobject_version', 2);
                } finally {
                    $connection->rollBack();
                }
            }
        );
        self::assertTrue($overlapped, 'Both processes should publish at the same time');

        $version1 = $contentService->loadVersionInfo($version1->contentInfo, 2);
        $version2 = $contentService->loadVersionInfo($version2->contentInfo, 3);

        self::assertTrue(
            $version1->isPublished() && $version2->isDraft() || $version1->isDraft() && $version2->isPublished(),
            'One of the versions should be published and the other should be draft'
        );

        $connection = $this->getRawDatabaseConnection();
        $publishedVersions = $connection->fetchFirstColumn(
            'SELECT version FROM ezcontentobject_version'
            . ' WHERE contentobject_id = :contentId AND status = :status',
            ['contentId' => $contentId, 'status' => VersionInfo::STATUS_PUBLISHED]
        );
        self::assertCount(1, $publishedVersions, 'Exactly one version should be published');
        self::assertSame(
            (int)$publishedVersions[0],
            (int)$connection->fetchOne(
                'SELECT current_version FROM ezcontentobject WHERE id = :contentId',
                ['contentId' => $contentId]
            ),
            'The published version should be the current one'
        );
        foreach ([1, 2, 3] as $versionNo) {
            self::assertSame(
                'Content',
                (string)$contentService->loadContent($contentId, null, $versionNo)->getFieldValue('name'),
                "Version {$versionNo} should keep its content"
            );
        }
    }

    /**
     * @return array{resource, resource} what is written to the first one can be read from the second one
     */
    private function createGate(): array
    {
        $gate = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($gate);

        return [$gate[0], $gate[1]];
    }
}
