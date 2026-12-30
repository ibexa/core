<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

/**
 * What {@see MaintenanceModeServiceInterface::enable()} did.
 *
 * @internal
 */
final class EnableResult
{
    private ?MaintenanceModeFlag $replaced;

    private bool $changed;

    public function __construct(
        ?MaintenanceModeFlag $replaced,
        bool $changed
    ) {
        $this->replaced = $replaced;
        $this->changed = $changed;
    }

    /**
     * The flag stored before, null when there was none or it could not be read.
     */
    public function getReplaced(): ?MaintenanceModeFlag
    {
        return $this->replaced;
    }

    /**
     * False when the same maintenance was already stored and no cache purge was asked for: nothing was written and
     * no event was dispatched.
     */
    public function isChanged(): bool
    {
        return $this->changed;
    }
}
