<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventSubscriber;

use DateTimeImmutable;
use Ibexa\Bundle\IO\EventListener\StreamFileListener;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\IO\IOConfigProvider;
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
use Symfony\Component\HttpFoundation\Response;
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
     * Anchored at both ends, so a URL alias such as "/_maintenance/a/b" stays in maintenance.
     * The last two are requested by Varnish itself (user context hash and invalidate token), which aborts on a 5xx.
     * The hash is computed from the repository, so with the database down cached pages get a 5xx from Varnish anyway.
     */
    private const BUILT_IN_EXCLUDED_PATHS = [
        '^/_maintenance/[^/]+$',
        '^/_fos_user_context_hash$',
        '^/_ibexa_http_invalidatetoken$',
    ];

    /**
     * Only in debug mode: in production these routes do not exist, and the request would reach the router.
     */
    private const DEBUG_EXCLUDED_PATHS = [
        '^/_(profiler|wdt)(/|$)',
    ];

    private MaintenanceModeServiceInterface $maintenanceModeService;

    private ConfigResolverInterface $configResolver;

    private RequestTypeResolver $requestTypeResolver;

    private BypassTokenManager $bypassTokenManager;

    private ClockInterface $clock;

    /** @var array<string, ResponseRendererInterface> indexed by RequestTypeResolver::TYPE_* */
    private array $renderers;

    private IOConfigProvider $ioConfigProvider;

    private string $fragmentPath;

    private bool $debug;

    /**
     * @param array<string, ResponseRendererInterface> $renderers indexed by RequestTypeResolver::TYPE_*
     * @param string $fragmentPath path of Symfony fragments (ESI, hinclude), `fragment.path`
     */
    public function __construct(
        MaintenanceModeServiceInterface $maintenanceModeService,
        ConfigResolverInterface $configResolver,
        RequestTypeResolver $requestTypeResolver,
        BypassTokenManager $bypassTokenManager,
        ClockInterface $clock,
        array $renderers,
        IOConfigProvider $ioConfigProvider,
        string $fragmentPath,
        bool $debug
    ) {
        $this->maintenanceModeService = $maintenanceModeService;
        $this->configResolver = $configResolver;
        $this->requestTypeResolver = $requestTypeResolver;
        $this->bypassTokenManager = $bypassTokenManager;
        $this->clock = $clock;
        $this->renderers = $renderers;
        $this->ioConfigProvider = $ioConfigProvider;
        $this->fragmentPath = $fragmentPath;
        $this->debug = $debug;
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
            || ($this->debug && PathHelper::matchesAny($request, self::DEBUG_EXCLUDED_PATHS))
            || PathHelper::matchesAny($request, $this->getParameter('excluded_paths', $scope))
            || $this->isIoFileRequest($request)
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

        if ($this->isFragmentRequest($request)) {
            // ESI and hinclude fragments are embedded into pages still served from a cache: an empty fragment leaves
            // the page intact, while the maintenance page would be nested into it, or would fail the page in AppCache.
            $request->attributes->set(self::NO_STORE_ATTRIBUTE, true);
            $event->setResponse(new Response(''));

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
     * An allowed IP, or the secret of the flag through the header or its cookie. A flag without a secret can only be
     * passed by IP.
     *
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

        $cookie = $request->cookies->get($this->bypassTokenManager->getCookieName($hash));

        return is_string($cookie) && $this->bypassTokenManager->isCookieValid($cookie, $hash);
    }

    /**
     * With or without the SiteAccess prefix, as the fragment URL can carry one.
     */
    private function isFragmentRequest(Request $request): bool
    {
        return in_array($this->fragmentPath, PathHelper::getPaths($request), true);
    }

    /**
     * Binary files of the repository (images, downloads) served by StreamFileListener, which runs right after this
     * subscriber on clustered (DFS) setups. They stay available, as on single-server setups, where the web server
     * serves them directly. Same matching as {@see StreamFileListener}.
     */
    private function isIoFileRequest(Request $request): bool
    {
        $urlPrefix = $this->ioConfigProvider->getUrlPrefix();
        if ($urlPrefix === '') {
            return false;
        }

        $uri = strpos($urlPrefix, '://') !== false
            ? $request->getSchemeAndHttpHost() . $request->getPathInfo()
            : $request->getPathInfo();

        return strpos(ltrim($uri, '/'), $urlPrefix) === 0;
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
