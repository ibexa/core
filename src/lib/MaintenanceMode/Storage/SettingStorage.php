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
use RuntimeException;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Throwable;

/**
 * Stores the flag in the Setting service of the current repository (shared between nodes, survives cache clearing),
 * with two entries in the repository's cache pool:
 *
 * - a copy of the flag, without expiry, so maintenance enabled before a planned database stop keeps working while
 *   the database is down. Only write() and delete() change it, never read(), so a request can never leave it behind
 *   after maintenance was disabled. Both delete it first and write it last: an interrupted write leaves no copy, and
 *   the Setting decides;
 * - an "absent" marker with a short lifetime, so the usual "off" state does not hit the database on every request
 *   (the persistence cache only holds rows that exist).
 *
 * @internal
 */
final class SettingStorage implements StorageInterface
{
    public const GROUP = 'maintenance_mode';
    public const IDENTIFIER = 'state';

    private const COPY_CACHE_KEY = 'ibx-mm-f';
    private const ABSENT_CACHE_KEY = 'ibx-mm-a';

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
        $copy = $this->readCopy();
        if ($copy !== null) {
            return MaintenanceModeFlag::fromArray($copy);
        }

        if ($this->isAbsenceCached()) {
            return null;
        }

        $flag = $this->readFromSetting();
        if ($flag === null) {
            // Short lifetime: a concurrent read can save this marker right after a write. The copy is read first, so
            // that only matters when the copy is missing too.
            $this->cacheAbsence();
        }

        return $flag;
    }

    /**
     * When the database write fails (e.g. it is stopped for planned maintenance), the previous copy is put back, so
     * maintenance the copy was keeping on stays on.
     */
    public function write(MaintenanceModeFlag $flag): void
    {
        $previousCopy = $this->readCopy();
        $this->deleteCopy();

        try {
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
        } catch (Throwable $e) {
            $this->restoreCopy($previousCopy);

            throw $e;
        }

        $this->saveCopy($flag->toArray());
        $this->cache->deleteItem(self::ABSENT_CACHE_KEY);
    }

    /**
     * Like write(), the previous copy is put back when the database fails, so maintenance stays as it was.
     */
    public function delete(): bool
    {
        $previousCopy = $this->readCopy();
        $this->deleteCopy();

        try {
            $deleted = $this->repository->sudo(function (): bool {
                $existing = $this->load();
                if ($existing !== null) {
                    $this->settingService->deleteSetting($existing);
                }

                return $existing !== null;
            });
        } catch (Throwable $e) {
            $this->restoreCopy($previousCopy);

            throw $e;
        }

        $this->cacheAbsence();

        return $deleted || $previousCopy !== null;
    }

    /**
     * Whether the cache copy matches the Setting. They can differ when the Setting was changed outside the command,
     * or when two command runs on different hosts interleaved; any later write or delete aligns them again.
     */
    public function isCacheConsistent(): bool
    {
        $copyValue = $this->readCopy();
        $setting = $this->readFromSetting();

        if ($copyValue === null) {
            // A missing copy is harmless: the Setting decides.
            return true;
        }

        return $setting !== null && $setting->toArray() === $copyValue;
    }

    /**
     * A failing cache pool reads as a miss, so the Setting decides.
     *
     * @return array<string, mixed>|null
     */
    private function readCopy(): ?array
    {
        try {
            $copy = $this->cache->getItem(self::COPY_CACHE_KEY);
        } catch (Throwable $e) {
            return null;
        }

        return $copy->isHit() && is_array($copy->get()) ? $copy->get() : null;
    }

    /**
     * Cache adapters report failures by returning false: a copy that cannot be removed would keep deciding requests.
     *
     * @throws RuntimeException when the copy cannot be removed
     */
    private function deleteCopy(): void
    {
        if (!$this->cache->deleteItem(self::COPY_CACHE_KEY)) {
            throw new RuntimeException('Unable to remove the cached copy of the maintenance mode state; nothing was changed.');
        }
    }

    /**
     * @param array<string, mixed> $value
     *
     * @throws RuntimeException when the copy cannot be saved
     */
    private function saveCopy(array $value): void
    {
        $copy = $this->cache->getItem(self::COPY_CACHE_KEY);
        $copy->set($value);
        if (!$this->cache->save($copy)) {
            throw new RuntimeException('The maintenance mode state was stored, but its cached copy could not be saved: it will not survive a database stop. Run the command again.');
        }
    }

    /**
     * Best effort: called while another error is on its way to the caller.
     *
     * @param array<string, mixed>|null $value
     */
    private function restoreCopy(?array $value): void
    {
        if ($value === null) {
            return;
        }

        try {
            $copy = $this->cache->getItem(self::COPY_CACHE_KEY);
            $copy->set($value);
            $this->cache->save($copy);
        } catch (Throwable $e) {
            // The original error is reported.
        }
    }

    private function isAbsenceCached(): bool
    {
        try {
            return $this->cache->getItem(self::ABSENT_CACHE_KEY)->isHit();
        } catch (Throwable $e) {
            return false;
        }
    }

    private function cacheAbsence(): void
    {
        try {
            $absent = $this->cache->getItem(self::ABSENT_CACHE_KEY);
            $absent->set(true);
            $absent->expiresAfter(self::ABSENT_CACHE_TTL);
            $this->cache->save($absent);
        } catch (Throwable $e) {
            // Only an optimisation: the next read asks the database again.
        }
    }

    private function readFromSetting(): ?MaintenanceModeFlag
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

    private function load(): ?Setting
    {
        try {
            return $this->settingService->loadSetting(self::GROUP, self::IDENTIFIER);
        } catch (NotFoundException $e) {
            return null;
        }
    }
}
