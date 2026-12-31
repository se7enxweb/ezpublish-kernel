<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests;

use eZ\Publish\API\Repository\Values\Bookmark\BookmarkList;

/**
 * Test case for the BookmarkService.
 *
 * @see \eZ\Publish\API\Repository\BookmarkService
 */
class BookmarkServiceTest extends BaseTest
{
    const LOCATION_ID_BOOKMARKED = 5;
    const LOCATION_ID_NOT_BOOKMARKED = 44;

    /**
     * @covers \eZ\Publish\API\Repository\BookmarkService::isBookmarked
     */
    public function testIsBookmarked()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $location = $repository->getLocationService()->loadLocation($this->generateId('location', self::LOCATION_ID_BOOKMARKED));
        $isBookmarked = $repository->getBookmarkService()->isBookmarked($location);
        /* END: Use Case */

        $this->assertTrue($isBookmarked);
    }

    /**
     * @covers \eZ\Publish\API\Repository\BookmarkService::isBookmarked
     */
    public function testIsNotBookmarked()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $location = $repository->getLocationService()->loadLocation($this->generateId('location', self::LOCATION_ID_NOT_BOOKMARKED));
        $isBookmarked = $repository->getBookmarkService()->isBookmarked($location);
        /* END: Use Case */

        $this->assertFalse($isBookmarked);
    }

    /**
     * @covers \eZ\Publish\Core\Repository\BookmarkService::createBookmark
     */
    public function testCreateBookmark()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $bookmarkService = $repository->getBookmarkService();
        $locationService = $repository->getLocationService();

        $location = $locationService->loadLocation($this->generateId('location', self::LOCATION_ID_NOT_BOOKMARKED));
        $beforeCreateBookmark = $bookmarkService->isBookmarked($location);
        $bookmarkService->createBookmark($location);
        $afterCreateBookmark = $bookmarkService->isBookmarked($location);
        /* END: Use Case */

        $this->assertFalse($beforeCreateBookmark);
        $this->assertTrue($afterCreateBookmark);
    }

    /**
     * @covers \eZ\Publish\Core\Repository\BookmarkService::createBookmark
     * @depends testCreateBookmark
     * @expectedException \eZ\Publish\API\Repository\Exceptions\InvalidArgumentException
     */
    public function testCreateBookmarkThrowsInvalidArgumentException()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $bookmarkService = $repository->getBookmarkService();
        $locationService = $repository->getLocationService();

        $location = $locationService->loadLocation($this->generateId('location', self::LOCATION_ID_BOOKMARKED));
        $bookmarkService->createBookmark($location);
        /* END: Use Case */
    }

    /**
     * @covers \eZ\Publish\Core\Repository\BookmarkService::deleteBookmark
     */
    public function testDeleteBookmark()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $bookmarkService = $repository->getBookmarkService();
        $locationService = $repository->getLocationService();

        $location = $locationService->loadLocation($this->generateId('location', self::LOCATION_ID_BOOKMARKED));

        $beforeDeleteBookmark = $bookmarkService->isBookmarked($location);
        $bookmarkService->deleteBookmark($location);
        $afterDeleteBookmark = $bookmarkService->isBookmarked($location);
        /* END: Use Case */

        $this->assertTrue($beforeDeleteBookmark);
        $this->assertFalse($afterDeleteBookmark);
    }

    /**
     * @covers \eZ\Publish\Core\Repository\BookmarkService::deleteBookmark
     * @depends testDeleteBookmark
     * @expectedException \eZ\Publish\API\Repository\Exceptions\InvalidArgumentException
     */
    public function testDeleteBookmarkThrowsInvalidArgumentException()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $bookmarkService = $repository->getBookmarkService();
        $locationService = $repository->getLocationService();

        $location = $locationService->loadLocation($this->generateId('location', self::LOCATION_ID_NOT_BOOKMARKED));
        $bookmarkService->deleteBookmark($location);
        /* END: Use Case */
    }

    /**
     * @covers \eZ\Publish\Core\Repository\BookmarkService::loadBookmarks
     */
    public function testLoadBookmarks()
    {
        $repository = $this->getRepository();

        /* BEGIN: Use Case */
        $bookmarks = $repository->getBookmarkService()->loadBookmarks(1, 3);
        /* END: Use Case */

        $this->assertInstanceOf(BookmarkList::class, $bookmarks);
        $this->assertEquals($bookmarks->totalCount, 5);
        // Assert bookmarks order: recently added should be first
        $this->assertEquals([15, 13, 12], array_map(function ($location) {
            return $location->id;
        }, $bookmarks->items));
    }

    /**
     * Exponential bookmarks the pages of its administration with the location 0.
     *
     * @covers \eZ\Publish\Core\Repository\BookmarkService::loadBookmarks
     */
    public function testLoadBookmarksLeavesOutSystemPagesOfExponential()
    {
        $repository = $this->getRepository();
        $bookmarkService = $repository->getBookmarkService();
        $expected = $bookmarkService->loadBookmarks();

        // The database may have a foreign key that a database made by Exponential does not have
        $connection = $this->getRawDatabaseConnection();
        $platform = $connection->getDatabasePlatform()->getName();
        $switch = [
            'sqlite' => ['PRAGMA foreign_keys', 'PRAGMA foreign_keys = %d'],
            'mysql' => ['SELECT @@foreign_key_checks', 'SET foreign_key_checks = %d'],
        ];
        if (!isset($switch[$platform])) {
            $this->markTestSkipped('Needs a database that can store a bookmark of the location 0');
        }
        [$read, $write] = $switch[$platform];
        $before = $connection->fetchColumn($read);
        $connection->exec(sprintf($write, 0));
        try {
            $connection->insert('ezcontentbrowsebookmark', [
                'name' => 'System page',
                'node_id' => 0,
                'user_id' => $repository->getPermissionResolver()->getCurrentUserReference()->getUserId(),
            ]);
        } finally {
            $connection->exec(sprintf($write, $before));
        }

        $this->assertEquals($expected, $bookmarkService->loadBookmarks());
    }
}
