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
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;
use TypeError;

/**
 * A failed preview must not leave the previewed SiteAccess's config scope or the preview mode on
 * for the rest of the request (and, in a reused kernel, for whatever runs before kernel.reset).
 */
#[CoversMethod(PreviewController::class, 'previewContentAction')]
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
     * @return iterable<string, array{Throwable, bool, class-string<Throwable>|null}>
     */
    public static function provideSubRequestErrors(): iterable
    {
        $notFound = new NotFoundException('Location', self::HOME_LOCATION_ID);
        $typeError = new TypeError('Argument #1 must be of type int, string given');

        yield 'render error' => [new RuntimeException('Template error'), false, null];
        yield 'render error, debug mode' => [new RuntimeException('Template error'), true, BadStateException::class];
        yield 'not found' => [$notFound, false, null];
        yield 'not found, debug mode' => [$notFound, true, BadStateException::class];
        yield 'type error' => [$typeError, false, TypeError::class];
        yield 'type error, debug mode' => [$typeError, true, TypeError::class];
    }

    /**
     * The sub-request runs through the real HttpKernel, so the SiteAccess it matches is put back
     * (or not) exactly as in production: HttpKernel finishes a sub-request only for an \Exception.
     *
     * @param class-string<Throwable>|null $expectedThrown
     */
    #[DataProvider('provideSubRequestErrors')]
    public function testFailedSubRequestRestoresScopeAndEndsPreview(
        Throwable $subRequestError,
        bool $debugMode,
        ?string $expectedThrown
    ): void {
        $this->getEventDispatcher()->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($subRequestError): void {
                if (!$event->isMainRequest()) {
                    throw $subRequestError;
                }
            },
            // right after SiteAccessMatchListener (45) matched the previewed SiteAccess
            40
        );

        $request = $this->handleRequest(self::FIRST);
        $thrown = null;
        try {
            $this->preview(
                $request,
                self::getServiceByClassName(HttpKernelInterface::class, 'http_kernel'),
                true,
                $debugMode
            );
        } catch (Throwable $e) {
            $thrown = get_class($e);
        }

        self::assertSame($expectedThrown, $thrown);
        $this->assertStateOf(self::FIRST);
    }

    public function testDeniedPreviewEndsPreview(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->never())->method('handle');

        $request = $this->handleRequest(self::FIRST);
        $denied = false;
        try {
            $this->preview($request, $kernel, false, false);
        } catch (AccessDeniedException $e) {
            $denied = true;
        }

        self::assertTrue($denied, AccessDeniedException::class . ' was not thrown');

        $this->assertStateOf(self::FIRST);
    }

    private function preview(
        Request $request,
        HttpKernelInterface $kernel,
        bool $granted,
        bool $debugMode
    ): void {
        $authorizationChecker = self::createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($granted);

        $content = self::getLocationService()->loadLocation(self::HOME_LOCATION_ID)->getContent();

        $controller = new PreviewController(
            self::getContentService(),
            self::getLocationService(),
            $kernel,
            self::getServiceByClassName(ContentPreviewHelper::class),
            $authorizationChecker,
            self::getServiceByClassName(PreviewLocationProvider::class),
            self::getServiceByClassName(CustomLocationControllerChecker::class),
            $debugMode,
            null,
            $this->getEventDispatcher()
        );

        $controller->previewContentAction(
            $request,
            $content->getId(),
            $content->getVersionInfo()->getVersionNo(),
            self::LANGUAGE,
            self::SECOND
        );
    }

    private function assertStateOf(string $siteAccessName): void
    {
        $current = self::getServiceByClassName(SiteAccessService::class)->getCurrent();
        self::assertNotNull($current);
        self::assertSame($siteAccessName, $current->name);

        $configResolver = self::getContainer()->get('ibexa.config.resolver');
        self::assertInstanceOf(ConfigResolverInterface::class, $configResolver);
        self::assertSame(
            ConfigResolverResetTestKernel::LANGUAGES[$siteAccessName],
            $configResolver->getParameter('languages')
        );

        self::assertFalse(self::getServiceByClassName(ContentPreviewHelper::class)->isPreviewActive());
    }

    /**
     * Does what SiteAccessMatchListener does for a main request: the matched SiteAccess goes to the request
     * attributes, and SiteAccessListener copies it into the shared SiteAccess service object.
     */
    private function handleRequest(string $siteAccessName): Request
    {
        $siteAccess = new SiteAccess($siteAccessName, 'header');
        $request = Request::create('/');
        $request->attributes->set('siteaccess', $siteAccess);
        self::getServiceByClassName(RequestStack::class, 'request_stack')->push($request);

        $this->getEventDispatcher()->dispatch(
            new PostSiteAccessMatchEvent($siteAccess, $request, HttpKernelInterface::MAIN_REQUEST),
            MVCEvents::SITEACCESS
        );

        return $request;
    }

    private function getEventDispatcher(): EventDispatcherInterface
    {
        return self::getServiceByClassName(EventDispatcherInterface::class, 'event_dispatcher');
    }
}
