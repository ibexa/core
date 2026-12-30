<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventSubscriber;

use DateTimeImmutable;
use Ibexa\Bundle\Core\EventSubscriber\MaintenanceModeSubscriber;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\RequestTypeResolver;
use Ibexa\Core\MaintenanceMode\Response\GraphQlResponseRenderer;
use Ibexa\Core\MaintenanceMode\Response\ResponseParameters;
use Ibexa\Core\MaintenanceMode\Response\ResponseRendererInterface;
use Ibexa\Core\MaintenanceMode\Response\RestResponseRenderer;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @covers \Ibexa\Bundle\Core\EventSubscriber\MaintenanceModeSubscriber
 */
final class MaintenanceModeSubscriberTest extends TestCase
{
    private const NOW = '2026-12-20 12:00:00';
    private const TOKEN = 'open-sesame';

    /** @var array<string, mixed> */
    private array $config;

    private ?MaintenanceModeFlag $flag;

    private BypassTokenManager $tokenManager;

    private bool $debug;

    protected function setUp(): void
    {
        $this->debug = true;
        $this->tokenManager = new BypassTokenManager('app-secret');
        $this->flag = new MaintenanceModeFlag(null, null, null, $this->tokenManager->hashToken(self::TOKEN));
        $this->config = [
            'maintenance_mode.allowed_ips' => [],
            'maintenance_mode.response_code' => 503,
            'maintenance_mode.retry_after' => 3600,
            'maintenance_mode.show_end_date' => false,
            'maintenance_mode.template' => 'maintenance.twig',
            'maintenance_mode.block_rest' => true,
            'maintenance_mode.block_graphql' => true,
            'maintenance_mode.excluded_paths' => ['^/health'],
            'maintenance_mode.rest_path_pattern' => '^/api/ibexa/',
            'maintenance_mode.graphql_path_pattern' => '^/graphql(/|$)',
        ];
    }

    public function testSubscribesJustAfterSiteAccessMatchingAndAfterTheCacheHeaderListeners(): void
    {
        self::assertSame(
            [
                KernelEvents::REQUEST => [['onKernelRequest', 44]],
                KernelEvents::RESPONSE => [['onKernelResponse', -200]],
            ],
            MaintenanceModeSubscriber::getSubscribedEvents()
        );
    }

    /**
     * @dataProvider provideChannels
     *
     * @param array<string, mixed> $attributes
     * @param array<string, string> $server
     */
    public function testRespondsPerChannel(
        string $uri,
        array $attributes,
        array $server,
        string $expectedContentType,
        string $expectedBodyPart
    ): void {
        $event = $this->handle($this->createRequest($uri, $attributes, $server));

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('3600', $response->headers->get('Retry-After'));
        self::assertStringContainsString($expectedContentType, (string)$response->headers->get('Content-Type'));
        self::assertStringContainsString($expectedBodyPart, (string)$response->getContent());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>, string, string}>
     */
    public function provideChannels(): iterable
    {
        yield 'web' => ['/products', [], [], 'text/html', 'web page for site'];
        yield 'rest json by default' => [
            '/api/ibexa/v2/content',
            ['is_rest_request' => true],
            ['HTTP_ACCEPT' => '*/*'],
            'application/vnd.ibexa.api.ErrorMessage+json',
            '"errorCode":503',
        ];
        yield 'rest xml' => [
            '/api/ibexa/v2/content',
            ['is_rest_request' => true],
            ['HTTP_ACCEPT' => 'application/xml'],
            'application/vnd.ibexa.api.ErrorMessage+xml',
            '<errorCode>503</errorCode>',
        ];
        yield 'rest by path, not marked by ibexa/rest' => [
            '/api/ibexa/v3/products',
            [],
            ['HTTP_ACCEPT' => '*/*'],
            'application/vnd.ibexa.api.ErrorMessage+json',
            '"errorCode":503',
        ];
        yield 'graphql' => ['/graphql', [], [], 'application/json', '"errors"'];
        yield 'url alias starting like the web debug toolbar' => ['/_wdtfoo', [], [], 'text/html', 'web page for site'];
        yield 'url alias below the bypass route' => ['/_maintenance/a/b', [], [], 'text/html', 'web page for site'];
    }

    /**
     * @dataProvider provideEndDateCases
     */
    public function testEndDateIsOnlyShownWhenConfigured(
        ?DateTimeImmutable $until,
        bool $showEndDate,
        string $expectedRetryAfter,
        bool $expectEndDateInBody
    ): void {
        $this->flag = new MaintenanceModeFlag(null, null, $until);
        $this->config['maintenance_mode.show_end_date'] = $showEndDate;

        $response = $this->handle($this->createRequest('/products'))->getResponse();

        self::assertNotNull($response);
        self::assertSame($expectedRetryAfter, $response->headers->get('Retry-After'));
        self::assertSame($expectEndDateInBody, strpos((string)$response->getContent(), '2026-12-20T12:30:00') !== false);
    }

    /**
     * @return iterable<string, array{DateTimeImmutable|null, bool, string, bool}>
     */
    public function provideEndDateCases(): iterable
    {
        $until = new DateTimeImmutable('2026-12-20 12:30:00');

        yield 'end date hidden' => [$until, false, '3600', false];
        yield 'end date shown' => [$until, true, '1800', true];
        yield 'no end date, hidden' => [null, false, '3600', false];
        yield 'no end date, shown' => [null, true, '3600', false];
    }

    public function testUsesTheConfiguredResponseCode(): void
    {
        $this->config['maintenance_mode.response_code'] = 500;

        $response = $this->handle($this->createRequest('/products'))->getResponse();

        self::assertNotNull($response);
        self::assertSame(500, $response->getStatusCode());
    }

    /**
     * @dataProvider provideRequestsLeftAlone
     *
     * @param array<string, mixed> $attributes
     * @param array<string, string> $server
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $configOverrides
     */
    public function testLeavesRequestAlone(
        string $uri,
        array $attributes = [],
        array $server = [],
        array $headers = [],
        array $cookies = [],
        array $configOverrides = [],
        bool $maintenanceActive = true
    ): void {
        $this->config = array_merge($this->config, $configOverrides);
        if (!$maintenanceActive) {
            $this->flag = null;
        }

        $request = $this->createRequest($uri, $attributes, $server, $cookies);
        $request->headers->add($headers);

        self::assertNull($this->handle($request)->getResponse());
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public function provideRequestsLeftAlone(): iterable
    {
        yield 'maintenance not active' => ['/products', [], [], [], [], [], false];
        yield 'profiler' => ['/_profiler/abc'];
        yield 'web debug toolbar' => ['/_wdt/abc'];
        yield 'bypass route' => ['/_maintenance/' . self::TOKEN];
        yield 'bypass route behind siteaccess prefix' => ['/site/_maintenance/x', ['semanticPathinfo' => '/_maintenance/x']];
        yield 'excluded path' => ['/health/live'];
        yield 'user context hash' => ['/_fos_user_context_hash'];
        yield 'user context hash behind siteaccess prefix' => ['/site/_fos_user_context_hash', ['semanticPathinfo' => '/_fos_user_context_hash']];
        yield 'invalidate token' => ['/_ibexa_http_invalidatetoken'];
        yield 'invalidate token behind siteaccess prefix' => ['/site/_ibexa_http_invalidatetoken', ['semanticPathinfo' => '/_ibexa_http_invalidatetoken']];
        yield 'repository binary file' => ['/var/site/storage/images/1/logo.png'];
        yield 'allowed ip' => ['/products', [], ['REMOTE_ADDR' => '203.0.113.7'], [], [], ['maintenance_mode.allowed_ips' => ['203.0.113.0/24']]];
        yield 'bypass header' => ['/products', [], [], [BypassTokenManager::HEADER_NAME => self::TOKEN]];
        yield 'rest not blocked' => ['/api', ['is_rest_request' => true], [], [], [], ['maintenance_mode.block_rest' => false]];
        yield 'rest by path not blocked' => ['/api/ibexa/v3/products', [], [], [], [], ['maintenance_mode.block_rest' => false]];
        yield 'graphql not blocked' => ['/graphql', [], [], [], [], ['maintenance_mode.block_graphql' => false]];
    }

    /**
     * @dataProvider provideDebugPaths
     */
    public function testProfilerIsInMaintenanceOutsideDebug(string $uri): void
    {
        $this->debug = false;

        self::assertNotNull($this->handle($this->createRequest($uri))->getResponse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function provideDebugPaths(): iterable
    {
        yield 'profiler' => ['/_profiler/abc'];
        yield 'web debug toolbar' => ['/_wdt/abc'];
    }

    /**
     * @dataProvider provideFragmentRequests
     *
     * @param array<string, mixed> $attributes
     */
    public function testFragmentGetsAnEmptyUncachedResponse(
        string $uri,
        array $attributes
    ): void {
        $response = $this->respond($this->createRequest($uri, $attributes));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertStringContainsString('no-store', (string)$response->headers->get('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public function provideFragmentRequests(): iterable
    {
        yield 'fragment' => ['/_fragment', []];
        yield 'fragment behind siteaccess prefix' => ['/site/_fragment', ['semanticPathinfo' => '/_fragment']];
    }

    public function testLeavesRequestWithValidBypassCookieAlone(): void
    {
        $hash = $this->tokenManager->hashToken(self::TOKEN);
        $cookie = $this->tokenManager->createCookieValue($hash);
        $this->flag = new MaintenanceModeFlag(null, null, null, $hash);

        $request = $this->createRequest('/products', [], [], [$this->tokenManager->getCookieName($hash) => $cookie]);

        self::assertNull($this->handle($request)->getResponse());
    }

    /**
     * @dataProvider provideInvalidBypasses
     *
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public function testInvalidBypassIsNotHonoured(
        array $headers,
        array $cookies
    ): void {
        $request = $this->createRequest('/products', [], [], $cookies);
        $request->headers->add($headers);

        self::assertNotNull($this->handle($request)->getResponse());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public function provideInvalidBypasses(): iterable
    {
        yield 'wrong header token' => [[BypassTokenManager::HEADER_NAME => 'guess'], []];
        $tokenManager = new BypassTokenManager('app-secret');
        $hash = $tokenManager->hashToken(self::TOKEN);

        yield 'forged cookie' => [[], [$tokenManager->getCookieName($hash) => 'forged']];
        yield 'valid cookie value under another name' => [[], ['ibexa-maintenance-bypass-0000000000000000' => $tokenManager->createCookieValue($hash)]];
    }

    /**
     * @dataProvider provideLookalikePaths
     */
    public function testBuiltInExcludedPathsDoNotMatchLookalikes(string $uri): void
    {
        self::assertNotNull($this->handle($this->createRequest($uri))->getResponse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function provideLookalikePaths(): iterable
    {
        yield 'hash with suffix' => ['/_fos_user_context_hash/x'];
        yield 'hash nested' => ['/news/_fos_user_context_hash'];
        yield 'token with suffix' => ['/_ibexa_http_invalidatetoken2'];
        yield 'token nested' => ['/news/_ibexa_http_invalidatetoken'];
    }

    public function testBypassHeaderIsIgnoredWhenNoSecretIsStored(): void
    {
        $this->flag = new MaintenanceModeFlag();

        $request = $this->createRequest('/products');
        $request->headers->set(BypassTokenManager::HEADER_NAME, self::TOKEN);

        self::assertNotNull($this->handle($request)->getResponse());
    }

    /**
     * @dataProvider provideRequestsWithNoStoreResponse
     *
     * @param array<string, string> $server
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public function testResponseIsNotStoredBySharedCaches(
        array $server,
        array $headers,
        array $cookies
    ): void {
        $this->config['maintenance_mode.allowed_ips'] = ['203.0.113.0/24'];

        $response = $this->respond($this->createBypassingRequest('/products', $server, $headers, $cookies));

        $cacheControl = (string)$response->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, array<string, string>}>
     */
    public function provideRequestsWithNoStoreResponse(): iterable
    {
        $tokenManager = new BypassTokenManager('app-secret');

        yield 'maintenance response' => [[], [], []];
        yield 'allowed ip' => [['REMOTE_ADDR' => '203.0.113.7'], [], []];
        yield 'header' => [[], [BypassTokenManager::HEADER_NAME => self::TOKEN], []];
        yield 'cookie' => [
            [],
            [],
            [
                $tokenManager->getCookieName($tokenManager->hashToken(self::TOKEN)) => $tokenManager->createCookieValue($tokenManager->hashToken(self::TOKEN)),
            ],
        ];
    }

    /**
     * @dataProvider provideResponsesLeftAlone
     */
    public function testResponseIsLeftAloneWhenTheBypassDidNotApply(
        string $uri,
        bool $maintenanceActive,
        int $responseRequestType
    ): void {
        if (!$maintenanceActive) {
            $this->flag = null;
        }

        $request = $this->createBypassingRequest($uri, [], [BypassTokenManager::HEADER_NAME => self::TOKEN], []);

        self::assertSame(
            'public, s-maxage=600',
            $this->respond($request, $responseRequestType)->headers->get('Cache-Control')
        );
    }

    /**
     * @return iterable<string, array{string, bool, int}>
     */
    public function provideResponsesLeftAlone(): iterable
    {
        yield 'maintenance not active' => ['/products', false, HttpKernelInterface::MAIN_REQUEST];
        yield 'excluded path' => ['/health/live', true, HttpKernelInterface::MAIN_REQUEST];
        yield 'sub-request' => ['/products', true, HttpKernelInterface::SUB_REQUEST];
    }

    /**
     * @dataProvider provideRemoteApiRequests
     *
     * @param array<string, mixed> $attributes
     */
    public function testResponseOfRequestLetThroughByConfigurationIsLeftAlone(
        string $uri,
        array $attributes,
        string $configKey
    ): void {
        $this->config[$configKey] = false;

        self::assertSame(
            'public, s-maxage=600',
            $this->respond($this->createRequest($uri, $attributes))->headers->get('Cache-Control')
        );
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public function provideRemoteApiRequests(): iterable
    {
        yield 'rest not blocked' => ['/api', ['is_rest_request' => true], 'maintenance_mode.block_rest'];
        yield 'graphql not blocked' => ['/graphql', [], 'maintenance_mode.block_graphql'];
    }

    public function testIgnoresSubRequestsAndRequestsWithoutSiteAccess(): void
    {
        $subRequest = new RequestEvent($this->createStub(HttpKernelInterface::class), $this->createRequest('/products'), HttpKernelInterface::SUB_REQUEST);
        $this->createSubscriber()->onKernelRequest($subRequest);
        self::assertNull($subRequest->getResponse());

        $noSiteAccess = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/products'), HttpKernelInterface::MAIN_REQUEST);
        $this->createSubscriber()->onKernelRequest($noSiteAccess);
        self::assertNull($noSiteAccess->getResponse());
    }

    /**
     * Runs the request, then its response through the subscriber, after a cache header listener
     * has made it cacheable: the maintenance response when there is one, else a page.
     */
    private function respond(
        Request $request,
        int $responseRequestType = HttpKernelInterface::MAIN_REQUEST
    ): Response {
        $subscriber = $this->createSubscriber();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $requestEvent = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($requestEvent);

        $response = $requestEvent->getResponse() ?? new Response('page');
        $response->headers->set('Cache-Control', 'public, s-maxage=600');
        $event = new ResponseEvent($kernel, $request, $responseRequestType, $response);
        $subscriber->onKernelResponse($event);

        return $event->getResponse();
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function createBypassingRequest(
        string $uri,
        array $server,
        array $headers,
        array $cookies
    ): Request {
        $request = $this->createRequest($uri, [], $server, $cookies);
        $request->headers->add($headers);

        return $request;
    }

    private function handle(Request $request): RequestEvent
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $this->createSubscriber()->onKernelRequest($event);

        return $event;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, string> $server
     * @param array<string, string> $cookies
     */
    private function createRequest(
        string $uri,
        array $attributes = [],
        array $server = [],
        array $cookies = []
    ): Request {
        $request = Request::create($uri, 'GET', [], $cookies, [], $server);
        $request->attributes->add($attributes);
        $request->attributes->set('siteaccess', new SiteAccess('site'));

        return $request;
    }

    private function createSubscriber(): MaintenanceModeSubscriber
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('findActiveFlag')->willReturn($this->flag);

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            fn (string $name) => $this->config[$name]
        );

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        $ioConfigProvider = $this->createStub(IOConfigProvider::class);
        $ioConfigProvider->method('getUrlPrefix')->willReturn('var/site/storage');

        $webRenderer = $this->createStub(ResponseRendererInterface::class);
        $webRenderer->method('render')->willReturnCallback(
            static function (
                Request $request,
                ResponseParameters $parameters
            ): Response {
                return new Response(
                    'web page for ' . $parameters->getSiteAccessName() . ' using ' . $parameters->getTemplate()
                        . ($parameters->getUntil() !== null ? ' until ' . $parameters->getUntil()->format(DATE_ATOM) : ''),
                    $parameters->getStatusCode(),
                    ['Content-Type' => 'text/html']
                );
            }
        );

        return new MaintenanceModeSubscriber(
            $service,
            $configResolver,
            new RequestTypeResolver(),
            $this->tokenManager,
            $clock,
            [
                RequestTypeResolver::TYPE_WEB => $webRenderer,
                RequestTypeResolver::TYPE_REST => new RestResponseRenderer(),
                RequestTypeResolver::TYPE_GRAPHQL => new GraphQlResponseRenderer(),
            ],
            $ioConfigProvider,
            '/_fragment',
            $this->debug
        );
    }
}
