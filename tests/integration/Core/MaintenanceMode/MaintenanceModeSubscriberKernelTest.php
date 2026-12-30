<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Bundle\Core\EventSubscriber\MaintenanceModeSubscriber;
use Ibexa\Contracts\Test\Core\IbexaKernelTestCase;
use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the maintenance mode subscriber from the booted test kernel, with its real collaborators
 * (service, Setting storage and its cache, renderers, configuration).
 *
 * @covers \Ibexa\Bundle\Core\EventSubscriber\MaintenanceModeSubscriber
 */
final class MaintenanceModeSubscriberKernelTest extends IbexaKernelTestCase
{
    private const TOKEN = 'open-sesame-please';

    protected function setUp(): void
    {
        $this->getIbexaTestCore();
        $this->getMaintenanceModeService()->disable();
    }

    protected function tearDown(): void
    {
        // Clears the Setting, its cached copy and the "absent" marker, whatever the test left behind.
        $this->getMaintenanceModeService()->disable();

        parent::tearDown();
    }

    /**
     * @dataProvider provideRequestTypes
     *
     * @param array<string, mixed> $attributes
     */
    public function testActiveMaintenanceAnswersWithServiceUnavailable(
        string $uri,
        array $attributes
    ): void {
        $this->enable();

        $response = $this->handle($this->createRequest($uri, $attributes));

        self::assertNotNull($response);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('3600', $response->headers->get('Retry-After'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public function provideRequestTypes(): iterable
    {
        yield 'web' => ['/products', []];
        yield 'rest' => ['/api/ibexa/v2/content/objects/1', ['is_rest_request' => true]];
        yield 'rest by path only' => ['/api/ibexa/v3/products', []];
        yield 'graphql' => ['/graphql', []];
    }

    /**
     * Through the real kernel.request listeners: the SiteAccess is matched before, routing has not run after.
     */
    public function testAnswersThroughTheKernelRequestListenersBeforeRouting(): void
    {
        $this->enable();

        $request = Request::create('/products');
        $event = new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->getIbexaTestCore()
            ->getServiceByClassName(EventDispatcherInterface::class, 'event_dispatcher')
            ->dispatch($event, KernelEvents::REQUEST);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertInstanceOf(SiteAccess::class, $request->attributes->get('siteaccess'));
        self::assertFalse($request->attributes->has('_route'));
    }

    public function testMaintenanceResponseIsNotStoredBySharedCaches(): void
    {
        $this->enable();

        $response = $this->respond($this->createRequest('/products'));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    /**
     * The first read caches that no setting exists; enabling has to win over that at once, and disabling too.
     */
    public function testAnswersOnlyWhileEnabled(): void
    {
        self::assertNull($this->handle($this->createRequest('/products')));

        $this->enable();
        $response = $this->handle($this->createRequest('/products'));
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());

        $this->getMaintenanceModeService()->disable();
        self::assertNull($this->handle($this->createRequest('/products')));
    }

    public function testEndDateIsNotShownByDefault(): void
    {
        $this->enable(new MaintenanceModeOptions(null, null, new DateTimeImmutable('+2 hours')));

        $response = $this->handle($this->createRequest('/products'));

        self::assertNotNull($response);
        self::assertSame('3600', $response->headers->get('Retry-After'));
        self::assertStringContainsString('We will be back soon', (string)$response->getContent());
        self::assertStringNotContainsString('Expected back by', (string)$response->getContent());
    }

    /**
     * @dataProvider provideBypassHeaders
     */
    public function testBypassHeaderLetsOnlyTheValidTokenThrough(
        string $token,
        bool $expectLetThrough
    ): void {
        $this->enable(new MaintenanceModeOptions(null, null, null, self::TOKEN));
        $request = $this->createRequest('/products');
        $request->headers->set(BypassTokenManager::HEADER_NAME, $token);

        self::assertSame($expectLetThrough, $this->handle($request) === null);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public function provideBypassHeaders(): iterable
    {
        yield 'valid token' => [self::TOKEN, true];
        yield 'invalid token' => ['guess', false];
    }

    public function testBypassedResponseIsNotStoredBySharedCaches(): void
    {
        $this->enable(new MaintenanceModeOptions(null, null, null, self::TOKEN));
        $request = $this->createRequest('/products');
        $request->headers->set(BypassTokenManager::HEADER_NAME, self::TOKEN);

        $response = $this->respond($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    /**
     * @dataProvider provideRequestsLetThrough
     */
    public function testRequestIsLetThrough(
        MaintenanceModeOptions $options,
        string $uri,
        bool $withBypassCookie
    ): void {
        $this->enable($options);

        $request = $this->createRequest($uri);
        if ($withBypassCookie) {
            $hash = $this->getTokenManager()->hashToken(self::TOKEN);
            $request->cookies->set($this->getTokenManager()->getCookieName($hash), $this->getTokenManager()->createCookieValue($hash));
        }

        self::assertNull($this->handle($request));
    }

    /**
     * @return iterable<string, array{MaintenanceModeOptions, string, bool}>
     */
    public function provideRequestsLetThrough(): iterable
    {
        yield 'valid bypass cookie' => [new MaintenanceModeOptions(null, null, null, self::TOKEN), '/products', true];
        yield 'excluded path' => [new MaintenanceModeOptions(null, null, null, self::TOKEN), '/_maintenance/' . self::TOKEN, false];
        yield 'scheduled maintenance' => [new MaintenanceModeOptions(null, new DateTimeImmutable('+1 day')), '/products', false];
        yield 'other SiteAccess' => [new MaintenanceModeOptions(['ger']), '/products', false];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createRequest(
        string $uri,
        array $attributes = []
    ): Request {
        $request = Request::create($uri);
        $request->attributes->add($attributes);
        $request->attributes->set('siteaccess', new SiteAccess('default'));

        return $request;
    }

    private function handle(Request $request): ?Response
    {
        $subscriber = $this->getIbexaTestCore()->getServiceByClassName(MaintenanceModeSubscriber::class);
        $event = new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $subscriber->onKernelRequest($event);

        return $event->getResponse();
    }

    /**
     * Runs the request, then its response through the subscriber, after a cache header listener
     * has made it cacheable: the maintenance response when there is one, else a page.
     */
    private function respond(Request $request): Response
    {
        $subscriber = $this->getIbexaTestCore()->getServiceByClassName(MaintenanceModeSubscriber::class);
        $requestEvent = new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($requestEvent);

        $response = $requestEvent->getResponse() ?? new Response('page');
        $response->headers->set('Cache-Control', 'public, s-maxage=600');
        $event = new ResponseEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $subscriber->onKernelResponse($event);

        return $event->getResponse();
    }

    private function enable(?MaintenanceModeOptions $options = null): void
    {
        $this->getMaintenanceModeService()->enable($options ?? new MaintenanceModeOptions());
    }

    private function getMaintenanceModeService(): MaintenanceModeServiceInterface
    {
        return $this->getIbexaTestCore()->getServiceByClassName(MaintenanceModeServiceInterface::class);
    }

    private function getTokenManager(): BypassTokenManager
    {
        return $this->getIbexaTestCore()->getServiceByClassName(BypassTokenManager::class);
    }
}
