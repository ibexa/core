<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Bookmark\Gateway;

use Doctrine\DBAL\DBALException;
use Ibexa\Contracts\Core\Persistence\Bookmark\Bookmark;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PDO;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase::insertBookmark
 */
class DoctrineDatabaseTest extends TestCase
{
    public const EXISTING_BOOKMARK_ID = 1;
    public const EXISTING_BOOKMARK_DATA = [
        'id' => 1,
        'name' => 'Lorem ipsum dolor',
        'node_id' => 5,
        'user_id' => 14,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertDatabaseFixture(__DIR__ . '/../_fixtures/bookmarks.php');
    }

    public function testInsertBookmark()
    {
        $id = $this->getGateway()->insertBookmark(new Bookmark([
            'userId' => 14,
            'locationId' => 54,
            'name' => 'Lorem ipsum dolor...',
        ]));

        $data = $this->loadBookmark($id);

        $this->assertEquals([
            'id' => $id,
            'name' => 'Lorem ipsum dolor...',
            'node_id' => '54',
            'user_id' => '14',
        ], $data);
    }

    public function testDeleteBookmark()
    {
        $this->getGateway()->deleteBookmark(self::EXISTING_BOOKMARK_ID);

        $this->assertEmpty($this->loadBookmark(self::EXISTING_BOOKMARK_ID));
    }

    public function testLoadBookmarkDataById()
    {
        $this->assertEquals(
            [self::EXISTING_BOOKMARK_DATA],
            $this->getGateway()->loadBookmarkDataById(self::EXISTING_BOOKMARK_ID)
        );
    }

    public function testLoadBookmarkDataByUserIdAndLocationId()
    {
        $data = $this->getGateway()->loadBookmarkDataByUserIdAndLocationId(
            (int) self::EXISTING_BOOKMARK_DATA['user_id'],
            [(int) self::EXISTING_BOOKMARK_DATA['node_id']]
        );

        $this->assertEquals([self::EXISTING_BOOKMARK_DATA], $data);
    }

    /**
     * @dataProvider dataProviderForLoadUserBookmarks
     */
    public function testLoadUserBookmarks(
        int $userId,
        int $offset,
        int $limit,
        array $expected
    ) {
        $this->assertEquals($expected, $this->getGateway()->loadUserBookmarks($userId, $offset, $limit));
    }

    /**
     * @dataProvider dataProviderForLoadUserBookmarks
     */
    public function testCountUserBookmarks(
        int $userId,
        int $offset,
        int $limit,
        array $expected
    ) {
        $this->assertEquals(count($expected), $this->getGateway()->countUserBookmarks($userId));
    }

    public function dataProviderForLoadUserBookmarks(): array
    {
        $fixtures = (require __DIR__ . '/../_fixtures/bookmarks.php')[DoctrineDatabase::TABLE_BOOKMARKS];

        $expectedRows = static function ($userId) use ($fixtures) {
            $rows = array_filter($fixtures, static function (array $row) use ($userId) {
                return $row['user_id'] == $userId;
            });

            usort($rows, static function (
                $a,
                $b
            ) {
                return $b['id'] <=> $a['id'];
            });

            return $rows;
        };

        $userId = self::EXISTING_BOOKMARK_DATA['user_id'];

        return [
            [
                $userId, 0, 10, $expectedRows($userId),
            ],
        ];
    }

    public function testLocationSwapped(): void
    {
        $gateway = $this->getGateway();
        // User 14 bookmarked both Locations in the fixture
        $onlySecondLocationId = $gateway->insertBookmark(new Bookmark(['userId' => 21, 'locationId' => 13, 'name' => '']));
        $onlyFirstLocationId = $gateway->insertBookmark(new Bookmark(['userId' => 20, 'locationId' => 12, 'name' => '']));

        $gateway->locationSwapped(12, 13);

        self::assertSame(12, $this->loadBookmarkedLocationId(3));
        self::assertSame(13, $this->loadBookmarkedLocationId(4));
        self::assertSame(13, $this->loadBookmarkedLocationId($onlyFirstLocationId));
        self::assertSame(12, $this->loadBookmarkedLocationId($onlySecondLocationId));
        self::assertSame(5, $this->loadBookmarkedLocationId(self::EXISTING_BOOKMARK_ID));
    }

    /**
     * Return a ready to test DoctrineStorage gateway.
     *
     * @throws DBALException
     */
    protected function getGateway(): Gateway
    {
        return new DoctrineDatabase($this->getDatabaseConnection());
    }

    private function loadBookmarkedLocationId(int $bookmarkId): int
    {
        return (int)$this->loadBookmark($bookmarkId)['node_id'];
    }

    private function loadBookmark(int $id): array
    {
        $data = $this->connection
            ->executeQuery('SELECT * FROM ezcontentbrowsebookmark WHERE id = :id', ['id' => $id])
            ->fetch(PDO::FETCH_ASSOC);

        return is_array($data) ? $data : [];
    }
}

class_alias(DoctrineDatabaseTest::class, 'eZ\Publish\Core\Persistence\Legacy\Tests\Bookmark\Gateway\DoctrineDatabaseTest');
