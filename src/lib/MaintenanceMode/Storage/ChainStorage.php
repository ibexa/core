<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the flag that decides the maintenance state: an active flag wins over a scheduled one, which wins over an
 * expired one; between flags in the same state, the order of the storages decides. So a lock file scheduled for later,
 * or left behind after its window, does not end maintenance that is active in another storage. Fails open: a storage
 * that cannot be read is logged and skipped, so a broken storage never takes the site down.
 *
 * @internal
 */
final class ChainStorage implements ReadableStorageInterface
{
    private const STATE_PRECEDENCE = [
        MaintenanceModeFlag::STATE_ACTIVE,
        MaintenanceModeFlag::STATE_SCHEDULED,
        MaintenanceModeFlag::STATE_EXPIRED,
    ];

    /** @var iterable<ReadableStorageInterface> */
    private iterable $storages;

    private LoggerInterface $logger;

    private ClockInterface $clock;

    /**
     * @param iterable<ReadableStorageInterface> $storages in order of precedence
     */
    public function __construct(
        iterable $storages,
        LoggerInterface $logger,
        ClockInterface $clock
    ) {
        $this->storages = $storages;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    public function read(): ?MaintenanceModeFlag
    {
        $now = $this->clock->now();

        /** @var array<string, MaintenanceModeFlag> $firstByState */
        $firstByState = [];
        foreach ($this->storages as $storage) {
            try {
                $flag = $storage->read();
            } catch (Throwable $e) {
                $this->logger->warning(
                    sprintf('Unable to read maintenance mode state, treating it as disabled: %s', $e->getMessage()),
                    ['exception' => $e, 'storage' => get_class($storage)]
                );

                continue;
            }

            if ($flag === null) {
                continue;
            }

            $state = $flag->getState($now);
            if ($state === MaintenanceModeFlag::STATE_ACTIVE) {
                return $flag;
            }

            $firstByState[$state] = $firstByState[$state] ?? $flag;
        }

        foreach (self::STATE_PRECEDENCE as $state) {
            if (isset($firstByState[$state])) {
                return $firstByState[$state];
            }
        }

        return null;
    }
}
