<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Core\MVC\Symfony\SiteAccess;

/**
 * Maintenance state of the current repository, stored in its Setting service.
 *
 * @internal
 */
interface MaintenanceModeServiceInterface
{
    /**
     * Enables maintenance mode, replacing the stored flag.
     *
     * @return MaintenanceModeFlag|null the flag that was replaced, null when there was none or it could not be read
     *
     * @throws \InvalidArgumentException when the options are invalid
     * @throws \RuntimeException when the targets cannot be validated or the state cannot be stored
     */
    public function enable(MaintenanceModeOptions $options): ?MaintenanceModeFlag;

    /**
     * Checks the options without the targets, which need the SiteAccess list. The command calls it once, before it
     * starts a process per repository.
     *
     * @throws \InvalidArgumentException with every rule the options break
     */
    public function assertValidOptions(MaintenanceModeOptions $options): void;

    /**
     * Disables maintenance mode for the given targets, or entirely. Disabling entirely reads the stored state only
     * for the event and ignores read failures, so it also removes a value that cannot be read.
     *
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all
     *
     * @return bool whether something changed
     *
     * @throws \InvalidArgumentException when a target is unknown
     * @throws \RuntimeException when the targets cannot be validated, or the state cannot be read or stored
     */
    public function disable(?array $targets = null): bool;

    /**
     * Never throws on read failures: they show as MaintenanceModeState::UNREADABLE.
     */
    public function getStatus(): MaintenanceModeStatus;

    /**
     * The flag, only while maintenance is active for the given SiteAccess.
     */
    public function findActiveFlag(SiteAccess $siteAccess): ?MaintenanceModeFlag;
}
