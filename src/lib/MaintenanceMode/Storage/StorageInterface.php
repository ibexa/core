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
interface StorageInterface extends ReadableStorageInterface
{
    public function write(MaintenanceModeFlag $flag): void;

    public function delete(): void;
}
