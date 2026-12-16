<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\MaintenanceMode\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after maintenance mode has been disabled, entirely or for some targets.
 */
final class MaintenanceModeDisabledEvent extends Event
{
    /** @var string[] */
    private array $targets;

    /**
     * @param string[] $targets SiteAccess and SiteAccess group names that were disabled, an empty array means all
     */
    public function __construct(array $targets)
    {
        $this->targets = $targets;
    }

    /**
     * @return string[]
     */
    public function getTargets(): array
    {
        return $this->targets;
    }
}
