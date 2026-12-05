<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\Security\Authorization\Voter;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Security\Impersonation\ImpersonationAttribute;
use Ibexa\Contracts\Core\Security\Impersonation\ImpersonationTargetCheckerInterface;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Security\ReferenceUserInterface;
use Ibexa\Core\MVC\Symfony\Security\UserInterface as IbexaUserInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides whether the current user may impersonate the subject user.
 *
 * @extends Voter<string, User|IbexaUserInterface>
 */
final class ImpersonationVoter extends Voter
{
    public const string POLICY_MODULE = 'user';

    public const string POLICY_FUNCTION_IMPERSONATE = 'impersonate';

    public const string POLICY_FUNCTION_IMPERSONATE_PRIVILEGED = 'impersonate_privileged';

    /**
     * @param iterable<ImpersonationTargetCheckerInterface> $targetCheckers
     */
    public function __construct(
        private readonly PermissionResolver $permissionResolver,
        private readonly ConfigResolverInterface $configResolver,
        private readonly iterable $targetCheckers,
    ) {}

    protected function supports(
        string $attribute,
        mixed $subject
    ): bool {
        return $attribute === ImpersonationAttribute::IMPERSONATE
            && ($subject instanceof User || $subject instanceof IbexaUserInterface);
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        $impersonator = $token->getUser();
        if (!$impersonator instanceof ReferenceUserInterface) {
            $vote?->addReason('Only repository users can impersonate.');

            return false;
        }

        $impersonatorId = $impersonator->getAPIUserReference()->getUserId();
        if ($this->permissionResolver->getCurrentUserReference()->getUserId() !== $impersonatorId) {
            $vote?->addReason('The repository user is not the one holding the token.');

            return false;
        }

        $target = $subject instanceof IbexaUserInterface ? $subject->getAPIUser() : $subject;

        $denialReason = $this->getDenialReason($impersonatorId, $target);
        if ($denialReason !== null) {
            $vote?->addReason($denialReason);

            return false;
        }

        return true;
    }

    private function getDenialReason(
        int $impersonatorId,
        User $target
    ): ?string {
        if ($target->getUserId() === $impersonatorId) {
            return 'Users cannot impersonate themselves.';
        }

        if ($target->getUserId() === (int) $this->configResolver->getParameter('anonymous_user_id')) {
            return 'The anonymous user cannot be impersonated.';
        }

        if (!$target->enabled) {
            return 'Disabled users cannot be impersonated.';
        }

        if (!$this->permissionResolver->canUser(
            self::POLICY_MODULE,
            self::POLICY_FUNCTION_IMPERSONATE,
            $target,
        )) {
            return 'Not allowed to impersonate this user.';
        }

        foreach ($this->targetCheckers as $targetChecker) {
            if (!$targetChecker->isImpersonable($target)) {
                return 'This user cannot be impersonated.';
            }
        }

        if ($this->canImpersonate($target) && !$this->permissionResolver->canUser(
            self::POLICY_MODULE,
            self::POLICY_FUNCTION_IMPERSONATE_PRIVILEGED,
            $target,
        )) {
            return 'Users who can impersonate can only be impersonated with the privileged policy.';
        }

        return null;
    }

    private function canImpersonate(User $user): bool
    {
        return $this->permissionResolver->hasAccess(
            self::POLICY_MODULE,
            self::POLICY_FUNCTION_IMPERSONATE,
            $user,
        ) !== false;
    }
}
