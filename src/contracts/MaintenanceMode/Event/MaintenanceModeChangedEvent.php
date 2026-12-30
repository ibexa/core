<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\MaintenanceMode\Event;

use Ibexa\Contracts\Core\MaintenanceMode\MaintenanceWindow;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after the stored maintenance of the current repository has changed: enabled, replaced, narrowed to
 * fewer targets or removed. Not dispatched when disabling changed nothing.
 *
 * It is dispatched when maintenance is stored, not when it starts or ends: with a future "from" it is not active yet,
 * and no event is dispatched when the window starts or ends.
 *
 * Enabling replaces whatever was stored, so compare both windows to tell what changed: e.g. enabling maintenance for
 * "site" while "admin" was in maintenance takes "admin" out of it.
 */
final class MaintenanceModeChangedEvent extends Event
{
    private ?MaintenanceWindow $previous;

    private ?MaintenanceWindow $current;

    private bool $purge;

    public function __construct(
        ?MaintenanceWindow $previous,
        ?MaintenanceWindow $current,
        bool $purge
    ) {
        $this->previous = $previous;
        $this->current = $current;
        $this->purge = $purge;
    }

    /**
     * The window stored before this change, null when nothing was stored or it could not be read.
     */
    public function getPrevious(): ?MaintenanceWindow
    {
        return $this->previous;
    }

    /**
     * The window stored after this change, null when maintenance was removed entirely.
     */
    public function getCurrent(): ?MaintenanceWindow
    {
        return $this->current;
    }

    /**
     * Whether the HTTP cache should be purged because of this change. Only enabling can ask for it.
     */
    public function shouldPurge(): bool
    {
        return $this->purge;
    }
}
