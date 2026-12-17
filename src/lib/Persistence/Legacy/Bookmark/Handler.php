<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Bookmark;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ibexa\Contracts\Core\Persistence\Bookmark\Bookmark;
use Ibexa\Contracts\Core\Persistence\Bookmark\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Bookmark\Handler as HandlerInterface;
use Ibexa\Contracts\Core\Persistence\Content\Location;
use Ibexa\Core\Base\Exceptions\BadStateException;
use Ibexa\Core\Base\Exceptions\DatabaseException;

/**
 * Storage Engine handler for bookmarks.
 */
class Handler implements HandlerInterface
{
    /** @var Gateway */
    private $gateway;

    /** @var Mapper */
    private $mapper;

    /**
     * Handler constructor.
     *
     * @param Gateway $gateway
     * @param Mapper $mapper
     */
    public function __construct(
        Gateway $gateway,
        Mapper $mapper
    ) {
        $this->gateway = $gateway;
        $this->mapper = $mapper;
    }

    /**
     * {@inheritdoc}
     */
    public function create(CreateStruct $createStruct): Bookmark
    {
        $bookmark = $this->mapper->createBookmarkFromCreateStruct(
            $createStruct
        );

        try {
            $bookmark->id = $this->gateway->insertBookmark($bookmark);
        } catch (DatabaseException $e) {
            if ($e->getPrevious() instanceof UniqueConstraintViolationException) {
                // Concurrency: another request has bookmarked the same Location for the same user
                throw new BadStateException('$createStruct', 'The user has already bookmarked the Location.', $e);
            }

            throw $e;
        }

        return $bookmark;
    }

    /**
     * {@inheritdoc}
     */
    public function delete(int $bookmarkId): void
    {
        $this->gateway->deleteBookmark($bookmarkId);
    }

    /**
     * {@inheritdoc}
     */
    public function loadByUserIdAndLocationId(
        int $userId,
        array $locationIds
    ): array {
        $bookmarks = $this->mapper->extractBookmarksFromRows(
            $this->gateway->loadBookmarkDataByUserIdAndLocationId($userId, $locationIds)
        );

        $list = [];
        foreach ($bookmarks as $bookmark) {
            $list[$bookmark->locationId] = $bookmark;
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function loadUserBookmarks(
        int $userId,
        int $offset = 0,
        int $limit = -1
    ): array {
        return $this->mapper->extractBookmarksFromRows(
            $this->gateway->loadUserBookmarks($userId, $offset, $limit)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function countUserBookmarks(int $userId): int
    {
        return $this->gateway->countUserBookmarks($userId);
    }

    /**
     * {@inheritdoc}
     */
    public function locationSwapped(
        int $location1Id,
        int $location2Id
    ): void {
        $this->gateway->locationSwapped($location1Id, $location2Id);
    }

    public function loadUserIdsByLocation(Location $location): array
    {
        return array_map(
            static fn ($userId): int => (int)$userId,
            $this->gateway->loadUserIdsByLocation($location)
        );
    }
}

class_alias(Handler::class, 'eZ\Publish\Core\Persistence\Legacy\Bookmark\Handler');
