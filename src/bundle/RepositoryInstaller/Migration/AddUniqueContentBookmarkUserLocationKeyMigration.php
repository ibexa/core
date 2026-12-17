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
 * Makes the (user, Location) index of "ibexa_content_bookmark" unique on databases that got the 5.0
 * schema without the unique key, as {@see AddUniqueBookmarkUserLocationKeyMigration} only handles the
 * 4.6 one: those already on 5.0, and SQLite ones, where {@see RenameSchemaTo5_0Migration} recreates the
 * index as a regular one. Duplicates are removed the same way. A no-op once the index is unique.
 */
final class AddUniqueContentBookmarkUserLocationKeyMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    private const TABLE_NAME = 'ibexa_content_bookmark';
    private const INDEX_NAME = 'ibexa_content_bookmark_user_location';

    public function getDescription(): string
    {
        return 'Removes duplicated bookmarks and adds a unique key on user and Location to "ibexa_content_bookmark"';
    }

    public static function getTargetVersion(): string
    {
        return '5.0.12';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-17 00:00:01');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(SqlPlatform::MYSQL, SqlPlatform::MARIADB, SqlPlatform::POSTGRESQL, SqlPlatform::SQLITE);

        if (!$schema->hasTable(self::TABLE_NAME) || $this->isIndexUnique($schema)) {
            return;
        }

        if ($this->isMySQL() || $this->isMariaDB()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-content-bookmark-user-location-key-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-content-bookmark-user-location-key-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/add-unique-content-bookmark-user-location-key-sqlite.sql');
        }
    }

    private function isIndexUnique(Schema $schema): bool
    {
        $table = $schema->getTable(self::TABLE_NAME);

        return $table->hasIndex(self::INDEX_NAME) && $table->getIndex(self::INDEX_NAME)->isUnique();
    }
}
