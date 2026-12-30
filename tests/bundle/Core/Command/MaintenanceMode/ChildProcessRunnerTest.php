<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command\MaintenanceMode;

use Ibexa\Bundle\Core\Command\MaintenanceMode\ChildProcessRunner;
use Ibexa\Bundle\Core\Command\MaintenanceModeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Runs a real child process: a bin/console stand-in that prints the arguments and the secret it received.
 *
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceMode\ChildProcessRunner
 */
final class ChildProcessRunnerTest extends TestCase
{
    private const CONSOLE = <<<'PHP'
        <?php
        echo json_encode([
            'arguments' => array_slice($argv, 1),
            'secret' => getenv('IBEXA_MAINTENANCE_MODE_SECRET'),
        ]);
        exit((int)getenv('FAKE_EXIT_CODE'));
        PHP;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ibexa-mm-runner-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->projectDir . '/bin/console', self::CONSOLE);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    /**
     * @dataProvider provideRuns
     *
     * @param array<string, string|false> $environment
     * @param string[] $expectedArguments
     * @param string|false $expectedSecret
     */
    public function testRunsTheCommandWithTheGivenArgumentsAndEnvironment(
        bool $debug,
        array $environment,
        array $expectedArguments,
        $expectedSecret
    ): void {
        putenv(MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE . '=inherited-from-the-parent');
        try {
            $result = (new ChildProcessRunner($this->projectDir, 'prod', $debug))->run(
                ['enable', '--siteaccess=site', '--repository-child'],
                $environment
            );
        } finally {
            putenv(MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE);
        }

        self::assertTrue($result->isSuccessful());
        self::assertSame(
            ['arguments' => $expectedArguments, 'secret' => $expectedSecret],
            json_decode($result->getOutput(), true)
        );
    }

    /**
     * @return iterable<string, array{bool, array<string, string|false>, string[], string|false}>
     */
    public function provideRuns(): iterable
    {
        $arguments = ['ibexa:maintenance-mode', 'enable', '--siteaccess=site', '--repository-child', '--env=prod'];

        yield 'secret given, no debug' => [
            false,
            [MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE => 'open-sesame-please'],
            array_merge($arguments, ['--no-debug']),
            'open-sesame-please',
        ];
        yield 'secret removed from the inherited environment, debug' => [
            true,
            [MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE => false],
            $arguments,
            false,
        ];
    }

    public function testReportsTheExitCode(): void
    {
        $result = (new ChildProcessRunner($this->projectDir, 'prod', false))->run(['status'], ['FAKE_EXIT_CODE' => '1']);

        self::assertFalse($result->isSuccessful());
        self::assertSame(1, $result->getExitCode());
    }
}
