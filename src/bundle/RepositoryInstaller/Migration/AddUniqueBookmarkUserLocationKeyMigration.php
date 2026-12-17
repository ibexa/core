<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use DateTimeImmutable;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationInterface;
use Ibexa\Contracts\DoctrineMigrations\Migrations\SqlPlatform;

/**
 * Makes the (user, Location) index of "ezcontentbrowsebookmark" unique, so concurrent requests can't
 * bookmark one Location for one user more than once (IBX-12863). Duplicates saved before are removed
 * first: the newest bookmark stays, as it's the one that sets the position on the bookmark list.
 *
 * The index keeps its name, as the 5.0 schema rename refers to it. If a duplicate is added between the
 * two statements, the migration fails and can be run again. A no-op once the index is unique.
 */
final class AddUniqueBookmarkUserLocationKeyMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    private const TABLE_NAME = 'ezcontentbrowsebookmark';
    private const INDEX_NAME = 'ezcontentbrowsebookmark_user_location';

    public function getDescription(): string
    {
        return 'Removes duplicated bookmarks and adds a unique key on user and Location to "ezcontentbrowsebookmark"';
    }

    public static function getTargetVersion(): string
    {
        return '4.6.34';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-17 00:00:00');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(SqlPlatform::MYSQL, SqlPlatform::MARIADB, SqlPlatform::POSTGRESQL, SqlPlatform::SQLITE);

        if (!$schema->hasTable(self::TABLE_NAME) || $this->isIndexUnique($schema)) {
            return;
        }

        if ($this->isMySQL() || $this->isMariaDB()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-bookmark-user-location-key-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-bookmark-user-location-key-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-bookmark-user-location-key-sqlite.sql');
        }
    }

    private function isIndexUnique(Schema $schema): bool
    {
        $table = $schema->getTable(self::TABLE_NAME);

        return $table->hasIndex(self::INDEX_NAME) && $table->getIndex(self::INDEX_NAME)->isUnique();
    }
}
