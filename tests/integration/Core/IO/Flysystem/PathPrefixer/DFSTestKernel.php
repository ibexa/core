<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\IO\Flysystem\PathPrefixer;

use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\IO\Flysystem\PathPrefixer\DFSSiteAccessAwarePathPrefixer;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Configures the DFS root directory the same way as the DFS configuration shipped with recipes does.
 */
final class DFSTestKernel extends IbexaTestKernel
{
    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('ibexa.io.nfs.adapter.config', [
                'root' => '%env(string:DFS_NFS_PATH)%',
                'path' => '$var_dir$/$storage_dir$/',
                'writeFlags' => null,
                'linkHandling' => null,
                'permissions' => [],
            ]);
        });
    }

    protected static function getExposedServicesByClass(): iterable
    {
        yield from parent::getExposedServicesByClass();

        yield DFSSiteAccessAwarePathPrefixer::class;
    }
}
