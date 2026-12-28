<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Image;

use Ibexa\Bundle\IO\IbexaIOBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\IO\IOBinarydataHandler\Flysystem;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Two SiteAccesses with a different `io.url_prefix` setting each and one with a custom `io.binarydata_handler`.
 */
final class ImageUriSiteAccessTestKernel extends IbexaTestKernel implements CompilerPassInterface
{
    public const HOST_PREFIX_SITE_ACCESS = 'host_prefix_site_access';
    public const PATH_PREFIX_SITE_ACCESS = 'path_prefix_site_access';
    public const CUSTOM_HANDLER_SITE_ACCESS = 'custom_handler_site_access';

    private const CUSTOM_HANDLER = 'custom';

    private const IO_SETTINGS = [
        self::HOST_PREFIX_SITE_ACCESS => ['url_prefix' => 'https://static.example.com/var/storage'],
        self::PATH_PREFIX_SITE_ACCESS => ['url_prefix' => 'var/storage'],
        self::CUSTOM_HANDLER_SITE_ACCESS => [
            'url_prefix' => 'var/storage',
            'binarydata_handler' => self::CUSTOM_HANDLER,
        ],
    ];

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        // makes the binary data handler depend on the SiteAccess
        yield new IbexaIOBundle();
    }

    protected static function getExposedServicesById(): iterable
    {
        yield from parent::getExposedServicesById();

        yield 'event_dispatcher' => EventDispatcherInterface::class;
        yield 'ibexa.cache_pool' => TagAwareAdapterInterface::class;
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $siteAccessNames = array_keys(self::IO_SETTINGS);
            $system = [];
            foreach (self::IO_SETTINGS as $siteAccessName => $ioSettings) {
                $system[$siteAccessName] = [
                    'io' => $ioSettings,
                    'languages' => ['eng-GB'],
                ];
            }

            $container->loadFromExtension('ibexa', [
                'siteaccess' => [
                    'default_siteaccess' => self::HOST_PREFIX_SITE_ACCESS,
                    'list' => $siteAccessNames,
                    'groups' => ['image_uri_group' => $siteAccessNames],
                    'match' => ['URIElement' => 1],
                ],
                'system' => $system,
            ]);
        });
    }

    /**
     * The `flysystem` handler type always uses the default URL decorator, so it cannot build different URIs.
     */
    public function process(ContainerBuilder $container): void
    {
        $handlerId = 'ibexa.core.io.binarydata_handler.' . self::CUSTOM_HANDLER;
        $container->setDefinition($handlerId, new Definition(Flysystem::class, [
            new Reference('ibexa.core.io.flysystem.default_filesystem'),
            new Definition(CustomUrlDecorator::class, [new Reference('ibexa.core.io.default_url_decorator')]),
        ]));

        $container->getDefinition('ibexa.core.io.binarydata_handler.registry')->setMethodCalls([
            ['setHandlersMap', [[
                'default' => new Reference('ibexa.core.io.binarydata_handler.flysystem.default'),
                self::CUSTOM_HANDLER => new Reference($handlerId),
            ]]],
        ]);
    }
}
