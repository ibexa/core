<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\Security\Impersonation\EventSubscriber;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\MVC\Symfony\Security\UserInterface as IbexaUserInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * Points the repository at the user acting after a switch, and gives the session a new ID.
 */
final readonly class SwitchUserSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private PermissionResolver $permissionResolver,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            SecurityEvents::SWITCH_USER => ['onSwitchUser', -10],
        ];
    }

    public function onSwitchUser(SwitchUserEvent $event): void
    {
        $targetUser = $event->getTargetUser();
        if ($targetUser instanceof IbexaUserInterface) {
            $this->permissionResolver->setCurrentUserReference($targetUser->getAPIUser());
        }

        $request = $event->getRequest();
        if ($request->hasSession()) {
            $request->getSession()->migrate();
        }
    }
}
