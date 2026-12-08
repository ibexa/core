<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MVC\Symfony\SiteAccess;

use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Two SiteAccesses with a different `languages` setting each.
 */
final class ConfigResolverResetTestKernel extends IbexaTestKernel
{
    public const FIRST_SITE_ACCESS = 'first_site_access';
    public const SECOND_SITE_ACCESS = 'second_site_access';

    public const LANGUAGES = [
        self::FIRST_SITE_ACCESS => ['eng-GB'],
        self::SECOND_SITE_ACCESS => ['ger-DE'],
    ];

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('ibexa.site_access.list', array_keys(self::LANGUAGES));
            foreach (self::LANGUAGES as $siteAccessName => $languages) {
                $container->setParameter("ibexa.site_access.config.$siteAccessName.languages", $languages);
            }
        });
    }
}
