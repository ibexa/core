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
 * Replaces the (user, Location) index of "ibexa_content_bookmark" with a unique one on databases which
 * were already on 5.0, as {@see AddUniqueBookmarkUserLocationKeyMigration} handles only the 4.6 table.
 * A no-op once the unique index exists, so also on databases upgraded from 4.6: the index is unique
 * there before {@see RenameSchemaTo5_0Migration} renames it.
 */
final class AddUniqueContentBookmarkUserLocationKeyMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    private const string TABLE_NAME = 'ibexa_content_bookmark';
    private const string UNIQUE_INDEX_NAME = 'ibexa_content_bookmark_user_location_uidx';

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

        if (
            !$schema->hasTable(self::TABLE_NAME)
            || $schema->getTable(self::TABLE_NAME)->hasIndex(self::UNIQUE_INDEX_NAME)
        ) {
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
}
