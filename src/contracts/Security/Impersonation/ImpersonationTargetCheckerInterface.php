<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\Security\Impersonation;

use Ibexa\Contracts\Core\Repository\Values\User\User;

/**
 * Rules out users that nobody may impersonate, whatever their policies.
 */
interface ImpersonationTargetCheckerInterface
{
    public const string TAG = 'ibexa.security.impersonation.target_checker';

    public function isImpersonable(User $user): bool;
}
