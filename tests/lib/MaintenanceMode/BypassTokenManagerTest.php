<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\MaintenanceMode\BypassTokenManager
 */
final class BypassTokenManagerTest extends TestCase
{
    public function testTokenIsHashedAndVerified(): void
    {
        $manager = new BypassTokenManager('secret');
        $hash = $manager->hashToken('open-sesame');

        self::assertNotSame('open-sesame', $hash);
        self::assertTrue($manager->isTokenValid('open-sesame', $hash));
        self::assertFalse($manager->isTokenValid('wrong', $hash));
    }

    public function testHashesDoNotUseTheApplicationSecretAsKey(): void
    {
        $manager = new BypassTokenManager('secret');
        $hash = $manager->hashToken('open-sesame');

        self::assertNotSame(hash_hmac('sha256', 'open-sesame', 'secret'), $hash);
        self::assertNotSame(hash_hmac('sha256', $hash, 'secret'), $manager->createCookieValue($hash));
    }

    public function testTokenHashIsNotAValidCookie(): void
    {
        $manager = new BypassTokenManager('secret');
        $hash = $manager->hashToken('open-sesame');

        self::assertFalse($manager->isCookieValid($manager->hashToken($hash), $hash));
    }

    public function testHashDependsOnTheApplicationSecret(): void
    {
        $hash = (new BypassTokenManager('secret'))->hashToken('open-sesame');

        self::assertFalse((new BypassTokenManager('other'))->isTokenValid('open-sesame', $hash));
    }

    /**
     * @dataProvider provideMissingValues
     */
    public function testTokenIsInvalidWithoutHashOrToken(
        string $token,
        ?string $hash
    ): void {
        self::assertFalse((new BypassTokenManager('secret'))->isTokenValid($token, $hash));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public function provideMissingValues(): iterable
    {
        yield 'no hash' => ['token', null];
        yield 'empty hash' => ['token', ''];
        yield 'empty token' => ['', 'hash'];
    }

    public function testCookieIsValidForTheSameHashAndSecret(): void
    {
        $manager = new BypassTokenManager('secret');

        self::assertTrue($manager->isCookieValid($manager->createCookieValue('hash'), 'hash'));
    }

    /**
     * @dataProvider provideInvalidCookies
     */
    public function testCookieIsInvalid(
        string $cookieSecret,
        string $cookieHash,
        ?string $cookieValue,
        ?string $currentHash
    ): void {
        $issuer = new BypassTokenManager($cookieSecret);
        $value = $cookieValue ?? $issuer->createCookieValue($cookieHash);

        self::assertFalse((new BypassTokenManager('secret'))->isCookieValid($value, $currentHash));
    }

    /**
     * @return iterable<string, array{string, string, string|null, string|null}>
     */
    public function provideInvalidCookies(): iterable
    {
        yield 'signed with another application secret' => ['other', 'hash', null, 'hash'];
        yield 'token was replaced since' => ['secret', 'old-hash', null, 'new-hash'];
        yield 'tampered value' => ['secret', 'hash', 'tampered', 'hash'];
        yield 'empty value' => ['secret', 'hash', '', 'hash'];
        yield 'no stored hash' => ['secret', 'hash', null, null];
    }
}
