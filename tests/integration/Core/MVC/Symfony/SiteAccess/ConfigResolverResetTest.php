<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MVC\Symfony\SiteAccess;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\MVC\Symfony\Event\PostSiteAccessMatchEvent;
use Ibexa\Core\MVC\Symfony\Event\ScopeChangeEvent;
use Ibexa\Core\MVC\Symfony\MVCEvents;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A persistent PHP worker resets services before every request after the first one.
 * The config scope one request switched to must not decide the config of the next one.
 *
 * @covers \Ibexa\Bundle\Core\DependencyInjection\Configuration\ConfigResolver\SiteAccessConfigResolver::reset
 */
final class ConfigResolverResetTest extends IbexaKernelTestCase
{
    private const FIRST = ConfigResolverResetTestKernel::FIRST_SITE_ACCESS;
    private const SECOND = ConfigResolverResetTestKernel::SECOND_SITE_ACCESS;

    protected static function getKernelClass(): string
    {
        return ConfigResolverResetTestKernel::class;
    }

    public function testNextRequestAfterUnrestoredPreviewResolvesItsOwnConfig(): void
    {
        $this->handleRequest(self::FIRST);
        $this->changeScope(self::SECOND, MVCEvents::CONFIG_SCOPE_CHANGE);
        self::assertConfigOf(self::SECOND);

        $this->resetServices();
        $this->handleRequest(self::FIRST);

        self::assertConfigOf(self::FIRST);
    }

    public function testNextRequestAfterRestoredPreviewResolvesItsOwnConfig(): void
    {
        $this->handleRequest(self::FIRST);
        $this->changeScope(self::SECOND, MVCEvents::CONFIG_SCOPE_CHANGE);
        $this->changeScope(self::FIRST, MVCEvents::CONFIG_SCOPE_RESTORE);

        $this->resetServices();
        $this->handleRequest(self::SECOND);

        self::assertConfigOf(self::SECOND);
    }

    /**
     * Does what SiteAccessMatchListener does for a main request: SiteAccessListener copies the matched
     * SiteAccess into the shared SiteAccess service object.
     */
    private function handleRequest(string $siteAccessName): void
    {
        $this->getEventDispatcher()->dispatch(
            new PostSiteAccessMatchEvent(
                new SiteAccess($siteAccessName, 'header'),
                Request::create('/'),
                HttpKernelInterface::MAIN_REQUEST
            ),
            MVCEvents::SITEACCESS
        );
    }

    private function changeScope(
        string $siteAccessName,
        string $eventName
    ): void {
        $this->getEventDispatcher()->dispatch(new ScopeChangeEvent(new SiteAccess($siteAccessName)), $eventName);
    }

    /**
     * `languages` is resolved on the SiteAccess scope, `anonymous_user_id` on the SiteAccess group scope.
     */
    private static function assertConfigOf(string $siteAccessName): void
    {
        $configResolver = self::getContainer()->get('ibexa.config.resolver');
        self::assertInstanceOf(ConfigResolverInterface::class, $configResolver);

        self::assertSame(
            ConfigResolverResetTestKernel::LANGUAGES[$siteAccessName],
            $configResolver->getParameter('languages')
        );
        self::assertSame(
            ConfigResolverResetTestKernel::ANONYMOUS_USER_IDS[$siteAccessName],
            $configResolver->getParameter('anonymous_user_id')
        );
    }

    private function resetServices(): void
    {
        $servicesResetter = self::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $servicesResetter);
        $servicesResetter->reset();
    }

    private function getEventDispatcher(): EventDispatcherInterface
    {
        $eventDispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);

        return $eventDispatcher;
    }
}
