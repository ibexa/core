<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\MaintenanceMode\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after maintenance mode has been disabled in one storage (the lock file or the Setting service), entirely
 * or for some targets. Not dispatched when nothing changed.
 */
final class MaintenanceModeDisabledEvent extends Event
{
    /** @var string[]|null */
    private ?array $targets;

    private bool $stillActive;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names that were disabled, null means all
     * @param bool $stillActive whether maintenance is still active after this change, in the other storage or for
     *                          targets that were not disabled
     */
    public function __construct(
        ?array $targets,
        bool $stillActive
    ) {
        $this->targets = $targets;
        $this->stillActive = $stillActive;
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    public function getTargets(): ?array
    {
        return $this->targets;
    }

    /**
     * Whether some SiteAccess is still in maintenance after this change. A listener that acts on the end of
     * maintenance (e.g. warming up a cache) should do nothing while this is true.
     */
    public function isStillActive(): bool
    {
        return $this->stillActive;
    }
}
