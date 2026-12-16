<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use RuntimeException;

/**
 * Stores the flag in a JSON lock file. An empty file (e.g. created by `touch`) means: all SiteAccesses.
 *
 * @internal
 */
final class LockFileStorage implements StorageInterface
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function read(): ?MaintenanceModeFlag
    {
        if (!is_file($this->path)) {
            return null;
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read maintenance lock file "%s".', $this->path));
        }

        return MaintenanceModeFlag::fromLockFileContents($contents);
    }

    public function write(MaintenanceModeFlag $flag): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s" for the maintenance lock file.', $directory));
        }

        $json = json_encode($flag->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($this->path, $json, LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Unable to write maintenance lock file "%s".', $this->path));
        }
    }

    public function delete(): void
    {
        if (is_file($this->path) && !unlink($this->path)) {
            throw new RuntimeException(sprintf('Unable to remove maintenance lock file "%s".', $this->path));
        }
    }
}
