<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use DateTimeImmutable;
use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Bundle\Core\Command\MaintenanceModeCommand;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeCommand
 */
final class MaintenanceModeCommandTest extends TestCase
{
    /**
     * @dataProvider provideEnableInput
     *
     * @param array<string, mixed> $input
     */
    public function testEnablePassesTheParsedOptionsToTheService(
        array $input,
        MaintenanceModeOptions $expectedOptions
    ): void {
        $passedOptions = null;
        $service = $this->createServiceExpectingEnable($passedOptions);

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable'] + $input));
        self::assertEquals($expectedOptions, $passedOptions);
        self::assertStringNotContainsString('Bypass secret', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, MaintenanceModeOptions}>
     */
    public function provideEnableInput(): iterable
    {
        yield 'no options' => [[], new MaintenanceModeOptions()];
        yield 'targets, window, secret and lock file' => [
            [
                '--target' => ['site', 'admin'],
                '--from' => '2030-01-01 02:00:00',
                '--until' => '2030-01-01 04:00:00',
                '--secret' => 'open-sesame',
                '--file' => true,
            ],
            new MaintenanceModeOptions(
                ['site', 'admin'],
                new DateTimeImmutable('2030-01-01 02:00:00'),
                new DateTimeImmutable('2030-01-01 04:00:00'),
                'open-sesame',
                true
            ),
        ];
        yield 'purge' => [['--purge' => true], new MaintenanceModeOptions([], null, null, null, false, true)];
    }

    public function testEnableGeneratesAndPrintsTheSecretWhenGivenWithoutValue(): void
    {
        $passedOptions = null;
        $service = $this->createServiceExpectingEnable($passedOptions);

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--secret' => null]));
        self::assertNotNull($passedOptions);
        $secret = (string)$passedOptions->getSecret();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $secret);
        self::assertStringContainsString('Bypass secret: ' . $secret, $tester->getDisplay());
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
        $tester = $this->createTester($this->createServiceWithStatus($status));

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
        $lockFile = self::createActiveStatus(MaintenanceModeFlag::SOURCE_FILE);

        yield 'lock file in effect' => [$lockFile, [], true];
        yield 'lock file in effect, written with --file' => [$lockFile, ['--file' => true], false];
        yield 'setting in effect' => [self::createActiveStatus(MaintenanceModeFlag::SOURCE_SETTING), [], false];
    }

    public function testEnableReportsInvalidDates(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class));

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--from' => 'not a date']));
        self::assertStringContainsString('--from', $tester->getDisplay());
    }

    public function testEnableReportsServiceValidationErrors(): void
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('enable')->willThrowException(new InvalidArgumentException('Unknown target(s): nope.'));

        $tester = $this->createTester($service);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--target' => ['nope']]));
        self::assertStringContainsString('Unknown target(s): nope.', $tester->getDisplay());
    }

    public function testSecretOptionDescriptionMentionsTheMinimumLength(): void
    {
        $command = $this->createCommand($this->createStub(MaintenanceModeServiceInterface::class));

        self::assertStringContainsString(
            'at least ' . MaintenanceModeService::MIN_SECRET_LENGTH . ' characters',
            $command->getDefinition()->getOption('secret')->getDescription()
        );
    }

    public function testDisablePassesTargetsAndFileOption(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('disable')->with(['admin'], true);
        $service->method('getStatus')->willReturn(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', '--target' => ['admin'], '--file' => true]));
    }

    /**
     * After disabling, maintenance state can remain: in the other storage, or for the targets that were not disabled.
     *
     * @dataProvider provideStatusesAfterDisable
     */
    public function testDisableNotesTheStateThatRemains(
        MaintenanceModeStatus $statusAfterDisable,
        ?string $expectedNote
    ): void {
        $tester = $this->createTester($this->createServiceWithStatus($statusAfterDisable));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable']));

        $note = $expectedNote !== null
            ? self::stringContains('still stored in the ' . $expectedNote)
            : self::logicalNot(self::stringContains('still stored in the'));
        self::assertThat($tester->getDisplay(), $note);
    }

    /**
     * @return iterable<string, array{MaintenanceModeStatus, string|null}>
     */
    public function provideStatusesAfterDisable(): iterable
    {
        yield 'nothing remains' => [new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE), null];
        yield 'lock file remains' => [self::createActiveStatus(MaintenanceModeFlag::SOURCE_FILE), 'lock file'];
        yield 'setting remains for other targets' => [self::createActiveStatus(MaintenanceModeFlag::SOURCE_SETTING, ['admin']), 'Setting service'];
    }

    /**
     * @dataProvider provideStatuses
     */
    public function testStatusOutput(
        MaintenanceModeStatus $status,
        string $expectedOutput
    ): void {
        $tester = $this->createTester($this->createServiceWithStatus($status));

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
        yield 'active for all' => [self::createActiveStatus(MaintenanceModeFlag::SOURCE_SETTING), 'all SiteAccesses'];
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

        $tester = $this->createTester($service);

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

    /**
     * @dataProvider provideRepositoryCounts
     *
     * @param array<string, mixed> $input
     */
    public function testNamesTheRepositoryAndWarnsWhenThereAreSeveral(
        array $input,
        int $repositoryCount,
        bool $expectRepository,
        bool $expectWarning
    ): void {
        $tester = $this->createTester(
            $this->createServiceWithStatus(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE)),
            $repositoryCount
        );

        self::assertSame(Command::SUCCESS, $tester->execute($input));

        $repository = self::stringContains('Setting service of repository "default"');
        $warning = self::stringContains('several repositories');
        self::assertThat($tester->getDisplay(), $expectRepository ? $repository : self::logicalNot($repository));
        self::assertThat($tester->getDisplay(), $expectWarning ? $warning : self::logicalNot($warning));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, bool, bool}>
     */
    public function provideRepositoryCounts(): iterable
    {
        yield 'enable, one repository' => [['action' => 'enable'], 1, true, false];
        yield 'enable, several repositories' => [['action' => 'enable'], 2, true, true];
        yield 'enable with lock file, several repositories' => [['action' => 'enable', '--file' => true], 2, false, false];
        yield 'disable, several repositories' => [['action' => 'disable'], 2, true, true];
        yield 'disable with lock file, several repositories' => [['action' => 'disable', '--file' => true], 2, false, false];
    }

    private function createTester(
        MaintenanceModeServiceInterface $service,
        int $repositoryCount = 1
    ): CommandTester {
        return new CommandTester($this->createCommand($service, $repositoryCount));
    }

    private function createCommand(
        MaintenanceModeServiceInterface $service,
        int $repositoryCount = 1
    ): MaintenanceModeCommand {
        $repositoryConfigurationProvider = $this->createStub(RepositoryConfigurationProvider::class);
        $repositoryConfigurationProvider->method('getCurrentRepositoryAlias')->willReturn('default');

        return new MaintenanceModeCommand(
            $service,
            $repositoryConfigurationProvider,
            array_fill_keys(array_map(static fn (int $i): string => 'repository_' . $i, range(1, $repositoryCount)), [])
        );
    }

    /**
     * A service expecting exactly one enable call, whose options are captured into $passedOptions.
     *
     * @return MaintenanceModeServiceInterface&MockObject
     */
    private function createServiceExpectingEnable(?MaintenanceModeOptions &$passedOptions): MaintenanceModeServiceInterface
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('enable')->willReturnCallback(
            static function (MaintenanceModeOptions $options) use (&$passedOptions): void {
                $passedOptions = $options;
            }
        );
        $service->method('getStatus')->willReturn(self::createActiveStatus(MaintenanceModeFlag::SOURCE_SETTING));

        return $service;
    }

    private function createServiceWithStatus(MaintenanceModeStatus $status): MaintenanceModeServiceInterface
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn($status);

        return $service;
    }

    /**
     * @param string[] $targets
     */
    private static function createActiveStatus(
        string $source,
        array $targets = []
    ): MaintenanceModeStatus {
        return new MaintenanceModeStatus(
            new MaintenanceModeFlag($targets, null, null, null, $source),
            MaintenanceModeFlag::STATE_ACTIVE
        );
    }
}
