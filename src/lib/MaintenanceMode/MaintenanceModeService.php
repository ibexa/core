<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeDisabledEvent;
use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeEnabledEvent;
use Ibexa\Core\MaintenanceMode\Storage\ReadableStorageInterface;
use Ibexa\Core\MaintenanceMode\Storage\StorageInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use InvalidArgumentException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class MaintenanceModeService implements MaintenanceModeServiceInterface
{
    public const MIN_SECRET_LENGTH = 16;

    private ReadableStorageInterface $readStorage;

    private StorageInterface $fileStorage;

    private StorageInterface $settingStorage;

    private TargetResolver $targetResolver;

    private BypassTokenManager $bypassTokenManager;

    private ClockInterface $clock;

    private EventDispatcherInterface $eventDispatcher;

    public function __construct(
        ReadableStorageInterface $readStorage,
        StorageInterface $fileStorage,
        StorageInterface $settingStorage,
        TargetResolver $targetResolver,
        BypassTokenManager $bypassTokenManager,
        ClockInterface $clock,
        EventDispatcherInterface $eventDispatcher
    ) {
        $this->readStorage = $readStorage;
        $this->fileStorage = $fileStorage;
        $this->settingStorage = $settingStorage;
        $this->targetResolver = $targetResolver;
        $this->bypassTokenManager = $bypassTokenManager;
        $this->clock = $clock;
        $this->eventDispatcher = $eventDispatcher;
    }

    public function enable(MaintenanceModeOptions $options): void
    {
        $this->targetResolver->validate($options->getTargets());

        $now = $this->clock->now();
        $from = $options->getFrom();
        $until = $options->getUntil();

        if ($from !== null && $until !== null && $until <= $from) {
            throw new InvalidArgumentException('The "until" date must be later than the "from" date.');
        }

        if ($until !== null && $until <= $now) {
            throw new InvalidArgumentException('The "until" date must be in the future.');
        }

        if ($options->shouldPurge() && $from !== null && $from > $now) {
            throw new InvalidArgumentException(
                'Purging the HTTP cache cannot be combined with a future "from" date: '
                . 'the cache would be purged before maintenance starts.'
            );
        }

        $secret = $options->getSecret();
        if ($secret !== null && strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('The bypass secret must be at least %d characters long.', self::MIN_SECRET_LENGTH)
            );
        }

        $flag = new MaintenanceModeFlag(
            $options->getTargets(),
            $from,
            $until,
            $secret !== null ? $this->bypassTokenManager->hashToken($secret) : null,
            $options->useLockFile() ? MaintenanceModeFlag::SOURCE_FILE : MaintenanceModeFlag::SOURCE_SETTING
        );

        $this->getWritableStorage($options->useLockFile())->write($flag);

        $this->eventDispatcher->dispatch(
            new MaintenanceModeEnabledEvent($options->getTargets(), $from, $until, $options->shouldPurge())
        );
    }

    public function disable(
        array $targets = [],
        bool $useLockFile = false
    ): void {
        $this->targetResolver->validate($targets);

        $storage = $this->getWritableStorage($useLockFile);
        $flag = $storage->read();
        if ($flag === null) {
            return;
        }

        $remaining = [];
        if ($targets !== []) {
            $remaining = array_values(array_diff(
                $this->targetResolver->expand($flag->getTargets()),
                $this->targetResolver->expand($targets)
            ));
        }

        if ($targets === [] || $remaining === []) {
            $storage->delete();
        } else {
            $storage->write($flag->withTargets($remaining));
        }

        $this->eventDispatcher->dispatch(new MaintenanceModeDisabledEvent($targets));
    }

    public function getStatus(): MaintenanceModeStatus
    {
        $flag = $this->readStorage->read();
        if ($flag === null) {
            return new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE);
        }

        return new MaintenanceModeStatus($flag, $flag->getState($this->clock->now()));
    }

    public function findActiveFlag(SiteAccess $siteAccess): ?MaintenanceModeFlag
    {
        $status = $this->getStatus();
        $flag = $status->getFlag();
        if ($flag === null || !$status->isActive()) {
            return null;
        }

        return $this->targetResolver->matches($flag->getTargets(), $siteAccess) ? $flag : null;
    }

    public function findFlag(): ?MaintenanceModeFlag
    {
        return $this->readStorage->read();
    }

    private function getWritableStorage(bool $useLockFile): StorageInterface
    {
        return $useLockFile ? $this->fileStorage : $this->settingStorage;
    }
}
