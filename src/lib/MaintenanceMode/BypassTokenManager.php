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

    private const TOKEN_KEY_LABEL = 'ibexa-maintenance-mode-token';
    private const COOKIE_KEY_LABEL = 'ibexa-maintenance-mode-cookie';

    private string $tokenKey;

    private string $cookieKey;

    /**
     * Separate keys are derived from the application secret, so the hashes made here never match a value
     * signed with kernel.secret elsewhere (e.g. UriSigner), and a token hash is never a valid cookie.
     *
     * @param string $secret application secret (kernel.secret)
     */
    public function __construct(string $secret)
    {
        $this->tokenKey = hash_hmac('sha256', self::TOKEN_KEY_LABEL, $secret);
        $this->cookieKey = hash_hmac('sha256', self::COOKIE_KEY_LABEL, $secret);
    }

    /**
     * Keyed hash (HMAC-SHA256 with a key derived from the application secret). A slow hash such as bcrypt is
     * deliberately not used: it would run on every request carrying the bypass header, which is slow and a cheap
     * way to burn CPU.
     */
    public function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, $this->tokenKey);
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
        return hash_hmac('sha256', $hash, $this->cookieKey);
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
