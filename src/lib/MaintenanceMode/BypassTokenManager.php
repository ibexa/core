<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

/**
 * Hashes (HMAC-SHA256) and verifies the bypass token, and signs the bypass cookie. Only the token hash is ever stored.
 *
 * @internal
 */
final class BypassTokenManager
{
    public const COOKIE_NAME = 'ibexa-maintenance-bypass';
    public const HEADER_NAME = 'X-Ibexa-Maintenance-Bypass';

    private string $secret;

    /**
     * @param string $secret application secret (kernel.secret) used to sign the cookie
     */
    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    /**
     * Keyed hash (HMAC-SHA256 with the application secret). A slow hash such as bcrypt is deliberately not used:
     * it would run on every request carrying the bypass header, which is slow and a cheap way to burn CPU.
     */
    public function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, $this->secret);
    }

    public function isTokenValid(
        string $token,
        ?string $hash
    ): bool {
        if ($hash === null || $hash === '' || $token === '') {
            return false;
        }

        return hash_equals($this->hashToken($token), $hash);
    }

    /**
     * The cookie is bound to the stored hash, so re-enabling with another secret invalidates old cookies.
     */
    public function createCookieValue(string $hash): string
    {
        return hash_hmac('sha256', $hash, $this->secret);
    }

    public function isCookieValid(
        ?string $cookieValue,
        ?string $hash
    ): bool {
        if ($cookieValue === null || $cookieValue === '' || $hash === null || $hash === '') {
            return false;
        }

        return hash_equals($this->createCookieValue($hash), $cookieValue);
    }
}
