<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MVC\Symfony\SiteAccess;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\Helper\ContentPreviewHelper;
use Ibexa\Core\Helper\PreviewLocationProvider;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessService;
use Ibexa\Core\MVC\Symfony\View\CustomLocationControllerChecker;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Service\ResetInterface;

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

    protected static function getExposedServicesByClass(): iterable
    {
        yield from parent::getExposedServicesByClass();

        yield ContentPreviewHelper::class;
        yield PreviewLocationProvider::class;
        yield CustomLocationControllerChecker::class;
        yield SiteAccessService::class;
    }

    protected static function getExposedServicesById(): iterable
    {
        yield from parent::getExposedServicesById();

        yield 'http_kernel' => HttpKernelInterface::class;
        yield 'request_stack' => RequestStack::class;
        yield 'event_dispatcher' => EventDispatcherInterface::class;
        yield 'services_resetter' => ResetInterface::class;
        yield 'ibexa.config.resolver' => ConfigResolverInterface::class;
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $system = [];
            $groups = [];
            foreach (self::LANGUAGES as $siteAccessName => $languages) {
                $groupName = $siteAccessName . '_group';
                $groups[$groupName] = [$siteAccessName];
                $system[$siteAccessName] = ['languages' => $languages];
                $system[$groupName] = ['anonymous_user_id' => self::ANONYMOUS_USER_IDS[$siteAccessName]];
            }
            $container->loadFromExtension('ibexa', [
                'siteaccess' => [
                    'default_siteaccess' => self::FIRST_SITE_ACCESS,
                    'list' => array_keys(self::LANGUAGES),
                    'groups' => $groups,
                    'match' => ['URIElement' => 1],
                ],
                'system' => $system,
            ]);
        });
    }
}
