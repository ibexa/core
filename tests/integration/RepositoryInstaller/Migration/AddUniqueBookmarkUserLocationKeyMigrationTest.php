<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUniqueBookmarkUserLocationKeyMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Tests\Integration\Core\Repository\BaseTest;
use Psr\Log\NullLogger;

/**
 * Runs the migration's SQL on the database the suite uses (DATABASE_URL), so every platform's script is
 * tested on duplicates.
 *
 * MySQL commits each DDL statement on its own, so the table is put back in its pre-migration state in
 * setUp() and restored in tearDown(), instead of relying on a transaction.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\AddUniqueBookmarkUserLocationKeyMigration
 */
final class AddUniqueBookmarkUserLocationKeyMigrationTest extends BaseTest
{
    private const TABLE_NAME = 'ezcontentbrowsebookmark';
    private const INDEX_NAME = 'ezcontentbrowsebookmark_user_location';
    private const UNIQUE_INDEX_NAME = 'ezcontentbrowsebookmark_user_location_uidx';
    private const ADMINISTRATOR_ID = 14;
    private const ANONYMOUS_ID = 10;
    private const MEDIA_LOCATION_ID = 43;
    private const ROOT_LOCATION_ID = 2;
    /** Above the fixture's bookmark IDs, so the test sees only its own rows. */
    private const FIRST_BOOKMARK_ID = 1000;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getRepository();
        $this->connection = $this->getRawDatabaseConnection();

        $schemaManager = $this->connection->getSchemaManager();
        if ($this->hasIndex(self::UNIQUE_INDEX_NAME)) {
            $schemaManager->dropIndex(self::UNIQUE_INDEX_NAME, self::TABLE_NAME);
        }
        if (!$this->hasIndex(self::INDEX_NAME)) {
            $schemaManager->createIndex(new Index(self::INDEX_NAME, ['user_id', 'node_id']), self::TABLE_NAME);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . self::TABLE_NAME . ' WHERE id > ?',
            [self::FIRST_BOOKMARK_ID]
        );

        $schemaManager = $this->connection->getSchemaManager();
        if (!$this->hasIndex(self::UNIQUE_INDEX_NAME)) {
            $schemaManager->createIndex(
                new Index(self::UNIQUE_INDEX_NAME, ['user_id', 'node_id'], true),
                self::TABLE_NAME
            );
        }
        if ($this->hasIndex(self::INDEX_NAME)) {
            $schemaManager->dropIndex(self::INDEX_NAME, self::TABLE_NAME);
        }

        parent::tearDown();
    }

    public function testRemovesDuplicatesAndReplacesTheIndexWithAUniqueOne(): void
    {
        $this->insertBookmark(5, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(1, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(4, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(2, self::ADMINISTRATOR_ID, self::ROOT_LOCATION_ID);
        $this->insertBookmark(3, self::ANONYMOUS_ID, self::MEDIA_LOCATION_ID);

        foreach ($this->getQueuedSql($this->introspectSchema()) as $statement) {
            $this->connection->executeStatement($statement);
        }

        self::assertSame([2, 3, 5], $this->loadBookmarkIds());
        self::assertFalse($this->hasIndex(self::INDEX_NAME));
        self::assertTrue($this->introspectSchema()->getTable(self::TABLE_NAME)->getIndex(self::UNIQUE_INDEX_NAME)->isUnique());
        self::assertSame(
            [],
            $this->getQueuedSql($this->introspectSchema()),
            'Nothing should be left to do once the unique index exists'
        );
    }

    public function testSkipsWithoutBookmarkTable(): void
    {
        self::assertSame([], $this->getQueuedSql(new Schema()));
    }

    private function insertBookmark(
        int $id,
        int $userId,
        int $locationId
    ): void {
        $this->connection->insert(self::TABLE_NAME, [
            'id' => self::FIRST_BOOKMARK_ID + $id,
            'name' => '',
            'node_id' => $locationId,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return list<int>
     */
    private function loadBookmarkIds(): array
    {
        return array_values(array_map(
            static fn ($id): int => (int)$id - self::FIRST_BOOKMARK_ID,
            $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . self::TABLE_NAME . ' WHERE id > ? ORDER BY id',
                [self::FIRST_BOOKMARK_ID]
            )
        ));
    }

    private function hasIndex(string $indexName): bool
    {
        return $this->introspectSchema()->getTable(self::TABLE_NAME)->hasIndex($indexName);
    }

    private function introspectSchema(): Schema
    {
        return $this->connection->getSchemaManager()->createSchema();
    }

    /**
     * @return list<string>
     */
    private function getQueuedSql(Schema $schema): array
    {
        $migration = new AddUniqueBookmarkUserLocationKeyMigration(
            $this->connection,
            new NullLogger(),
            new MigrationRunContext()
        );
        $migration->up($schema);

        return array_values(array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql()
        ));
    }
}
