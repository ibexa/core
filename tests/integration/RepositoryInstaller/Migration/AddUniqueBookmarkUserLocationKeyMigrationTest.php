<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Query\Query;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUniqueBookmarkUserLocationKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUniqueContentBookmarkUserLocationKeyMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

/**
 * Runs the migrations' SQL on the database the suite uses (DATABASE_URL), so every platform's script is
 * tested on duplicates.
 *
 * MySQL commits each DDL statement on its own, so the table is put back in its pre-migration state by the
 * test and restored in tearDown(), instead of relying on a transaction. The 4.6 table doesn't exist on 5.0,
 * so a minimal one is created for it and dropped afterwards.
 */
#[CoversClass(AddUniqueBookmarkUserLocationKeyMigration::class)]
#[CoversClass(AddUniqueContentBookmarkUserLocationKeyMigration::class)]
final class AddUniqueBookmarkUserLocationKeyMigrationTest extends BaseTestCase
{
    private const int ADMINISTRATOR_ID = 14;
    private const int ANONYMOUS_ID = 10;
    private const int MEDIA_LOCATION_ID = 43;
    private const int ROOT_LOCATION_ID = 2;
    /** Above the fixture's bookmark IDs, so the test sees only its own rows. */
    private const int FIRST_BOOKMARK_ID = 1000;

    private Connection $connection;

    /** @var non-empty-string|null */
    private ?string $tableName = null;

    /** @var non-empty-string */
    private string $indexName;

    /** @var non-empty-string */
    private string $uniqueIndexName;

    private bool $isTableCreatedByTest = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getRepository();
        $this->connection = $this->getRawDatabaseConnection();
    }

    protected function tearDown(): void
    {
        if ($this->tableName !== null) {
            $this->restoreTable();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{class-string<AbstractSqlMigration>, non-empty-string, non-empty-string, non-empty-string}>
     */
    public static function provideMigrations(): iterable
    {
        yield '4.6 table' => [
            AddUniqueBookmarkUserLocationKeyMigration::class,
            'ezcontentbrowsebookmark',
            'ezcontentbrowsebookmark_user_location',
            'ezcontentbrowsebookmark_user_location_uidx',
        ];

        yield '5.0 table' => [
            AddUniqueContentBookmarkUserLocationKeyMigration::class,
            'ibexa_content_bookmark',
            'ibexa_content_bookmark_user_location',
            'ibexa_content_bookmark_user_location_uidx',
        ];
    }

    /**
     * @param class-string<AbstractSqlMigration> $migrationClass
     * @param non-empty-string $tableName
     * @param non-empty-string $indexName
     * @param non-empty-string $uniqueIndexName
     */
    #[DataProvider('provideMigrations')]
    public function testRemovesDuplicatesAndReplacesTheIndexWithAUniqueOne(
        string $migrationClass,
        string $tableName,
        string $indexName,
        string $uniqueIndexName
    ): void {
        $this->prepareTable($tableName, $indexName, $uniqueIndexName);
        $this->insertBookmark(5, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(1, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(4, self::ADMINISTRATOR_ID, self::MEDIA_LOCATION_ID);
        $this->insertBookmark(2, self::ADMINISTRATOR_ID, self::ROOT_LOCATION_ID);
        $this->insertBookmark(3, self::ANONYMOUS_ID, self::MEDIA_LOCATION_ID);

        foreach ($this->getQueuedSql($migrationClass, $this->introspectSchema()) as $statement) {
            $this->connection->executeStatement($statement);
        }

        self::assertSame([2, 3, 5], $this->loadBookmarkIds());
        self::assertFalse($this->hasIndex($indexName));
        self::assertSame(IndexType::UNIQUE, $this->introspectTable()->getIndex($uniqueIndexName)->getType());
        self::assertSame(
            [],
            $this->getQueuedSql($migrationClass, $this->introspectSchema()),
            'Nothing should be left to do once the unique index exists'
        );
    }

    /**
     * @param class-string<AbstractSqlMigration> $migrationClass
     */
    #[DataProvider('provideMigrations')]
    public function testSkipsWithoutBookmarkTable(string $migrationClass): void
    {
        self::assertSame([], $this->getQueuedSql($migrationClass, Schema::editor()->create()));
    }

    /**
     * @param non-empty-string $tableName
     * @param non-empty-string $indexName
     * @param non-empty-string $uniqueIndexName
     */
    private function prepareTable(
        string $tableName,
        string $indexName,
        string $uniqueIndexName
    ): void {
        $this->tableName = $tableName;
        $this->indexName = $indexName;
        $this->uniqueIndexName = $uniqueIndexName;

        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist([$tableName])) {
            $schemaManager->createTable(
                Table::editor()
                    ->setUnquotedName($tableName)
                    ->setColumns(
                        Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->create(),
                        Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->setDefaultValue('')->create(),
                        Column::editor()->setUnquotedName('node_id')->setTypeName(Types::INTEGER)->create(),
                        Column::editor()->setUnquotedName('user_id')->setTypeName(Types::INTEGER)->create(),
                    )
                    ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
                    ->setIndexes($this->createUserLocationIndex($indexName, IndexType::REGULAR))
                    ->create()
            );
            $this->isTableCreatedByTest = true;

            return;
        }

        if ($this->hasIndex($uniqueIndexName)) {
            $schemaManager->dropIndex($uniqueIndexName, $tableName);
        }
        if (!$this->hasIndex($indexName)) {
            $schemaManager->createIndex($this->createUserLocationIndex($indexName, IndexType::REGULAR), $tableName);
        }
    }

    private function restoreTable(): void
    {
        $tableName = $this->tableName;
        assert($tableName !== null);

        $schemaManager = $this->connection->createSchemaManager();
        if ($this->isTableCreatedByTest) {
            $schemaManager->dropTable($tableName);

            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM ' . $tableName . ' WHERE id > ?',
            [self::FIRST_BOOKMARK_ID]
        );
        if (!$this->hasIndex($this->uniqueIndexName)) {
            $schemaManager->createIndex(
                $this->createUserLocationIndex($this->uniqueIndexName, IndexType::UNIQUE),
                $tableName
            );
        }
        if ($this->hasIndex($this->indexName)) {
            $schemaManager->dropIndex($this->indexName, $tableName);
        }
    }

    private function insertBookmark(
        int $id,
        int $userId,
        int $locationId
    ): void {
        $tableName = $this->tableName;
        assert($tableName !== null);

        $this->connection->insert($tableName, [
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
        $tableName = $this->tableName;
        assert($tableName !== null);

        return array_values(array_map(
            static fn (mixed $id): int => (int)$id - self::FIRST_BOOKMARK_ID,
            $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . $tableName . ' WHERE id > ? ORDER BY id',
                [self::FIRST_BOOKMARK_ID]
            )
        ));
    }

    /**
     * @param non-empty-string $indexName
     */
    private function createUserLocationIndex(
        string $indexName,
        IndexType $type
    ): Index {
        return Index::editor()
            ->setUnquotedName($indexName)
            ->setType($type)
            ->setUnquotedColumnNames('user_id', 'node_id')
            ->create();
    }

    private function hasIndex(string $indexName): bool
    {
        return $this->introspectTable()->hasIndex($indexName);
    }

    private function introspectTable(): Table
    {
        $tableName = $this->tableName;
        assert($tableName !== null);

        return $this->connection->createSchemaManager()->introspectTableByUnquotedName($tableName);
    }

    private function introspectSchema(): Schema
    {
        return $this->connection->createSchemaManager()->introspectSchema();
    }

    /**
     * @param class-string<AbstractSqlMigration> $migrationClass
     *
     * @return list<string>
     */
    private function getQueuedSql(
        string $migrationClass,
        Schema $schema
    ): array {
        $migration = new $migrationClass($this->connection, new NullLogger(), new MigrationRunContext());
        $migration->up($schema);

        return array_values(array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql()
        ));
    }
}
