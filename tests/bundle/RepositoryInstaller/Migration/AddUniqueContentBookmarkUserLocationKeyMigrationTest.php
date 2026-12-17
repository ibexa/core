<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUniqueContentBookmarkUserLocationKeyMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(AddUniqueContentBookmarkUserLocationKeyMigration::class)]
final class AddUniqueContentBookmarkUserLocationKeyMigrationTest extends TestCase
{
    private const string TABLE_NAME = 'ibexa_content_bookmark';
    private const string INDEX_NAME = 'ibexa_content_bookmark_user_location';
    private const string UNIQUE_INDEX_NAME = 'ibexa_content_bookmark_user_location_uidx';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    public function testRemovesDuplicatesAndReplacesTheIndexWithAUniqueOne(): void
    {
        $this->createBookmarkTable();
        $this->insertBookmark(5, 14, 43);
        $this->insertBookmark(1, 14, 43);
        $this->insertBookmark(4, 14, 43);
        $this->insertBookmark(2, 14, 51);
        $this->insertBookmark(3, 10, 43);

        foreach ($this->getQueuedSql($this->introspectSchema()) as $statement) {
            $this->connection->executeStatement($statement);
        }

        self::assertSame([2, 3, 5], $this->loadBookmarkIds());

        $schema = $this->introspectSchema();
        $table = $schema->getTable(self::TABLE_NAME);
        self::assertFalse($table->hasIndex(self::INDEX_NAME));
        self::assertTrue($table->getIndex(self::UNIQUE_INDEX_NAME)->isUnique());
        self::assertSame([], $this->getQueuedSql($schema), 'Nothing should be left to do once the unique index exists');
    }

    public function testSkipsWithoutBookmarkTable(): void
    {
        self::assertSame([], $this->getQueuedSql(new Schema()));
    }

    private function createBookmarkTable(): void
    {
        $schema = new Schema();
        $table = $schema->createTable(self::TABLE_NAME);
        $table->addColumn('id', 'integer');
        $table->addColumn('user_id', 'integer');
        $table->addColumn('node_id', 'integer');
        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id', 'node_id'], self::INDEX_NAME);

        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function insertBookmark(
        int $id,
        int $userId,
        int $locationId
    ): void {
        $this->connection->insert(self::TABLE_NAME, ['id' => $id, 'user_id' => $userId, 'node_id' => $locationId]);
    }

    /**
     * @return array<int>
     */
    private function loadBookmarkIds(): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn('SELECT id FROM ' . self::TABLE_NAME . ' ORDER BY id')
        );
    }

    private function introspectSchema(): Schema
    {
        return $this->connection->createSchemaManager()->introspectSchema();
    }

    /**
     * @return array<string>
     */
    private function getQueuedSql(Schema $schema): array
    {
        $migration = new AddUniqueContentBookmarkUserLocationKeyMigration(
            $this->connection,
            new NullLogger(),
            new MigrationRunContext()
        );
        $migration->up($schema);

        return array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql());
    }
}
