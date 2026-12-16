<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Core\MVC\Symfony\SiteAccess;

/**
 * @internal
 */
interface MaintenanceModeServiceInterface
{
    /**
     * Enables maintenance mode, replacing any state previously stored in the chosen storage.
     *
     * @throws \InvalidArgumentException when the options are invalid
     */
    public function enable(MaintenanceModeOptions $options): void;

    /**
     * Disables maintenance mode for the given targets, or entirely when no target is given.
     *
     * @param string[] $targets SiteAccess and SiteAccess group names
     * @param bool $useLockFile act on the lock file instead of the Setting service
     *
     * @throws \InvalidArgumentException when a target is unknown
     */
    public function disable(
        array $targets = [],
        bool $useLockFile = false
    ): void;

    /**
     * Evaluated state of the effective flag (the lock file wins over the Setting). Never throws on read failures.
     */
    public function getStatus(): MaintenanceModeStatus;

    /**
     * Returns the effective flag only when maintenance is currently active for the given SiteAccess.
     */
    public function findActiveFlag(SiteAccess $siteAccess): ?MaintenanceModeFlag;

    /**
     * Returns the effective flag regardless of its time window and targets.
     */
    public function findFlag(): ?MaintenanceModeFlag;
}
