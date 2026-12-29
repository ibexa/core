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
 * Reads from the first storage that holds a flag which has not expired. An expired flag left behind (e.g. a lock file
 * whose window has passed) does not hide the state of the storages after it. Fails open: a storage that cannot be
 * read is logged and skipped, so a broken storage never takes the site down.
 *
 * @internal
 */
final class ChainStorage implements ReadableStorageInterface
{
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

    /**
     * The first flag that has not expired; when every flag found has expired, the first of them, so that the state
     * still reads as expired.
     */
    public function read(): ?MaintenanceModeFlag
    {
        $expired = null;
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

            if ($flag->getState($this->clock->now()) !== MaintenanceModeFlag::STATE_EXPIRED) {
                return $flag;
            }

            $expired = $expired ?? $flag;
        }

        return $expired;
    }
}
