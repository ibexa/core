<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;

/**
 * @internal
 */
interface StorageInterface
{
    /**
     * @return MaintenanceModeFlag|null null when nothing is stored
     *
     * @throws \Throwable when the storage cannot be read or holds content that cannot be interpreted
     */
    public function read(): ?MaintenanceModeFlag;

    public function write(MaintenanceModeFlag $flag): void;

    /**
     * Removes the stored flag without interpreting it, so content that cannot be read can still be removed.
     *
     * @return bool whether something was stored
     */
    public function delete(): bool;

    /**
     * Whether a cached copy of the flag, if any, matches what is stored.
     *
     * @throws \Throwable when the storage cannot be read
     */
    public function isCacheConsistent(): bool;
}
