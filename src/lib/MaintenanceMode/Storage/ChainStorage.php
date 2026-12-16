<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads from the first storage that holds a flag. Fails open: a storage that cannot be read is logged and skipped,
 * so a broken storage never takes the site down.
 *
 * @internal
 */
final class ChainStorage implements ReadableStorageInterface
{
    /** @var iterable<ReadableStorageInterface> */
    private iterable $storages;

    private LoggerInterface $logger;

    /**
     * @param iterable<ReadableStorageInterface> $storages in order of precedence
     */
    public function __construct(
        iterable $storages,
        LoggerInterface $logger
    ) {
        $this->storages = $storages;
        $this->logger = $logger;
    }

    public function read(): ?MaintenanceModeFlag
    {
        foreach ($this->storages as $storage) {
            try {
                $flag = $storage->read();
            } catch (Throwable $e) {
                $this->logger->warning(
                    'Unable to read maintenance mode state, treating it as disabled: ' . $e->getMessage(),
                    ['exception' => $e, 'storage' => get_class($storage)]
                );

                continue;
            }

            if ($flag !== null) {
                return $flag;
            }
        }

        return null;
    }
}
