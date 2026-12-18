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
interface ReadableStorageInterface
{
    /**
     * @return MaintenanceModeFlag|null null when nothing is stored
     *
     * @throws \Throwable when the storage cannot be read
     */
    public function read(): ?MaintenanceModeFlag;
}
