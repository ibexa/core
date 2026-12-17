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
 * Replaces the (user, Location) index of "ezcontentbrowsebookmark" with a unique one, so concurrent
 * requests can't bookmark one Location for one user more than once (IBX-12863). Duplicates saved before
 * are removed first: the newest bookmark stays, as it's the one that sets the position on the bookmark
 * list.
 *
 * If a duplicate is added between the two steps, the migration fails and can be run again. A no-op once
 * the unique index exists.
 */
final class AddUniqueBookmarkUserLocationKeyMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    private const string TABLE_NAME = 'ezcontentbrowsebookmark';
    private const string UNIQUE_INDEX_NAME = 'ezcontentbrowsebookmark_user_location_uidx';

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

        if (
            !$schema->hasTable(self::TABLE_NAME)
            || $schema->getTable(self::TABLE_NAME)->hasIndex(self::UNIQUE_INDEX_NAME)
        ) {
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
}
