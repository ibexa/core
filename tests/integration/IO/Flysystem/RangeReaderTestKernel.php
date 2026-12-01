<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\IO\Flysystem;

use Ibexa\Bundle\IO\ApiLoader\HandlerRegistry;
use Ibexa\Bundle\IO\IbexaIOBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\IO\Flysystem\RangeReader\RangeReaderInterface;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Registers two flysystem binarydata handlers through semantic `ibexa_io` configuration:
 * one with a `range_reader` service and one without it.
 */
final class RangeReaderTestKernel extends IbexaTestKernel
{
    public const HANDLER_WITH_RANGE_READER = 'with_range_reader';
    public const HANDLER_WITHOUT_RANGE_READER = 'without_range_reader';
    public const RANGE_READER_SERVICE_ID = 'app.io.range_reader';
    public const BINARYDATA_HANDLER_REGISTRY_ID = 'ibexa.core.io.binarydata_handler.registry';

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new IbexaIOBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setDefinition('oneup_flysystem.range_test_adapter', new Definition(InMemoryFilesystemAdapter::class));
            self::addSyntheticService($container, RangeReaderInterface::class, self::RANGE_READER_SERVICE_ID);

            $container->loadFromExtension('ibexa_io', [
                'binarydata_handlers' => [
                    self::HANDLER_WITH_RANGE_READER => [
                        'flysystem' => [
                            'adapter' => 'range_test',
                            'range_reader' => self::RANGE_READER_SERVICE_ID,
                        ],
                    ],
                    self::HANDLER_WITHOUT_RANGE_READER => [
                        'flysystem' => ['adapter' => 'range_test'],
                    ],
                ],
            ]);
        });
    }

    protected static function getExposedServicesById(): iterable
    {
        yield from parent::getExposedServicesById();

        yield self::BINARYDATA_HANDLER_REGISTRY_ID => HandlerRegistry::class;
    }
}
