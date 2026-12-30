<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command\MaintenanceMode;

use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs `bin/console ibexa:maintenance-mode` with the PHP binary, environment and debug mode of the current process.
 * Values that must not be visible to other users (the bypass secret) go through the environment, never the arguments.
 *
 * @internal
 */
final class ChildProcessRunner implements ChildProcessRunnerInterface
{
    private const COMMAND_NAME = 'ibexa:maintenance-mode';

    private string $consolePath;

    private string $kernelEnvironment;

    private bool $debug;

    public function __construct(
        string $projectDir,
        string $kernelEnvironment,
        bool $debug
    ) {
        $this->consolePath = $projectDir . '/bin/console';
        $this->kernelEnvironment = $kernelEnvironment;
        $this->debug = $debug;
    }

    public function run(
        array $arguments,
        array $environment
    ): ChildProcessResult {
        $php = (new PhpExecutableFinder())->find(false);
        if ($php === false) {
            throw new RuntimeException('Unable to find the PHP binary to run the command for each repository.');
        }

        $command = array_merge(
            [$php, $this->consolePath, self::COMMAND_NAME],
            $arguments,
            ['--env=' . $this->kernelEnvironment],
            $this->debug ? [] : ['--no-debug']
        );

        $process = new Process($command, null, $environment, null, null);

        $output = '';
        $process->run(static function (
            string $type,
            string $buffer
        ) use (&$output): void {
            $output .= $buffer;
        });

        return new ChildProcessResult((int)$process->getExitCode(), $output);
    }
}
