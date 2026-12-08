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
 * Two SiteAccesses, each in its own group, with a different `languages` setting each (SiteAccess scope)
 * and a different `anonymous_user_id` each (group scope).
 */
final class ConfigResolverResetTestKernel extends IbexaTestKernel
{
    public const FIRST_SITE_ACCESS = 'first_site_access';
    public const SECOND_SITE_ACCESS = 'second_site_access';

    public const LANGUAGES = [
        self::FIRST_SITE_ACCESS => ['eng-GB'],
        self::SECOND_SITE_ACCESS => ['ger-DE'],
    ];

    public const ANONYMOUS_USER_IDS = [
        self::FIRST_SITE_ACCESS => 10,
        self::SECOND_SITE_ACCESS => 14,
    ];

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('ibexa.site_access.list', array_keys(self::LANGUAGES));
            $groups = [];
            $groupsBySiteAccess = [];
            foreach (self::LANGUAGES as $siteAccessName => $languages) {
                $groupName = $siteAccessName . '_group';
                $groups[$groupName] = [$siteAccessName];
                $groupsBySiteAccess[$siteAccessName] = [$groupName];
                $container->setParameter("ibexa.site_access.config.$siteAccessName.languages", $languages);
                $container->setParameter(
                    "ibexa.site_access.config.$groupName.anonymous_user_id",
                    self::ANONYMOUS_USER_IDS[$siteAccessName]
                );
            }
            $container->setParameter('ibexa.site_access.groups', $groups);
            $container->setParameter('ibexa.site_access.groups_by_site_access', $groupsBySiteAccess);
        });
    }
}
