<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MVC\Symfony\Controller\Content;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\Base\Exceptions\BadStateException;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Helper\ContentPreviewHelper;
use Ibexa\Core\Helper\PreviewLocationProvider;
use Ibexa\Core\MVC\Symfony\Controller\Content\PreviewController;
use Ibexa\Core\MVC\Symfony\Event\PostSiteAccessMatchEvent;
use Ibexa\Core\MVC\Symfony\MVCEvents;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessService;
use Ibexa\Core\MVC\Symfony\View\CustomLocationControllerChecker;
use Ibexa\Tests\Integration\Core\MVC\Symfony\SiteAccess\ConfigResolverResetTestKernel;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

/**
 * A failed preview must not leave the previewed SiteAccess's config scope or the preview mode on
 * for the rest of the request (and, in a reused kernel, for whatever runs before kernel.reset).
 *
 * @covers \Ibexa\Core\MVC\Symfony\Controller\Content\PreviewController::previewContentAction
 */
final class PreviewControllerScopeRestoreTest extends IbexaKernelTestCase
{
    private const FIRST = ConfigResolverResetTestKernel::FIRST_SITE_ACCESS;
    private const SECOND = ConfigResolverResetTestKernel::SECOND_SITE_ACCESS;
    private const LANGUAGE = 'eng-US';
    private const HOME_LOCATION_ID = 2;

    protected static function getKernelClass(): string
    {
        return ConfigResolverResetTestKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::loadSchema();
        self::loadFixtures();
        self::setAdministratorUser();
    }

    /**
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function provideSubRequestErrors(): iterable
    {
        yield 'render error' => [new RuntimeException('Template error'), false];
        yield 'render error, debug mode' => [new RuntimeException('Template error'), true];
        yield 'not found' => [new NotFoundException('Location', self::HOME_LOCATION_ID), false];
        yield 'not found, debug mode' => [new NotFoundException('Location', self::HOME_LOCATION_ID), true];
    }

    /**
     * @dataProvider provideSubRequestErrors
     */
    public function testFailedSubRequestRestoresScopeAndEndsPreview(
        Throwable $subRequestError,
        bool $debugMode
    ): void {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())->method('handle')->willThrowException($subRequestError);

        $this->handleRequest(self::FIRST);
        // debug mode rethrows the error, the state it leaves behind is asserted either way
        $rethrown = false;
        try {
            $this->preview($kernel, true, $debugMode);
        } catch (BadStateException $e) {
            $rethrown = true;
        }

        self::assertSame($debugMode, $rethrown);
        $this->assertStateOf(self::FIRST);
    }

    public function testDeniedPreviewEndsPreview(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $this->handleRequest(self::FIRST);
        try {
            $this->preview($kernel, false, false);
            self::fail('Expected ' . AccessDeniedException::class);
        } catch (AccessDeniedException $e) {
        }

        $this->assertStateOf(self::FIRST);
    }

    private function preview(
        HttpKernelInterface $kernel,
        bool $granted,
        bool $debugMode
    ): void {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($granted);

        $content = self::getLocationService()->loadLocation(self::HOME_LOCATION_ID)->getContent();

        $controller = new PreviewController(
            self::getContentService(),
            self::getLocationService(),
            $kernel,
            self::getService(ContentPreviewHelper::class),
            $authorizationChecker,
            self::getService(PreviewLocationProvider::class),
            self::getService(CustomLocationControllerChecker::class),
            $debugMode
        );

        $controller->previewContentAction(
            Request::create('/'),
            $content->getId(),
            $content->getVersionInfo()->getVersionNo(),
            self::LANGUAGE,
            self::SECOND
        );
    }

    private function assertStateOf(string $siteAccessName): void
    {
        $current = self::getService(SiteAccessService::class)->getCurrent();
        self::assertNotNull($current);
        self::assertSame($siteAccessName, $current->name);

        $configResolver = self::getContainer()->get('ibexa.config.resolver');
        self::assertInstanceOf(ConfigResolverInterface::class, $configResolver);
        self::assertSame(
            ConfigResolverResetTestKernel::LANGUAGES[$siteAccessName],
            $configResolver->getParameter('languages')
        );

        self::assertFalse(self::getService(ContentPreviewHelper::class)->isPreviewActive());
    }

    /**
     * Does what SiteAccessMatchListener does for a main request: SiteAccessListener copies the matched
     * SiteAccess into the shared SiteAccess service object.
     */
    private function handleRequest(string $siteAccessName): void
    {
        $eventDispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);

        $eventDispatcher->dispatch(
            new PostSiteAccessMatchEvent(
                new SiteAccess($siteAccessName, 'header'),
                Request::create('/'),
                HttpKernelInterface::MAIN_REQUEST
            ),
            MVCEvents::SITEACCESS
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return T
     */
    private static function getService(string $className): object
    {
        $service = self::getContainer()->get($className);
        self::assertInstanceOf($className, $service);

        return $service;
    }
}
