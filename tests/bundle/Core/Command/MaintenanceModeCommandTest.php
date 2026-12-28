<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use DateTimeImmutable;
use Ibexa\Bundle\Core\Command\MaintenanceModeCommand;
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
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeCommand
 */
final class MaintenanceModeCommandTest extends TestCase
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

        $tester = new CommandTester(new MaintenanceModeCommand($service));
        $exitCode = $tester->execute([
            'action' => 'enable',
            '--target' => ['site', 'admin'],
            '--from' => '2030-01-01 02:00:00',
            '--until' => '2030-01-01 04:00:00',
            '--secret' => 'open-sesame',
            '--file' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testEnablePassesPurgeOptionToTheService(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('enable')->with(self::callback(
            static fn (MaintenanceModeOptions $options): bool => $options->shouldPurge()
        ));
        $service->method('getStatus')->willReturn(
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE)
        );

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--purge' => true]));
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

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable'] + $input));
        self::assertStringContainsString('Maintenance mode enabled.', $tester->getDisplay());

        $note = self::stringContains('lock file takes precedence');
        self::assertThat($tester->getDisplay(), $expectNote ? $note : self::logicalNot($note));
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
            new MaintenanceModeCommand($this->createStub(MaintenanceModeServiceInterface::class))
        );

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--from' => 'not a date']));
        self::assertStringContainsString('--from', $tester->getDisplay());
    }

    public function testEnableGeneratesAndPrintsTheSecretWhenGivenWithoutValue(): void
    {
        $passedSecret = null;
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('enable')->with(self::callback(
            static function (MaintenanceModeOptions $options) use (&$passedSecret): bool {
                $passedSecret = $options->getSecret();

                return true;
            }
        ));
        $service->method('getStatus')->willReturn(
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE)
        );

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--secret' => null]));
        self::assertIsString($passedSecret);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $passedSecret);
        self::assertStringContainsString('Bypass secret: ' . $passedSecret, $tester->getDisplay());
    }

    public function testEnableWithoutSecretOptionPassesNoSecret(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('enable')->with(self::callback(
            static fn (MaintenanceModeOptions $options): bool => $options->getSecret() === null
        ));
        $service->method('getStatus')->willReturn(
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE)
        );

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable']));
        self::assertStringNotContainsString('Bypass secret', $tester->getDisplay());
    }

    public function testSecretOptionDescriptionMentionsTheMinimumLength(): void
    {
        $command = new MaintenanceModeCommand($this->createStub(MaintenanceModeServiceInterface::class));

        self::assertStringContainsString(
            'at least ' . MaintenanceModeService::MIN_SECRET_LENGTH . ' characters',
            $command->getDefinition()->getOption('secret')->getDescription()
        );
    }

    public function testEnableReportsServiceValidationErrors(): void
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('enable')->willThrowException(new InvalidArgumentException('Unknown target(s): nope.'));

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--target' => ['nope']]));
        self::assertStringContainsString('Unknown target(s): nope.', $tester->getDisplay());
    }

    public function testDisablePassesTargetsAndFileOption(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('disable')->with(['admin'], true);
        $service->method('getStatus')->willReturn(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', '--target' => ['admin'], '--file' => true]));
    }

    public function testDisableWarnsWhenStateRemainsInAnotherStorage(): void
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn(
            new MaintenanceModeStatus(new MaintenanceModeFlag([], null, null, null, MaintenanceModeFlag::SOURCE_FILE), MaintenanceModeFlag::STATE_ACTIVE)
        );

        $tester = new CommandTester(new MaintenanceModeCommand($service));
        $tester->execute(['action' => 'disable']);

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

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'status']));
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

    /**
     * @dataProvider provideInvalidInput
     *
     * @param array<string, mixed> $input
     */
    public function testRejectsUnknownActionsAndUnsupportedOptionsWithoutChangingAnything(
        array $input,
        string $expectedMessage
    ): void {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method(self::anything());

        $tester = new CommandTester(new MaintenanceModeCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute($input));
        self::assertStringContainsString($expectedMessage, $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public function provideInvalidInput(): iterable
    {
        yield 'unknown action' => [['action' => 'restart'], 'Unknown action "restart"'];
        yield 'disable with purge' => [['action' => 'disable', '--purge' => true], '"disable" action does not support: --purge'];
        yield 'disable with secret and from' => [
            ['action' => 'disable', '--secret' => 'open-sesame-please', '--from' => '2030-01-01'],
            '"disable" action does not support: --from, --secret',
        ];
        yield 'status with secret without value' => [['action' => 'status', '--secret' => null], '"status" action does not support: --secret'];
        yield 'status with target' => [['action' => 'status', '--target' => ['x']], '"status" action does not support: --target'];
        yield 'status with file' => [['action' => 'status', '--file' => true], '"status" action does not support: --file'];
    }
}
