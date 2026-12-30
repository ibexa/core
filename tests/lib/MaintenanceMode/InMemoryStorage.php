<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\Storage\StorageInterface;
use RuntimeException;

/**
 * A storage holding one flag in memory, or failing every read like an unavailable database or a malformed value.
 *
 * @internal
 */
final class InMemoryStorage implements StorageInterface
{
    private ?MaintenanceModeFlag $flag;

    private ?string $readError;

    private bool $stored;

    public function __construct(
        ?MaintenanceModeFlag $flag = null,
        ?string $readError = null
    ) {
        $this->flag = $flag;
        $this->readError = $readError;
        $this->stored = $flag !== null || $readError !== null;
    }

    public static function unreadable(string $error = 'Connection refused'): self
    {
        return new self(null, $error);
    }

    public function read(): ?MaintenanceModeFlag
    {
        if ($this->readError !== null) {
            throw new RuntimeException($this->readError);
        }

        return $this->flag;
    }

    public function write(MaintenanceModeFlag $flag): void
    {
        $this->flag = $flag;
        $this->readError = null;
        $this->stored = true;
    }

    public function delete(): bool
    {
        $stored = $this->stored;
        $this->flag = null;
        $this->readError = null;
        $this->stored = false;

        return $stored;
    }

    public function isCacheConsistent(): bool
    {
        if ($this->readError !== null) {
            throw new RuntimeException($this->readError);
        }

        return true;
    }

    public function getFlag(): ?MaintenanceModeFlag
    {
        return $this->flag;
    }
}
