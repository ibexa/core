<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\Security\Impersonation\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Http\Firewall\SwitchUserListener;

/**
 * Redirects an impersonation exit request made while not impersonating to the same URL without the exit parameter.
 */
final readonly class StaleImpersonationExitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 2],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof AuthenticationCredentialsNotFoundException) {
            return;
        }

        $request = $event->getRequest();
        $parameter = $this->security->getFirewallConfig($request)?->getSwitchUser()['parameter'] ?? null;
        if ($parameter === null || $request->query->get($parameter) !== SwitchUserListener::EXIT_VALUE) {
            return;
        }

        $event->setResponse($this->redirectWithoutParameter($request, $parameter));
    }

    private function redirectWithoutParameter(
        Request $request,
        string $parameter
    ): RedirectResponse {
        $request->query->remove($parameter);
        $request->server->set('QUERY_STRING', http_build_query($request->query->all(), '', '&'));

        return new RedirectResponse($request->getUri());
    }
}
