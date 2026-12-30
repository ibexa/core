<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\MaintenanceMode;

use DateTimeImmutable;

/**
 * Stored maintenance of one repository: which SiteAccesses, and within which time window.
 *
 * Stored is not the same as active: with a future "from" it has not started yet, and after "until" it has ended.
 */
final class MaintenanceWindow
{
    /** @var string[]|null */
    private ?array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all SiteAccesses
     */
    public function __construct(
        ?array $targets,
        ?DateTimeImmutable $from,
        ?DateTimeImmutable $until
    ) {
        $this->targets = $targets;
        $this->from = $from;
        $this->until = $until;
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    public function getTargets(): ?array
    {
        return $this->targets;
    }

    /**
     * Start of the window, null when it starts as soon as it is stored.
     */
    public function getFrom(): ?DateTimeImmutable
    {
        return $this->from;
    }

    /**
     * End of the window, null when it lasts until maintenance is disabled.
     */
    public function getUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }
}
