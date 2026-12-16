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
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * Stores the flag in the Setting service (shared between nodes, survives cache clearing).
 *
 * @internal
 */
final class SettingStorage implements StorageInterface
{
    public const GROUP = 'maintenance_mode';
    public const IDENTIFIER = 'state';

    private const ABSENT_CACHE_KEY = 'ibx-maintenance-mode-absent';

    private const ABSENT_CACHE_TTL = 60;

    private SettingService $settingService;

    private Repository $repository;

    private TagAwareAdapterInterface $cache;

    public function __construct(
        SettingService $settingService,
        Repository $repository,
        TagAwareAdapterInterface $cache
    ) {
        $this->settingService = $settingService;
        $this->repository = $repository;
        $this->cache = $cache;
    }

    public function read(): ?MaintenanceModeFlag
    {
        // The persistence cache only holds found rows, so the usual "off" state is cached here.
        if ($this->cache->getItem(self::ABSENT_CACHE_KEY)->isHit()) {
            return null;
        }

        $setting = $this->load();
        if ($setting === null) {
            $item = $this->cache->getItem(self::ABSENT_CACHE_KEY);
            $item->set(true);
            // Short lifetime: a concurrent read can save this marker right after enable deleted it.
            $item->expiresAfter(self::ABSENT_CACHE_TTL);
            $this->cache->save($item);

            return null;
        }

        if (!is_array($setting->value)) {
            throw new InvalidArgumentException('Maintenance mode setting does not contain a JSON object.');
        }

        return MaintenanceModeFlag::fromArray($setting->value, MaintenanceModeFlag::SOURCE_SETTING);
    }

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

            $this->cache->deleteItem(self::ABSENT_CACHE_KEY);
        });
    }

    public function delete(): void
    {
        $this->repository->sudo(function (): void {
            $existing = $this->load();
            if ($existing !== null) {
                $this->settingService->deleteSetting($existing);
            }

            $this->cache->deleteItem(self::ABSENT_CACHE_KEY);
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
