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
use Ibexa\Tests\Integration\Core\TestKernel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the maintenance mode subscriber from the booted test kernel, with its real collaborators
 * (service, storages, renderers, configuration) and a lock file in the temp directory.
 *
 * @covers \Ibexa\Bundle\Core\EventSubscriber\MaintenanceModeSubscriber
 */
final class MaintenanceModeSubscriberKernelTest extends IbexaKernelTestCase
{
    private const TOKEN = 'open-sesame';

    private string $lockFile;

    protected function setUp(): void
    {
        $this->getIbexaTestCore();

        $this->lockFile = TestKernel::getMaintenanceModeLockFile();
        $this->removeLockFile();
    }

    protected function tearDown(): void
    {
        $this->removeLockFile();
        // Clears the Setting state and the cached absent marker, whatever the test left behind.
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
        $this->writeLockFile(['targets' => '*']);

        $response = $this->handle($this->createRequest($uri, $attributes));

        self::assertNotNull($response);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('3600', $response->headers->get('Retry-After'));
    }

    /**
     * Through the real kernel.request listeners: the SiteAccess is matched before, routing has not run after.
     */
    public function testAnswersThroughTheKernelRequestListenersBeforeRouting(): void
    {
        $this->writeLockFile(['targets' => '*']);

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
        $this->writeLockFile(['targets' => '*']);

        $response = $this->respond($this->createRequest('/products'));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function testDefaultStorageAnswersOnlyWhileEnabled(): void
    {
        // The first read caches that no setting exists, enabling has to invalidate that.
        $before = $this->createRequest('/products');
        self::assertNull($this->handle($before));

        $service = $this->getMaintenanceModeService();
        $service->enable(new MaintenanceModeOptions());

        $during = $this->createRequest('/products');
        $response = $this->handle($during);
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());

        $service->disable();

        $after = $this->createRequest('/products');
        self::assertNull($this->handle($after));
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

    public function testEndDateIsNotShownByDefault(): void
    {
        $until = (new DateTimeImmutable('+2 hours'))->format(DATE_ATOM);
        $this->writeLockFile(['targets' => '*', 'until' => $until]);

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
        $this->writeLockFile(['targets' => '*', 'secret_hash' => $this->hashToken()]);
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
        $this->writeLockFile(['targets' => '*', 'secret_hash' => $this->hashToken()]);
        $request = $this->createRequest('/products');
        $request->headers->set(BypassTokenManager::HEADER_NAME, self::TOKEN);

        $response = $this->respond($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    /**
     * @dataProvider provideRequestsLetThrough
     *
     * @param array<string, mixed>|string $lockFile JSON contents, or raw contents when a string
     */
    public function testRequestIsLetThrough(
        $lockFile,
        string $uri,
        bool $withBypassCookie
    ): void {
        $hash = $this->hashToken();
        if (is_string($lockFile)) {
            file_put_contents($this->lockFile, $lockFile);
        } else {
            $this->writeLockFile($lockFile + ['secret_hash' => $hash]);
        }

        $request = $this->createRequest($uri);
        if ($withBypassCookie) {
            $request->cookies->set(BypassTokenManager::COOKIE_NAME, $this->getTokenManager()->createCookieValue($hash));
        }

        self::assertNull($this->handle($request));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string, bool}>
     */
    public function provideRequestsLetThrough(): iterable
    {
        yield 'valid bypass cookie' => [['targets' => '*'], '/products', true];
        yield 'excluded path' => [['targets' => '*'], '/_maintenance/' . self::TOKEN, false];
        yield 'expired maintenance' => [['targets' => '*', 'until' => (new DateTimeImmutable('-1 hour'))->format(DATE_ATOM)], '/products', false];
        yield 'other siteaccess' => [['targets' => ['admin']], '/products', false];
        yield 'broken storage fails open' => ['{not json', '/products', false];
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

    private function getMaintenanceModeService(): MaintenanceModeServiceInterface
    {
        return $this->getIbexaTestCore()->getServiceByClassName(MaintenanceModeServiceInterface::class);
    }

    /**
     * @param array<string, mixed> $contents
     */
    private function writeLockFile(array $contents): void
    {
        file_put_contents($this->lockFile, json_encode($contents, JSON_THROW_ON_ERROR));
    }

    private function removeLockFile(): void
    {
        if (is_file($this->lockFile)) {
            unlink($this->lockFile);
        }
    }

    private function getTokenManager(): BypassTokenManager
    {
        return $this->getIbexaTestCore()->getServiceByClassName(BypassTokenManager::class);
    }

    private function hashToken(): string
    {
        return $this->getTokenManager()->hashToken(self::TOKEN);
    }
}
