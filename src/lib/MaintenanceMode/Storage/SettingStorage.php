<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\SettingService;
use Ibexa\Contracts\Core\Repository\Values\Setting\Setting;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use InvalidArgumentException;

/**
 * Stores the flag in the Setting service of the current repository: shared between nodes, survives cache clearing.
 *
 * Caching is left to the persistence cache: an existing setting is cached without expiry, so maintenance enabled
 * before a planned database stop keeps working while the database is down, and a missing one is cached for a few
 * seconds, so the usual "off" state does not reach the database on every request. The persistence cache writes to
 * the database before it invalidates, so a failed write leaves the previous state in place.
 *
 * @internal
 */
final class SettingStorage implements StorageInterface
{
    public const GROUP = 'maintenance_mode';
    public const IDENTIFIER = 'state';

    private SettingService $settingService;

    private Repository $repository;

    public function __construct(
        SettingService $settingService,
        Repository $repository
    ) {
        $this->settingService = $settingService;
        $this->repository = $repository;
    }

    public function read(): ?MaintenanceModeFlag
    {
        $setting = $this->load();
        if ($setting === null) {
            return null;
        }

        if (!is_array($setting->value)) {
            throw new InvalidArgumentException('Maintenance mode setting does not contain a JSON object.');
        }

        return MaintenanceModeFlag::fromArray($setting->value);
    }

    /**
     * Loads the setting again afterwards, so the persistence cache holds it before the database could be stopped.
     */
    public function write(MaintenanceModeFlag $flag): void
    {
        $this->repository->sudo(function () use ($flag): void {
            $existing = $this->load();

            if ($existing === null) {
                $struct = $this->settingService->newSettingCreateStruct();
                $struct->setGroup(self::GROUP);
                $struct->setIdentifier(self::IDENTIFIER);
                $struct->setValue($flag->toArray());
                $this->settingService->createSetting($struct);
            } else {
                $struct = $this->settingService->newSettingUpdateStruct();
                $struct->setValue($flag->toArray());
                $this->settingService->updateSetting($existing, $struct);
            }
        });

        $this->load();
    }

    public function delete(): bool
    {
        return $this->repository->sudo(function (): bool {
            $existing = $this->load();
            if ($existing === null) {
                return false;
            }

            $this->settingService->deleteSetting($existing);

            return true;
        });
    }

    private function load(): ?Setting
    {
        try {
            return $this->settingService->loadSetting(self::GROUP, self::IDENTIFIER);
        } catch (NotFoundException $e) {
            return null;
        }
    }
}
