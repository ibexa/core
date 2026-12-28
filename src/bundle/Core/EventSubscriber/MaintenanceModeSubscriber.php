<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventSubscriber;

use DateTimeImmutable;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\PathHelper;
use Ibexa\Core\MaintenanceMode\RequestTypeResolver;
use Ibexa\Core\MaintenanceMode\Response\ResponseParameters;
use Ibexa\Core\MaintenanceMode\Response\ResponseRendererInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers requests with a maintenance response while maintenance mode is active for the matched SiteAccess.
 *
 * Runs right after the SiteAccess has been matched (priority 45) and before routing (priority 32).
 *
 * @internal
 */
final class MaintenanceModeSubscriber implements EventSubscriberInterface
{
    public const PRIORITY = 44;

    /**
     * Below the response listeners that set cache headers (FOSHttpCache, Ibexa HttpCache: 10; Vary cleanup: -100).
     */
    private const RESPONSE_PRIORITY = -200;

    private const NO_STORE_ATTRIBUTE = '_ibexa_maintenance_no_store';

    /**
     * Anchored at both ends, so a URL alias such as "/_wdtfoo" or "/_maintenance/a/b" stays in maintenance.
     * The last two are requested by Varnish itself (user context hash and invalidate token), which aborts on a 5xx.
     */
    private const BUILT_IN_EXCLUDED_PATHS = [
        '^/_(profiler|wdt)(/|$)',
        '^/_maintenance/[^/]+$',
        '^/_fos_user_context_hash$',
        '^/_ibexa_http_invalidatetoken$',
    ];

    private MaintenanceModeServiceInterface $maintenanceModeService;

    private ConfigResolverInterface $configResolver;

    private RequestTypeResolver $requestTypeResolver;

    private BypassTokenManager $bypassTokenManager;

    private ClockInterface $clock;

    /** @var array<string, ResponseRendererInterface> indexed by RequestTypeResolver::TYPE_* */
    private array $renderers;

    /**
     * @param array<string, ResponseRendererInterface> $renderers indexed by RequestTypeResolver::TYPE_*
     */
    public function __construct(
        MaintenanceModeServiceInterface $maintenanceModeService,
        ConfigResolverInterface $configResolver,
        RequestTypeResolver $requestTypeResolver,
        BypassTokenManager $bypassTokenManager,
        ClockInterface $clock,
        array $renderers
    ) {
        $this->maintenanceModeService = $maintenanceModeService;
        $this->configResolver = $configResolver;
        $this->requestTypeResolver = $requestTypeResolver;
        $this->bypassTokenManager = $bypassTokenManager;
        $this->clock = $clock;
        $this->renderers = $renderers;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onKernelRequest', self::PRIORITY]],
            KernelEvents::RESPONSE => [['onKernelResponse', self::RESPONSE_PRIORITY]],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $siteAccess = $request->attributes->get('siteaccess');
        if (!$siteAccess instanceof SiteAccess) {
            return;
        }

        $scope = $siteAccess->name;

        if (PathHelper::matchesAny($request, self::BUILT_IN_EXCLUDED_PATHS)
            || PathHelper::matchesAny($request, $this->getParameter('excluded_paths', $scope))
        ) {
            return;
        }

        $flag = $this->maintenanceModeService->findActiveFlag($siteAccess);
        if ($flag === null) {
            return;
        }

        if ($this->isBypassed($request, $flag, $this->getParameter('allowed_ips', $scope))) {
            $request->attributes->set(self::NO_STORE_ATTRIBUTE, true);

            return;
        }

        $type = $this->requestTypeResolver->resolve(
            $request,
            (string)$this->getParameter('rest_path_pattern', $scope),
            (string)$this->getParameter('graphql_path_pattern', $scope)
        );
        if (($type === RequestTypeResolver::TYPE_REST && !$this->getParameter('block_rest', $scope))
            || ($type === RequestTypeResolver::TYPE_GRAPHQL && !$this->getParameter('block_graphql', $scope))
        ) {
            return;
        }

        $until = $this->getParameter('show_end_date', $scope) ? $flag->getUntil() : null;
        $retryAfter = $this->getRetryAfter($until, (int)$this->getParameter('retry_after', $scope));
        $response = $this->renderers[$type]->render(
            $request,
            new ResponseParameters(
                (int)$this->getParameter('response_code', $scope),
                $retryAfter,
                $until,
                $scope,
                (string)$this->getParameter('template', $scope)
            )
        );
        $response->headers->set('Retry-After', (string)$retryAfter);
        $request->attributes->set(self::NO_STORE_ATTRIBUTE, true);

        $event->setResponse($response);
    }

    /**
     * Keeps a shared cache from storing the maintenance response, or a page that was only served because of the bypass.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $event->getRequest()->attributes->get(self::NO_STORE_ATTRIBUTE) !== true) {
            return;
        }

        $event->getResponse()->headers->set('Cache-Control', 'no-store');
    }

    /**
     * @param string[] $allowedIps
     */
    private function isBypassed(
        Request $request,
        MaintenanceModeFlag $flag,
        array $allowedIps
    ): bool {
        $clientIp = $request->getClientIp();
        if ($clientIp !== null && $allowedIps !== [] && IpUtils::checkIp($clientIp, $allowedIps)) {
            return true;
        }

        $hash = $flag->getSecretHash();
        if ($hash === null) {
            return false;
        }

        $token = $request->headers->get(BypassTokenManager::HEADER_NAME);
        if (is_string($token) && $this->bypassTokenManager->isTokenValid($token, $hash)) {
            return true;
        }

        $cookie = $request->cookies->get(BypassTokenManager::COOKIE_NAME);

        return is_string($cookie) && $this->bypassTokenManager->isCookieValid($cookie, $hash);
    }

    private function getRetryAfter(
        ?DateTimeImmutable $until,
        int $default
    ): int {
        if ($until === null) {
            return $default;
        }

        return max(0, $until->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * @return mixed
     */
    private function getParameter(
        string $name,
        string $scope
    ) {
        return $this->configResolver->getParameter('maintenance_mode.' . $name, null, $scope);
    }
}
