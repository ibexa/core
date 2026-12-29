<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Storage;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Stores the flag in a JSON lock file. An empty file (e.g. created by `touch`) means: all SiteAccesses.
 *
 * @internal
 */
final class LockFileStorage implements StorageInterface
{
    private string $path;

    private Filesystem $filesystem;

    public function __construct(
        string $path,
        Filesystem $filesystem
    ) {
        $this->path = $path;
        $this->filesystem = $filesystem;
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

    /**
     * Written to a temporary file and renamed into place, so a failed write (e.g. a full disk) never leaves an empty
     * lock file behind, which would put every SiteAccess in maintenance.
     */
    public function write(MaintenanceModeFlag $flag): void
    {
        $json = json_encode($flag->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException(sprintf('Unable to encode the maintenance lock file "%s".', $this->path));
        }

        try {
            $this->filesystem->dumpFile($this->path, $json);
        } catch (IOException $e) {
            throw new RuntimeException(sprintf('Unable to write maintenance lock file "%s".', $this->path), 0, $e);
        }
    }

    public function delete(): void
    {
        if (is_file($this->path) && !unlink($this->path)) {
            throw new RuntimeException(sprintf('Unable to remove maintenance lock file "%s".', $this->path));
        }
    }
}
