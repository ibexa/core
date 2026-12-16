<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

/**
 * Evaluated state of the stored maintenance flag.
 *
 * @internal
 */
final class MaintenanceModeStatus
{
    public const STATE_INACTIVE = 'inactive';

    private ?MaintenanceModeFlag $flag;

    private string $state;

    public function __construct(
        ?MaintenanceModeFlag $flag,
        string $state
    ) {
        $this->flag = $flag;
        $this->state = $state;
    }

    public function getFlag(): ?MaintenanceModeFlag
    {
        return $this->flag;
    }

    /**
     * One of MaintenanceModeStatus::STATE_INACTIVE and MaintenanceModeFlag::STATE_* constants.
     */
    public function getState(): string
    {
        return $this->state;
    }

    public function isActive(): bool
    {
        return $this->state === MaintenanceModeFlag::STATE_ACTIVE;
    }
}
