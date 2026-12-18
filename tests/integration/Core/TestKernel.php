<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use DAMA\DoctrineTestBundle\DAMADoctrineTestBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\Test\Core\IbexaTestCoreBundle;
use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\BookmarkService;
use Ibexa\Contracts\Core\Repository\TrashService;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\YamlFixture;
use Ibexa\Contracts\Test\Core\IbexaTestKernel as BaseIbexaTestKernel;
use Ibexa\Core\Helper\ContentPreviewHelper;
use Ibexa\Core\MVC\Symfony\SiteAccess\Router;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessService;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Loads the same fixture set {@see IbexaTestKernel} (the package-internal
 * kernel predating ibexa/test-core) already used, instead of the shared kernel's own generic default,
 * so tests already calibrated against it keep passing unchanged.
 *
 * Registers DAMADoctrineTestBundle so mutating tests can run without reimporting schema/fixtures
 * before each one: DAMA wraps each test in a transaction that's rolled back afterwards, layered on
 * top of the one-time schema/fixture import tests/integration/bootstrap.php already does.
 *
 * Registers the two Doctrine Migrations bundles for the Doctrine Migrations install path, which
 * tests/integration/bootstrap.php takes with IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=0.
 */
final class TestKernel extends BaseIbexaTestKernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('ibexa.kernel.root_dir', dirname(__DIR__, 3));
        });

        parent::registerContainerConfiguration($loader);
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new IbexaTestCoreBundle();
        yield new DoctrineMigrationsBundle();
        yield new IbexaDoctrineMigrationsBundle();
        yield new DAMADoctrineTestBundle();
    }

    protected static function getExposedServicesByClass(): iterable
    {
        yield from parent::getExposedServicesByClass();

        yield TrashService::class;
        yield BookmarkService::class;
        yield Handler::class;
        yield Router::class;
        yield SiteAccessService::class;
        yield ContentPreviewHelper::class;
    }

    protected static function getExposedServicesById(): iterable
    {
        yield from parent::getExposedServicesById();

        yield 'event_dispatcher' => EventDispatcherInterface::class;
        yield 'services_resetter' => ResetInterface::class;
    }

    public function getFixtures(): iterable
    {
        yield new YamlFixture(__DIR__ . '/Repository/_fixtures/Legacy/data/test_data.yaml');
    }
}
