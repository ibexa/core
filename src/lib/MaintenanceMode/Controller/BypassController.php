<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Controller;

use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sets the signed bypass cookie when visited with a valid token, e.g. /_maintenance/<token>.
 *
 * @internal
 */
final class BypassController
{
    private MaintenanceModeServiceInterface $maintenanceModeService;

    private BypassTokenManager $bypassTokenManager;

    public function __construct(
        MaintenanceModeServiceInterface $maintenanceModeService,
        BypassTokenManager $bypassTokenManager
    ) {
        $this->maintenanceModeService = $maintenanceModeService;
        $this->bypassTokenManager = $bypassTokenManager;
    }

    /**
     * GET is intended: this is a link the user opens, the token in the URL is the credential,
     * and the only effect is setting the bypass cookie.
     */
    public function __invoke(
        Request $request,
        string $token
    ): RedirectResponse {
        $flag = $this->maintenanceModeService->findFlag();
        $hash = $flag !== null ? $flag->getSecretHash() : null;

        if ($hash === null || !$this->bypassTokenManager->isTokenValid($token, $hash)) {
            throw new NotFoundHttpException();
        }

        // Relative on purpose: the target never depends on the Host header.
        $response = new RedirectResponse($request->getBaseUrl() . $this->getSiteAccessPrefix($request) . '/');
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->setCookie(
            Cookie::create(
                BypassTokenManager::COOKIE_NAME,
                $this->bypassTokenManager->createCookieValue($hash),
                0,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                Cookie::SAMESITE_LAX
            )
        );

        return $response;
    }

    /**
     * The part of the path before the matched route, i.e. the URI-matched SiteAccess prefix (e.g. "/site_de").
     */
    private function getSiteAccessPrefix(Request $request): string
    {
        $pathInfo = $request->getPathInfo();
        $semantic = $request->attributes->get('semanticPathinfo');

        if (!is_string($semantic) || $semantic === '' || $semantic === $pathInfo) {
            return '';
        }

        $prefixLength = strlen($pathInfo) - strlen($semantic);
        if ($prefixLength <= 0 || substr($pathInfo, $prefixLength) !== $semantic) {
            return '';
        }

        return substr($pathInfo, 0, $prefixLength);
    }
}
