<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

/**
 * States of the maintenance mode, as MaintenanceModeStatus reports them. Kept in one class so that it can become a
 * string-backed enum with the same values once the minimum PHP version allows it.
 *
 * @internal
 */
final class MaintenanceModeState
{
    /** Stored and within its time window. */
    public const ACTIVE = 'active';

    /** Stored, but its "from" date is still ahead. */
    public const SCHEDULED = 'scheduled';

    /** Stored, but its "until" date has passed. */
    public const EXPIRED = 'expired';

    /** Nothing stored. */
    public const INACTIVE = 'inactive';

    /** The Setting could not be read (e.g. the database is down and it is not cached): treated as no maintenance. */
    public const UNREADABLE = 'unreadable';

    private function __construct() {}
}
