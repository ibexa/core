<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\MaintenanceMode\Event;

use DateTimeImmutable;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after maintenance mode has been enabled.
 */
final class MaintenanceModeEnabledEvent extends Event
{
    /** @var string[]|null */
    private ?array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private bool $purge;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all SiteAccesses
     */
    public function __construct(
        ?array $targets,
        ?DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        bool $purge
    ) {
        $this->targets = $targets;
        $this->from = $from;
        $this->until = $until;
        $this->purge = $purge;
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    public function getTargets(): ?array
    {
        return $this->targets;
    }

    public function getFrom(): ?DateTimeImmutable
    {
        return $this->from;
    }

    public function getUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }

    /**
     * Whether the HTTP cache should be purged because of this change.
     */
    public function shouldPurge(): bool
    {
        return $this->purge;
    }
}
