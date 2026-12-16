<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use DateTimeImmutable;
use Ibexa\Bundle\Core\Command\MaintenanceModeDisableCommand;
use Ibexa\Bundle\Core\Command\MaintenanceModeEnableCommand;
use Ibexa\Bundle\Core\Command\MaintenanceModeStatusCommand;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeEnableCommand
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeDisableCommand
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeStatusCommand
 */
final class MaintenanceModeCommandsTest extends TestCase
{
    public function testEnablePassesParsedOptionsToTheService(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('enable')->with(self::callback(
            static function (MaintenanceModeOptions $options): bool {
                return $options->getTargets() === ['site', 'admin']
                    && $options->getFrom() == new DateTimeImmutable('2030-01-01 02:00:00')
                    && $options->getUntil() == new DateTimeImmutable('2030-01-01 04:00:00')
                    && $options->getSecret() === 'open-sesame'
                    && $options->useLockFile()
                    && !$options->shouldPurge();
            }
        ));

        $tester = new CommandTester(new MaintenanceModeEnableCommand($service));
        $exitCode = $tester->execute([
            '--target' => ['site', 'admin'],
            '--from' => '2030-01-01 02:00:00',
            '--until' => '2030-01-01 04:00:00',
            '--secret' => 'open-sesame',
            '--file' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    /**
     * @dataProvider provideEnableStatuses
     *
     * @param array<string, mixed> $input
     */
    public function testEnableNotesWhenTheLockFileIsInEffect(
        MaintenanceModeStatus $status,
        array $input,
        bool $expectNote
    ): void {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn($status);

        $tester = new CommandTester(new MaintenanceModeEnableCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute($input));
        self::assertStringContainsString('Maintenance mode enabled.', $tester->getDisplay());
        self::assertSame($expectNote, strpos($tester->getDisplay(), 'lock file takes precedence') !== false);
    }

    /**
     * @return iterable<string, array{MaintenanceModeStatus, array<string, mixed>, bool}>
     */
    public function provideEnableStatuses(): iterable
    {
        $lockFile = new MaintenanceModeStatus(
            new MaintenanceModeFlag([], null, null, null, MaintenanceModeFlag::SOURCE_FILE),
            MaintenanceModeFlag::STATE_ACTIVE
        );

        yield 'lock file in effect' => [$lockFile, [], true];
        yield 'lock file in effect, written with --file' => [$lockFile, ['--file' => true], false];
        yield 'setting in effect' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE),
            [],
            false,
        ];
    }

    public function testEnableReportsInvalidDates(): void
    {
        $tester = new CommandTester(
            new MaintenanceModeEnableCommand($this->createStub(MaintenanceModeServiceInterface::class))
        );

        self::assertSame(Command::FAILURE, $tester->execute(['--from' => 'not a date']));
        self::assertStringContainsString('--from', $tester->getDisplay());
    }

    public function testSecretOptionDescriptionMentionsTheMinimumLength(): void
    {
        $command = new MaintenanceModeEnableCommand($this->createStub(MaintenanceModeServiceInterface::class));

        self::assertStringContainsString(
            'at least ' . MaintenanceModeService::MIN_SECRET_LENGTH . ' characters',
            $command->getDefinition()->getOption('secret')->getDescription()
        );
    }

    public function testEnableReportsServiceValidationErrors(): void
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('enable')->willThrowException(new InvalidArgumentException('Unknown target(s): nope.'));

        $tester = new CommandTester(new MaintenanceModeEnableCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute(['--target' => ['nope']]));
        self::assertStringContainsString('Unknown target(s): nope.', $tester->getDisplay());
    }

    public function testDisablePassesTargetsAndFileOption(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('disable')->with(['admin'], true);
        $service->method('getStatus')->willReturn(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));

        $tester = new CommandTester(new MaintenanceModeDisableCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['--target' => ['admin'], '--file' => true]));
    }

    public function testDisableWarnsWhenStateRemainsInAnotherStorage(): void
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn(
            new MaintenanceModeStatus(new MaintenanceModeFlag([], null, null, null, MaintenanceModeFlag::SOURCE_FILE), MaintenanceModeFlag::STATE_ACTIVE)
        );

        $tester = new CommandTester(new MaintenanceModeDisableCommand($service));
        $tester->execute([]);

        self::assertStringContainsString('still stored in the lock file', $tester->getDisplay());
    }

    /**
     * @dataProvider provideStatuses
     */
    public function testStatusOutput(
        MaintenanceModeStatus $status,
        string $expectedOutput
    ): void {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn($status);

        $tester = new CommandTester(new MaintenanceModeStatusCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString($expectedOutput, $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{MaintenanceModeStatus, string}>
     */
    public function provideStatuses(): iterable
    {
        yield 'inactive' => [new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE), 'inactive'];
        yield 'scheduled' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(['admin'], new DateTimeImmutable('2030-01-01')), MaintenanceModeFlag::STATE_SCHEDULED),
            'scheduled',
        ];
        yield 'active for all' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE),
            'all SiteAccesses',
        ];
    }
}
