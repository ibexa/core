<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentAlwaysAvailableColumnsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentFieldLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentInitialLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentNameLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentTypeFieldDefinitionLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentTypeInitialLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentTypeNameLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentVersionInitialLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddContentVersionUniqueIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddLanguageTranslationTablesMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateDefaultLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateGroupDefaultLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateGroupForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateGroupLanguageGroupForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateGroupLanguageLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateGroupLanguageRealLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateLanguageLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateLanguageStateForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateLinkContentForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddObjectStateLinkStateForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddSearchObjectWordLinkLanguageForeignKeyMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddSearchObjectWordLinkLanguageIdColumnsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUrlAliasAlwaysAvailableColumnMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\AddUrlAliasMlLinkIndexMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\BackfillLanguageTranslationsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ConvertMariaDbJsonColumnsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ConvertMariaDbJsonColumnsTo6_0Migration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ConvertPostgreSqlSerialColumnsToIdentityMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\DropLanguageBitmaskColumnsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\FixLegacyIdentifiersMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\ImportDataMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\InstallSchemaMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RecreateMariaDbBookmarkForeignKeysMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenamePostgreSqlPrimaryKeysMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenameSchemaTo5_0Migration;
use Ibexa\Bundle\RepositoryInstaller\Migration\RenumberLanguageIdsMigration;
use Ibexa\Bundle\RepositoryInstaller\Migration\StripAlwaysAvailableBitFromLanguageIdsMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services
        ->defaults()
        ->autowire()
        ->autoconfigure(false)
        ->private();

    $services->set(InstallSchemaMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddUrlAliasMlLinkIndexMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(RenameSchemaTo5_0Migration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(ConvertMariaDbJsonColumnsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(ImportDataMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(FixLegacyIdentifiersMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(RenamePostgreSqlPrimaryKeysMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(RecreateMariaDbBookmarkForeignKeysMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentVersionUniqueIndexMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(ConvertMariaDbJsonColumnsTo6_0Migration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(ConvertPostgreSqlSerialColumnsToIdentityMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(RemoveStateAssignLocationLimitationsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentAlwaysAvailableColumnsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddLanguageTranslationTablesMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddSearchObjectWordLinkLanguageIdColumnsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddUrlAliasAlwaysAvailableColumnMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(DropLanguageBitmaskColumnsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(BackfillLanguageTranslationsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(StripAlwaysAvailableBitFromLanguageIdsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentInitialLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentVersionInitialLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentTypeInitialLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentTypeNameLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentFieldLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentNameLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateDefaultLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateGroupDefaultLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateLanguageLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateGroupLanguageLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateGroupLanguageRealLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddContentTypeFieldDefinitionLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddSearchObjectWordLinkLanguageForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(RenumberLanguageIdsMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateGroupForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateGroupLanguageGroupForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateLanguageStateForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateLinkStateForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);

    $services->set(AddObjectStateLinkContentForeignKeyMigration::class)
        ->arg('$connection', service('ibexa.persistence.connection'))
        ->tag(IbexaMigrationTag::TAG);
};
