<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Controller;

use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\Controller\BypassController;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeState;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Controller\BypassController
 */
final class BypassControllerTest extends TestCase
{
    private BypassTokenManager $tokenManager;

    protected function setUp(): void
    {
        $this->tokenManager = new BypassTokenManager('app-secret');
    }

    public function testValidTokenSetsTheSignedCookie(): void
    {
        $hash = $this->tokenManager->hashToken('open-sesame');

        $response = $this->createController(new MaintenanceModeFlag(null, null, null, $hash))(
            Request::create('https://example.com/_maintenance/open-sesame'),
            'open-sesame'
        );

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        // The shipped VCL only keeps eZSESSID* and ibexa-* cookies.
        self::assertSame($this->tokenManager->getCookieName($hash), $cookies[0]->getName());
        self::assertStringStartsWith('ibexa-maintenance-bypass-', $cookies[0]->getName());
        self::assertTrue($this->tokenManager->isCookieValid($cookies[0]->getValue(), $hash));
        self::assertTrue($cookies[0]->isHttpOnly());
        self::assertTrue($cookies[0]->isSecure());
        self::assertSame('/', $response->getTargetUrl());
        self::assertStringContainsString('no-store', (string)$response->headers->get('Cache-Control'));
    }

    /**
     * @dataProvider provideRedirectCases
     *
     * @param array<string, mixed> $attributes
     */
    public function testRedirectKeepsTheSiteAccessPrefix(
        string $uri,
        array $attributes,
        string $expectedTarget
    ): void {
        $hash = $this->tokenManager->hashToken('open-sesame');
        $request = Request::create($uri, 'GET', [], [], [], ['SCRIPT_FILENAME' => '/var/www/public/index.php']);
        $request->attributes->add($attributes);

        $response = $this->createController(new MaintenanceModeFlag(null, null, null, $hash))($request, 'open-sesame');

        self::assertSame($expectedTarget, $response->getTargetUrl());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public function provideRedirectCases(): iterable
    {
        yield 'no prefix' => [
            'https://example.com/_maintenance/open-sesame',
            ['semanticPathinfo' => '/_maintenance/open-sesame'],
            '/',
        ];
        yield 'semantic path info not set' => [
            'https://example.com/_maintenance/open-sesame',
            [],
            '/',
        ];
        yield 'uri matched siteaccess prefix' => [
            'https://example.com/site_de/_maintenance/open-sesame',
            ['semanticPathinfo' => '/_maintenance/open-sesame'],
            '/site_de/',
        ];
        yield 'semantic path info is not a suffix' => [
            'https://example.com/site_de/_maintenance/open-sesame',
            ['semanticPathinfo' => '/other'],
            '/',
        ];
        yield 'forged host header is not reflected' => [
            'https://attacker.example/_maintenance/open-sesame',
            ['semanticPathinfo' => '/_maintenance/open-sesame'],
            '/',
        ];
    }

    public function testRedirectKeepsTheBaseUrl(): void
    {
        $hash = $this->tokenManager->hashToken('open-sesame');
        $request = Request::create(
            'https://example.com/subdir/index.php/site_de/_maintenance/open-sesame',
            'GET',
            [],
            [],
            [],
            [
                'SCRIPT_NAME' => '/subdir/index.php',
                'SCRIPT_FILENAME' => '/var/www/subdir/index.php',
                'PHP_SELF' => '/subdir/index.php',
            ]
        );
        $request->attributes->set('semanticPathinfo', '/_maintenance/open-sesame');

        $response = $this->createController(new MaintenanceModeFlag(null, null, null, $hash))($request, 'open-sesame');

        self::assertSame('/subdir/index.php', $request->getBaseUrl());
        self::assertSame('/subdir/index.php/site_de/', $response->getTargetUrl());
    }

    public function testAcceptsTheTokenOfAScheduledFlag(): void
    {
        $hash = $this->tokenManager->hashToken('open-sesame');

        $response = $this->createController(new MaintenanceModeFlag(['site'], null, null, $hash), MaintenanceModeState::SCHEDULED)(
            Request::create('/_maintenance/open-sesame'),
            'open-sesame'
        );

        self::assertCount(1, $response->headers->getCookies());
    }

    public function testEachSecretGetsItsOwnCookie(): void
    {
        self::assertNotSame(
            $this->tokenManager->getCookieName($this->tokenManager->hashToken('file-secret')),
            $this->tokenManager->getCookieName($this->tokenManager->hashToken('setting-secret'))
        );
    }

    /**
     * @dataProvider provideRejectedCases
     */
    public function testRejectsWrongTokenOrMissingSecret(
        ?MaintenanceModeFlag $flag,
        string $token,
        string $state
    ): void {
        $this->expectException(NotFoundHttpException::class);

        $this->createController($flag, $state)(Request::create('/_maintenance/' . $token), $token);
    }

    /**
     * @return iterable<string, array{MaintenanceModeFlag|null, string, string}>
     */
    public function provideRejectedCases(): iterable
    {
        $hash = (new BypassTokenManager('app-secret'))->hashToken('open-sesame');

        yield 'wrong token' => [new MaintenanceModeFlag(null, null, null, $hash), 'guess', MaintenanceModeState::ACTIVE];
        yield 'flag without secret' => [new MaintenanceModeFlag(), 'open-sesame', MaintenanceModeState::ACTIVE];
        yield 'expired flag' => [new MaintenanceModeFlag(null, null, null, $hash), 'open-sesame', MaintenanceModeState::EXPIRED];
        yield 'no flag at all' => [null, 'open-sesame', MaintenanceModeState::INACTIVE];
    }

    private function createController(
        ?MaintenanceModeFlag $flag,
        string $state = MaintenanceModeState::ACTIVE
    ): BypassController {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn(new MaintenanceModeStatus($flag, $state));

        return new BypassController($service, $this->tokenManager);
    }
}
