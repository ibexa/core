<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;

/**
 * Input for enabling maintenance mode.
 *
 * @internal
 */
final class MaintenanceModeOptions
{
    /** @var string[] */
    private array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private ?string $secret;

    private bool $useLockFile;

    private bool $purge;

    /**
     * @param string[] $targets SiteAccess and SiteAccess group names, an empty array means all SiteAccesses
     */
    public function __construct(
        array $targets = [],
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        ?string $secret = null,
        bool $useLockFile = false,
        bool $purge = false
    ) {
        $this->targets = $targets;
        $this->from = $from;
        $this->until = $until;
        $this->secret = $secret;
        $this->useLockFile = $useLockFile;
        $this->purge = $purge;
    }

    /**
     * @return string[]
     */
    public function getTargets(): array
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

    public function useLockFile(): bool
    {
        return $this->useLockFile;
    }

    public function shouldPurge(): bool
    {
        return $this->purge;
    }
}
