<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Input for enabling maintenance mode.
 *
 * @internal
 */
final class MaintenanceModeOptions
{
    /** @var string[]|null */
    private ?array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private ?string $secret;

    private bool $purge;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all SiteAccesses
     *
     * @throws InvalidArgumentException when $targets is an empty list
     */
    public function __construct(
        ?array $targets = null,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        ?string $secret = null,
        bool $purge = false
    ) {
        if ($targets === []) {
            throw new InvalidArgumentException('Maintenance mode targets cannot be an empty list; use null for all SiteAccesses.');
        }

        $this->targets = $targets;
        $this->from = $from;
        $this->until = $until;
        $this->secret = $secret;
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

    public function getSecret(): ?string
    {
        return $this->secret;
    }

    public function shouldPurge(): bool
    {
        return $this->purge;
    }
}
