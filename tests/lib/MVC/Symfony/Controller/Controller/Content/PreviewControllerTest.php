<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Controller\Controller\Content;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Exceptions\Exception;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Core\Base\Exceptions\BadStateException;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Base\Exceptions\UnauthorizedException;
use Ibexa\Core\Helper\ContentPreviewHelper;
use Ibexa\Core\Helper\PreviewLocationProvider;
use Ibexa\Core\MVC\Symfony\Controller\Content\PreviewController;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\View\CustomLocationControllerChecker;
use Ibexa\Core\Repository\Values\Content\Location as CoreLocation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[CoversClass(PreviewController::class)]
final class PreviewControllerTest extends TestCase
{
    /** @var ContentService&MockObject */
    protected ContentService $contentService;

    /** @var LocationService&MockObject */
    protected LocationService $locationService;

    /** @var HttpKernelInterface&MockObject */
    protected HttpKernelInterface $httpKernel;

    /** @var ContentPreviewHelper&MockObject */
    protected ContentPreviewHelper $previewHelper;

    /** @var AuthorizationCheckerInterface&MockObject */
    protected AuthorizationCheckerInterface $authorizationChecker;

    /** @var PreviewLocationProvider&MockObject */
    protected PreviewLocationProvider $locationProvider;

    protected CustomLocationControllerChecker & Stub $controllerChecker;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contentService = $this->createMock(ContentService::class);
        $this->locationService = $this->createMock(LocationService::class);
        $this->httpKernel = $this->createMock(HttpKernelInterface::class);
        $this->previewHelper = $this->createMock(ContentPreviewHelper::class);
        $this->authorizationChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $this->locationProvider = $this->createMock(PreviewLocationProvider::class);
        $this->controllerChecker = self::createStub(CustomLocationControllerChecker::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    protected function getPreviewController(bool $debugMode = false): PreviewController
    {
        return new PreviewController(
            $this->contentService,
            $this->locationService,
            $this->httpKernel,
            $this->previewHelper,
            $this->authorizationChecker,
            $this->locationProvider,
            $this->controllerChecker,
            $debugMode,
            $this->logger
        );
    }

    /**
     * @throws Exception
     */
    public function testPreviewUnauthorized(): void
    {
        $this->expectException(AccessDeniedException::class);

        $controller = $this->getPreviewController();
        $contentId = 123;
        $lang = 'eng-GB';
        $versionNo = 3;
        $this->contentService
            ->expects($this->once())
            ->method('loadContent')
            ->with($contentId, [$lang], $versionNo)
            ->willThrowException(new UnauthorizedException('foo', 'bar'))
        ;

        $controller->previewContentAction(new Request(), $contentId, $versionNo, $lang, 'test');
    }

    /**
     * @throws Exception
     */
    public function testPreviewCanUserFail(): void
    {
        $controller = $this->getPreviewController();
        $contentId = 123;
        $lang = 'eng-GB';
        $versionNo = 3;
        $content = self::createStub(Content::class);

        $location = self::createStub(Location::class);
        $this->locationProvider
            ->method('loadMainLocationByContent')
            ->with($content)
            ->willReturn($location)
        ;
        $this->contentService
            ->method('loadContent')
            ->with($contentId, [$lang], $versionNo)
            ->willReturn($content)
        ;

        $this->authorizationChecker->method('isGranted')->willReturn(false);

        $this->expectException(AccessDeniedException::class);

        $controller->previewContentAction(new Request(), $contentId, $versionNo, $lang, 'test');
    }

    public function testPreviewWithLogMessage(): void
    {
        $controller = $this->getPreviewController();
        $contentId = 123;
        $lang = 'eng-GB';
        $versionNo = 3;
        $content = self::createStub(Content::class);

        $location = $this->createMock(Location::class);
        $location->method('__get')->with('id')->willReturn('42');

        $siteAccess = self::createStub(SiteAccess::class);
        $this->locationProvider
            ->method('loadMainLocationByContent')
            ->with($content)
            ->willReturn($location)
        ;
        $this->contentService
            ->method('loadContent')
            ->with($contentId, [$lang], $versionNo)
            ->willReturn($content)
        ;

        $this->authorizationChecker->method('isGranted')->willReturn(true);
        $siteAccess->name = 'test';
        $this->previewHelper->method('getOriginalSiteAccess')->willReturn($siteAccess);
        $this->httpKernel->method('handle')->willThrowException(new NotFoundException('Foo Property', 'foobar'));

        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with('Location (42) not found or not available in requested language (eng-GB) when loading the preview page');

        $controller->previewContentAction(new Request(), $contentId, $versionNo, $lang, 'test');
    }

    public function testPreviewDoesNotRestoreConfigScopeWhenChangingItFails(): void
    {
        $content = self::createStub(Content::class);
        $this->contentService->method('loadContent')->willReturn($content);
        $this->locationProvider->method('loadMainLocationByContent')->willReturn(self::createStub(Location::class));
        $this->authorizationChecker->method('isGranted')->willReturn(true);
        $this->previewHelper->method('getOriginalSiteAccess')->willReturn(new SiteAccess('foo'));

        $exception = new InvalidArgumentException('Invalid SiteAccess name provided for reverse matching: undefined_sa');
        $this->previewHelper
            ->expects($this->once())
            ->method('changeConfigScope')
            ->with('undefined_sa')
            ->willThrowException($exception);

        $this->previewHelper
            ->expects($this->never())
            ->method('restoreConfigScope');

        $previewActiveStates = [];
        $this->previewHelper
            ->expects($this->exactly(2))
            ->method('setPreviewActive')
            ->willReturnCallback(static function (bool $previewActive) use (&$previewActiveStates): void {
                $previewActiveStates[] = $previewActive;
            });

        try {
            $this->getPreviewController()->previewContentAction(new Request(), 123, 1, 'eng-GB', 'undefined_sa');
            self::fail('The changeConfigScope() exception should propagate');
        } catch (InvalidArgumentException $e) {
            self::assertSame($exception, $e);
        }

        self::assertSame([true, false], $previewActiveStates);
    }

    /**
     * @return iterable<string, array{\Exception, bool, class-string<\Throwable>|null}>
     */
    public static function getDataForTestPreviewRestoresConfigScopeWhenSubRequestFails(): iterable
    {
        yield 'generic error turned into a response' => [new InvalidArgumentException('Sub-request failed'), false, null];
        yield 'generic error rethrown in debug mode' => [new InvalidArgumentException('Sub-request failed'), true, BadStateException::class];
        yield 'not found error rethrown in debug mode' => [new NotFoundException('Location', 456), true, BadStateException::class];
    }

    /**
     * @param class-string<\Throwable>|null $expectedException
     */
    #[DataProvider('getDataForTestPreviewRestoresConfigScopeWhenSubRequestFails')]
    public function testPreviewRestoresConfigScopeWhenSubRequestFails(
        \Exception $subRequestException,
        bool $debugMode,
        ?string $expectedException
    ): void {
        $content = self::createStub(Content::class);
        $location = new CoreLocation(['id' => 456]);
        $previewSiteAccess = new SiteAccess('test', 'preview');

        $this->contentService->method('loadContent')->willReturn($content);
        $this->locationProvider->method('loadMainLocationByContent')->willReturn($location);
        $this->authorizationChecker->method('isGranted')->willReturn(true);
        $this->configurePreviewHelper($content, $location, new SiteAccess('foo'), $previewSiteAccess);
        $this->httpKernel->method('handle')->willThrowException($subRequestException);

        if ($expectedException !== null) {
            $this->expectException($expectedException);
        }
        $this->getPreviewController($debugMode)->previewContentAction(new Request(), 123, 1, 'eng-GB', $previewSiteAccess->name);
    }

    /**
     * @return iterable<string, array{SiteAccess|null, int, string, int, int|null, string|null}>
     */
    public static function getDataForTestPreview(): iterable
    {
        yield 'with different SiteAccess, main Location' => [
            new SiteAccess('test', 'preview'),
            123, // contentId
            'eng-GB',
            3, // versionNo
            null, // secondary Location Id
            null,
        ];

        yield 'with default SiteAccess, main Location' => [
            null,
            234, // contentId
            'ger-DE',
            1, // versionNo
            null, // secondary Location Id
            null,
        ];

        yield 'with different SiteAccess, secondary Location' => [
            new SiteAccess('test', 'preview'),
            567, // contentId
            'eng-GB',
            11, // versionNo
            220, // secondary Location Id
            null,
        ];

        yield 'with default SiteAccess, secondary Location' => [
            null,
            234, // contentId
            'ger-DE',
            1, // versionNo
            221, // secondary Location Id
            null,
        ];

        yield 'with different SiteAccess and different viewType' => [
            new SiteAccess('test', 'preview'),
            789, // contentId
            'eng-GB',
            9, // versionNo
            null,
            'foo_view_type',
        ];
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getDataForTestPreview')]
    public function testPreview(
        ?SiteAccess $previewSiteAccess,
        int $contentId,
        string $language,
        int $versionNo,
        ?int $locationId,
        ?string $viewType = null
    ): void {
        $content = self::createStub(Content::class);
        $location = $this->getMockBuilder(Location::class)
             ->setConstructorArgs([['id' => $locationId ?? 456]])
             ->getMockForAbstractClass();

        if (null === $locationId) {
            $this->locationProvider->method('loadMainLocationByContent')->with($content)->willReturn($location);
        } else {
            $this->locationService->method('loadLocation')->with($locationId)->willReturn($location);
        }

        $this->contentService
            ->method('loadContent')
            ->with($contentId, [$language], $versionNo)
            ->willReturn($content);

        $this->authorizationChecker->method('isGranted')->willReturn(true);

        $originalSiteAccess = new SiteAccess('foo');

        $request = new Request();
        $request->attributes->set('semanticPathinfo', '/foo/bar');
        if (null !== $viewType) {
            $request->query->set('viewType', $viewType);
        }

        $this->configurePreviewHelper(
            $content,
            $location,
            $originalSiteAccess,
            $previewSiteAccess
        );

        $forwardRequestParameters = $this->getExpectedForwardRequestParameters(
            $location,
            $content,
            $previewSiteAccess ?? $originalSiteAccess,
            $language,
            $viewType
        );

        // the actual assertion happens here, checking if the forward request params are correct
        $this->httpKernel
            ->method('handle')
            ->with($request->duplicate(null, null, $forwardRequestParameters), HttpKernelInterface::SUB_REQUEST)
            ->willReturn(new Response())
        ;

        $controller = $this->getPreviewController();
        $controller->previewContentAction(
            $request,
            $contentId,
            $versionNo,
            $language,
            $previewSiteAccess !== null ? $previewSiteAccess->name : null,
            $locationId
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getExpectedForwardRequestParameters(
        Location $location,
        Content $content,
        SiteAccess $previewSiteAccess,
        string $language,
        ?string $viewType
    ): array {
        return [
            '_controller' => 'ibexa_content::viewAction',
            '_route' => 'ibexa.content.view',
            '_route_params' => [
                'contentId' => $content->id,
                'locationId' => $location->id,
            ],
            'location' => $location,
            'content' => $content,
            'viewType' => $viewType ?? 'full',
            'layout' => true,
            'params' => [
                'content' => $content,
                'location' => $location,
                'isPreview' => true,
                'language' => $language,
            ],
            'siteaccess' => $previewSiteAccess,
            'semanticPathinfo' => '/foo/bar',
        ];
    }

    private function configurePreviewHelper(
        Content $content,
        Location $location,
        SiteAccess $originalSiteAccess,
        ?SiteAccess $previewSiteAccess = null
    ): void {
        $matcher = $this->exactly(2);
        $this->previewHelper
            ->expects($matcher)
            ->method('setPreviewActive')->willReturnCallback(static function (...$parameters) use ($matcher): void {
                if ($matcher->numberOfInvocations() === 1) {
                    self::assertTrue($parameters[0]);
                }
                if ($matcher->numberOfInvocations() === 2) {
                    self::assertFalse($parameters[0]);
                }
            })
        ;

        $this->previewHelper
            ->expects($this->once())
            ->method('setPreviewedContent')
            ->with($content)
        ;
        $this->previewHelper
            ->expects($this->once())
            ->method('setPreviewedLocation')
            ->with($location)
        ;
        $this->previewHelper
            ->expects($this->once())
            ->method('getOriginalSiteAccess')
            ->willReturn($originalSiteAccess)
        ;

        if ($previewSiteAccess !== null) {
            $this->previewHelper
                ->expects($this->once())
                ->method('changeConfigScope')
                ->with($previewSiteAccess->name)
                ->willReturn($previewSiteAccess)
            ;
        }

        $this->previewHelper
            ->expects($previewSiteAccess !== null ? $this->once() : $this->never())
            ->method('restoreConfigScope')
        ;
    }
}
