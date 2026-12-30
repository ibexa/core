<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

/**
 * Evaluated state of the stored maintenance flag of the current repository.
 *
 * @internal
 */
final class MaintenanceModeStatus
{
    public const STATE_INACTIVE = 'inactive';

    /**
     * The Setting could not be read (e.g. the database is down) and no cached copy exists: treated as no maintenance.
     */
    public const STATE_UNREADABLE = 'unreadable';

    private ?MaintenanceModeFlag $flag;

    private string $state;

    private ?string $error;

    /**
     * @param string $state one of the STATE_* constants of this class and of MaintenanceModeFlag
     */
    public function __construct(
        ?MaintenanceModeFlag $flag,
        string $state,
        ?string $error = null
    ) {
        $this->flag = $flag;
        $this->state = $state;
        $this->error = $error;
    }

    public function getFlag(): ?MaintenanceModeFlag
    {
        return $this->flag;
    }

    /**
     * One of the STATE_* constants of this class and of MaintenanceModeFlag.
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Why the Setting is unreadable, null otherwise.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    public function isActive(): bool
    {
        return $this->state === MaintenanceModeFlag::STATE_ACTIVE;
    }
}
