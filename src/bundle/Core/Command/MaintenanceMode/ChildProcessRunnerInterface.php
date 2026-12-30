<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command\MaintenanceMode;

/**
 * Runs the maintenance mode command for one repository in its own process.
 *
 * @internal
 */
interface ChildProcessRunnerInterface
{
    /**
     * @param string[] $arguments command arguments and options, after the command name
     * @param array<string, string|false> $environment variables set in the child's environment; false removes one inherited from this process
     */
    public function run(
        array $arguments,
        array $environment
    ): ChildProcessResult;
}
