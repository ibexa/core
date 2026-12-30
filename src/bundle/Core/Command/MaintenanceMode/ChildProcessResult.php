<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command\MaintenanceMode;

/**
 * @internal
 */
final class ChildProcessResult
{
    private int $exitCode;

    private string $output;

    public function __construct(
        int $exitCode,
        string $output
    ) {
        $this->exitCode = $exitCode;
        $this->output = $output;
    }

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0;
    }

    public function getExitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * Standard output and error output, in the order they were written.
     */
    public function getOutput(): string
    {
        return $this->output;
    }
}
