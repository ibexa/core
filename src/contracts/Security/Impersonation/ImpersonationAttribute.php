<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\Security\Impersonation;

final class ImpersonationAttribute
{
    /**
     * Granted when the current user may impersonate the subject user; meant for the firewall's `switch_user.role`.
     */
    public const string IMPERSONATE = 'IBEXA_USER_IMPERSONATE';
}
