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
    private ?MaintenanceModeFlag $flag;

    private string $state;

    private ?string $error;

    /**
     * @param string $state one of the MaintenanceModeState constants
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
     * One of the MaintenanceModeState constants.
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
        return $this->state === MaintenanceModeState::ACTIVE;
    }
}
