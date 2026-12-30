<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use DateTimeImmutable;
use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Bundle\Core\Command\MaintenanceMode\ChildProcessResult;
use Ibexa\Bundle\Core\Command\MaintenanceMode\ChildProcessRunnerInterface;
use Ibexa\Bundle\Core\Command\MaintenanceModeCommand;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use Ibexa\Core\MaintenanceMode\RepositoryResolver;
use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Rows B1-B17 of the state model: see the description of ibexa/core#1042.
 *
 * Repositories: "default" with SiteAccesses "site" and "admin" (groups "site_group", "admin_group"), "b2b" with
 * "b2b_site" (group "b2b_group").
 *
 * @covers \Ibexa\Bundle\Core\Command\MaintenanceModeCommand
 */
final class MaintenanceModeCommandTest extends TestCase
{
    private const SITEACCESSES = [
        'site' => ['site_group', 'default'],
        'admin' => ['admin_group', 'default'],
        'b2b_site' => ['b2b_group', 'b2b'],
    ];

    private string $lockFile;

    /** @var array<array{string[], array<string, string>}> arguments and environment of each child run */
    private array $childRuns = [];

    /** @var array<string, ChildProcessResult> results of child runs, by the SiteAccess they run for */
    private array $childResults = [];

    protected function setUp(): void
    {
        $this->lockFile = (string)tempnam(sys_get_temp_dir(), 'ibexa-mm-lock-');
        $this->childRuns = [];
        $this->childResults = [];
    }

    protected function tearDown(): void
    {
        @unlink($this->lockFile);
    }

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
        $tester = $this->createTester($this->createServiceExpectingEnable($passedOptions));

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
        yield 'targets, window and secret' => [
            [
                '--target' => ['site', 'admin'],
                '--from' => '2030-01-01 02:00:00',
                '--until' => '2030-01-01 04:00:00',
                '--secret' => 'open-sesame-please',
            ],
            new MaintenanceModeOptions(
                ['site', 'admin'],
                new DateTimeImmutable('2030-01-01 02:00:00'),
                new DateTimeImmutable('2030-01-01 04:00:00'),
                'open-sesame-please'
            ),
        ];
        yield 'purge' => [['--purge' => true], new MaintenanceModeOptions(null, null, null, null, true)];
    }

    public function testEnableGeneratesAndPrintsTheSecretWhenGivenWithoutValue(): void
    {
        $passedOptions = null;
        $tester = $this->createTester($this->createServiceExpectingEnable($passedOptions));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--secret' => null]));
        self::assertNotNull($passedOptions);
        $secret = (string)$passedOptions->getSecret();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $secret);
        self::assertSame(1, substr_count($tester->getDisplay(), $secret), 'The secret is printed once.');
    }

    /**
     * B6: enable says what it replaced.
     */
    public function testEnableSaysWhatItReplaced(): void
    {
        $service = $this->createServiceWithStatus(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));
        $service->method('enable')->willReturn(new MaintenanceModeFlag(['admin'], null, new DateTimeImmutable('2030-01-01T04:00:00+00:00'), 'hash'));

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--target' => ['site']]));
        self::assertStringContainsString(
            'This replaced the maintenance previously stored: admin, from -, until 2030-01-01T04:00:00+00:00, bypass secret set.',
            $this->getDisplay($tester)
        );
    }

    /**
     * @dataProvider provideInvalidEnableInput
     *
     * @param array<string, mixed> $input
     */
    public function testEnableRejectsInvalidInputWithoutChangingAnything(
        array $input,
        string $expectedMessage
    ): void {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method('enable');

        $tester = $this->createTester($service);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable'] + $input));
        self::assertStringContainsString($expectedMessage, $this->getDisplay($tester));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public function provideInvalidEnableInput(): iterable
    {
        yield 'invalid date' => [['--from' => 'not a date'], '--from'];
        yield 'unknown target' => [['--target' => ['nope']], 'Unknown target(s): nope.'];
        yield 'secret with a comma' => [['--secret' => 'open,sesame-please'], 'cannot contain commas'];
        yield 'secret too short' => [['--secret' => 'short'], 'at least 16 characters'];
    }

    public function testSecretOptionDescriptionMentionsTheMinimumLength(): void
    {
        $command = $this->createCommand($this->createStub(MaintenanceModeServiceInterface::class));

        self::assertStringContainsString(
            'at least ' . MaintenanceModeService::MIN_SECRET_LENGTH . ' characters',
            $command->getDefinition()->getOption('secret')->getDescription()
        );
    }

    /**
     * B7: without the database, the error points to a maintenance page outside the application.
     */
    public function testDatabaseErrorsPointToAWebServerMaintenancePage(): void
    {
        $service = $this->createServiceWithStatus(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));
        $service->method('enable')->willThrowException(new RuntimeException('Connection refused'));

        $tester = $this->createTester($service);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable']));
        $display = $this->getDisplay($tester);
        self::assertStringContainsString('Connection refused', $display);
        self::assertStringContainsString('use a maintenance page at the web server or load balancer level', $display);
    }

    /**
     * @dataProvider provideDisableInput
     *
     * @param array<string, mixed> $input
     * @param string[]|null $expectedTargets
     */
    public function testDisablePassesTheTargets(
        array $input,
        ?array $expectedTargets
    ): void {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::once())->method('disable')->with($expectedTargets)->willReturn(true);
        $service->method('getStatus')->willReturn(new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE));

        self::assertSame(Command::SUCCESS, $this->createTester($service)->execute(['action' => 'disable'] + $input));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string[]|null}>
     */
    public function provideDisableInput(): iterable
    {
        yield 'everything' => [[], null];
        yield 'targets' => [['--target' => ['admin']], ['admin']];
    }

    /**
     * B8-B10: disable says when nothing changed, and what is left.
     *
     * @dataProvider provideDisableOutcomes
     *
     * @param array<string, mixed> $input
     */
    public function testDisableSaysWhatChanged(
        array $input,
        bool $changed,
        MaintenanceModeStatus $statusAfter,
        string $expectedText,
        ?string $unexpectedText
    ): void {
        $service = $this->createServiceWithStatus($statusAfter);
        $service->method('disable')->willReturn($changed);

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable'] + $input));
        self::assertStringContainsString($expectedText, $this->getDisplay($tester));
        if ($unexpectedText !== null) {
            self::assertStringNotContainsString($unexpectedText, $this->getDisplay($tester));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, MaintenanceModeStatus, string, string|null}>
     */
    public function provideDisableOutcomes(): iterable
    {
        $inactive = new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE);

        yield 'B8 nothing stored' => [[], false, $inactive, 'Nothing changed: no maintenance was stored.', null];
        yield 'B9 target not in maintenance' => [['--target' => ['site']], false, $inactive, 'Nothing changed: site was not in maintenance.', null];
        yield 'everything disabled' => [[], true, $inactive, 'Maintenance mode disabled.', 'Still'];
        yield 'B10 remaining targets are listed' => [
            ['--target' => ['admin']],
            true,
            new MaintenanceModeStatus(new MaintenanceModeFlag(['site']), MaintenanceModeFlag::STATE_ACTIVE),
            'Still active for: site.',
            null,
        ];
        yield 'remaining targets only scheduled' => [
            ['--target' => ['admin']],
            true,
            new MaintenanceModeStatus(new MaintenanceModeFlag(['site'], new DateTimeImmutable('2030-01-01')), MaintenanceModeFlag::STATE_SCHEDULED),
            'Still scheduled for: site.',
            null,
        ];
        yield 'remaining targets expired' => [
            ['--target' => ['admin']],
            true,
            new MaintenanceModeStatus(new MaintenanceModeFlag(['site'], null, new DateTimeImmutable('2020-01-01')), MaintenanceModeFlag::STATE_EXPIRED),
            'Maintenance mode disabled.',
            'Still',
        ];
    }

    /**
     * B12, C9.
     *
     * @dataProvider provideStatuses
     *
     * @param string[] $expectedTexts
     */
    public function testStatusOutput(
        MaintenanceModeStatus $status,
        bool $cacheConsistent,
        array $expectedTexts
    ): void {
        $service = $this->createServiceWithStatus($status);
        $service->method('isCacheConsistent')->willReturn($cacheConsistent);

        $tester = $this->createTester($service);

        $tester->execute(['action' => 'status']);
        $display = $this->getDisplay($tester);
        foreach ($expectedTexts as $expectedText) {
            self::assertStringContainsString($expectedText, $display);
        }
    }

    /**
     * @return iterable<string, array{MaintenanceModeStatus, bool, string[]}>
     */
    public function provideStatuses(): iterable
    {
        yield 'inactive' => [new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_INACTIVE), true, ['Maintenance mode is inactive.']];
        yield 'scheduled' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(['admin'], new DateTimeImmutable('2030-01-01T00:00:00+00:00')), MaintenanceModeFlag::STATE_SCHEDULED),
            true,
            ['Maintenance mode is scheduled.', 'admin', '2030-01-01T00:00:00+00:00'],
        ];
        yield 'active for all' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(null, null, null, 'hash'), MaintenanceModeFlag::STATE_ACTIVE),
            true,
            ['Maintenance mode is active.', 'all SiteAccesses', 'set'],
        ];
        yield 'unreadable' => [
            new MaintenanceModeStatus(null, MaintenanceModeStatus::STATE_UNREADABLE, 'Connection refused'),
            true,
            ['Unable to read the maintenance mode state, treated as no maintenance: Connection refused'],
        ];
        yield 'unknown target' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(['sitee']), MaintenanceModeFlag::STATE_ACTIVE),
            true,
            ['Unknown target(s), matching no SiteAccess: sitee.'],
        ];
        yield 'C9 cache copy differs' => [
            new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE),
            false,
            ['The cached copy of the state differs from the stored one'],
        ];
    }

    public function testStatusSkipsTheUnknownTargetWarningWhenSiteAccessesCannotBeListed(): void
    {
        $service = $this->createServiceWithStatus(new MaintenanceModeStatus(new MaintenanceModeFlag(['sitee']), MaintenanceModeFlag::STATE_ACTIVE));
        $failingSiteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $failingSiteAccessService->method('getAll')->willThrowException(new RuntimeException('Connection refused'));

        $tester = new CommandTester($this->createCommand($service, ['default'], new TargetResolver($failingSiteAccessService)));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'status']));
        self::assertStringNotContainsString('Unknown target', $tester->getDisplay());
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
    }

    /**
     * B1: one repository: changed in this process, no repository list.
     */
    public function testOneRepositoryRunsInThisProcess(): void
    {
        $passedOptions = null;
        $tester = $this->createTester($this->createServiceExpectingEnable($passedOptions));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable']));
        self::assertSame([], $this->childRuns);
        self::assertStringNotContainsString('epositor', $tester->getDisplay());
    }

    /**
     * B2, B4, B12: several repositories: one child per repository, named before anything is written.
     *
     * @dataProvider providePerRepositoryRuns
     *
     * @param array<string, mixed> $input
     * @param string[] $expectedSiteAccesses the SiteAccess each child runs for
     */
    public function testSeveralRepositoriesRunOneChildEach(
        array $input,
        array $expectedSiteAccesses,
        ?string $expectedText
    ): void {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method('enable');
        $service->expects(self::never())->method('disable');

        $tester = $this->createTester($service, ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute($input));
        self::assertSame(
            $expectedSiteAccesses,
            array_map(static fn (array $run): string => self::getOption($run[0], 'siteaccess') ?? '', $this->childRuns)
        );
        foreach ($this->childRuns as [$arguments]) {
            self::assertContains('--repository-child', $arguments);
        }

        if ($expectedText !== null) {
            self::assertStringContainsString($expectedText, $this->getDisplay($tester));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string[], string|null}>
     */
    public function providePerRepositoryRuns(): iterable
    {
        yield 'B2 enable everywhere' => [['action' => 'enable'], ['site', 'b2b_site'], 'Maintenance mode will be enabled in all repositories: default, b2b.'];
        yield 'B2 disable everywhere' => [['action' => 'disable'], ['site', 'b2b_site'], 'Maintenance mode will be disabled in all repositories: default, b2b.'];
        yield 'B12 status of every repository' => [['action' => 'status'], ['site', 'b2b_site'], 'Repository "b2b" (SiteAccess b2b_site)'];
        yield 'B4 target of one repository' => [
            ['action' => 'enable', '--target' => ['b2b_group']],
            ['b2b_site'],
            'Maintenance mode will be enabled in the repositories of the targets: b2b.',
        ];
        yield 'B4 targets of both repositories' => [['action' => 'enable', '--target' => ['admin', 'b2b_site']], ['site', 'b2b_site'], null];
    }

    public function testRepositoriesWithoutSiteAccessAreSkippedWithANote(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b', 'archive']);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable']));
        self::assertCount(2, $this->childRuns);
        self::assertStringContainsString('Skipped, as no SiteAccess uses them: archive.', $this->getDisplay($tester));
    }

    /**
     * B3: an explicit --siteaccess changes only its repository, in this process.
     */
    public function testExplicitSiteAccessRunsInThisProcessForItsRepository(): void
    {
        $passedOptions = null;
        $tester = $this->createTester($this->createServiceExpectingEnable($passedOptions), ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--siteaccess' => 'site']));
        self::assertSame([], $this->childRuns);
        self::assertStringContainsString('Only repository "default", of the SiteAccess given with --siteaccess, is used.', $this->getDisplay($tester));
    }

    /**
     * B5: a failing repository does not stop the others, and fails the run.
     */
    public function testFailureInOneRepositoryIsReportedAndFailsTheRun(): void
    {
        $this->childResults['site'] = new ChildProcessResult(1, '[ERROR] Connection refused');

        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable']));
        self::assertCount(2, $this->childRuns);
        $display = $this->getDisplay($tester);
        self::assertStringContainsString('Connection refused', $display);
        self::assertStringContainsString('Failed in: default. The other repositories were changed; run the command again to retry.', $display);
    }

    /**
     * B13-B15: one secret and one window for every repository; the secret only in the child's environment.
     */
    public function testChildrenGetTheSameResolvedWindowAndSecret(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--secret' => null, '--until' => '+2 hours']));
        self::assertCount(2, $this->childRuns);

        [[$firstArguments, $firstEnvironment], [$secondArguments, $secondEnvironment]] = $this->childRuns;

        $until = self::getOption($firstArguments, 'until');
        self::assertNotNull($until);
        self::assertSame($until, self::getOption($secondArguments, 'until'), 'Every repository gets the same end.');
        self::assertArrayNotHasKey('relative', date_parse($until), 'The end is passed as an absolute date.');

        $secret = $firstEnvironment[MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE] ?? null;
        self::assertNotNull($secret);
        self::assertSame($secret, $secondEnvironment[MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE] ?? null);
        foreach (array_merge($firstArguments, $secondArguments) as $argument) {
            self::assertStringNotContainsString($secret, $argument, 'The secret is never passed as an argument.');
        }

        self::assertSame(1, substr_count($tester->getDisplay(), $secret), 'The secret is printed once.');
    }

    /**
     * A child takes the secret from its environment and does not print it.
     */
    public function testChildReadsTheSecretFromItsEnvironment(): void
    {
        $passedOptions = null;
        $tester = $this->createTester($this->createServiceExpectingEnable($passedOptions), ['default', 'b2b']);

        putenv(MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE . '=open-sesame-please');
        try {
            self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--siteaccess' => 'site', '--repository-child' => true]));
        } finally {
            putenv(MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE);
        }

        self::assertNotNull($passedOptions);
        self::assertSame('open-sesame-please', $passedOptions->getSecret());
        self::assertStringNotContainsString('open-sesame-please', $tester->getDisplay());
    }

    /**
     * The options reach every child as given, the dates resolved to absolute ones.
     */
    public function testChildrenGetTheTargetsWindowAndPurge(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute([
            'action' => 'enable',
            '--target' => ['site', 'b2b_group'],
            '--from' => '2030-01-01T02:00:00+00:00',
            '--until' => '2030-01-01T04:00:00+00:00',
        ]));

        foreach ($this->childRuns as [$arguments]) {
            self::assertSame('enable', $arguments[0]);
            self::assertContains('--target=site', $arguments);
            self::assertContains('--target=b2b_group', $arguments);
            self::assertContains('--from=2030-01-01T02:00:00+00:00', $arguments);
            self::assertContains('--until=2030-01-01T04:00:00+00:00', $arguments);
            self::assertNotContains('--purge', $arguments);
        }
    }

    public function testChildrenGetThePurgeOption(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', '--purge' => true]));
        self::assertCount(2, $this->childRuns);
        foreach ($this->childRuns as [$arguments]) {
            self::assertContains('--purge', $arguments);
        }
    }

    /**
     * A secret in the parent's environment must not reach a child of a run without --secret.
     */
    public function testChildrenOfARunWithoutSecretGetNoSecret(): void
    {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable']));
        foreach ($this->childRuns as [, $environment]) {
            self::assertSame([MaintenanceModeCommand::SECRET_ENVIRONMENT_VARIABLE => false], $environment);
        }
    }

    /**
     * An invalid window fails once, before any repository is changed.
     *
     * @dataProvider provideInvalidWindows
     *
     * @param array<string, mixed> $input
     */
    public function testInvalidWindowFailsBeforeAnyChild(
        array $input,
        string $expectedMessage
    ): void {
        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--secret' => null] + $input));
        self::assertSame([], $this->childRuns);
        self::assertStringContainsString($expectedMessage, $this->getDisplay($tester));
        self::assertStringNotContainsString('Bypass secret', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public function provideInvalidWindows(): iterable
    {
        yield 'until in the past' => [['--until' => '-1 hour'], 'The "until" date must be in the future.'];
        yield 'until before from' => [['--from' => '+2 hours', '--until' => '+1 hour'], 'must be later than the "from" date'];
        yield 'purge with a future start' => [['--from' => '+1 hour', '--purge' => true], 'cannot be combined with a future "from" date'];
    }

    /**
     * When every repository fails, nothing was stored: no secret is printed, and the message says so.
     */
    public function testFailureInEveryRepository(): void
    {
        $this->childResults['site'] = new ChildProcessResult(1, '[ERROR] Connection refused');
        $this->childResults['b2b_site'] = new ChildProcessResult(1, '[ERROR] Connection refused');

        $tester = $this->createTester($this->createStub(MaintenanceModeServiceInterface::class), ['default', 'b2b']);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--secret' => null]));
        self::assertStringContainsString('Failed in every repository: nothing was changed.', $this->getDisplay($tester));
        self::assertStringNotContainsString('Bypass secret', $tester->getDisplay());
    }

    /**
     * With --siteaccess, targets that are all in another repository would replace the maintenance running here.
     */
    public function testExplicitSiteAccessRejectsTargetsOfAnotherRepository(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method('enable');

        $tester = $this->createTester($service, ['default', 'b2b']);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', '--siteaccess' => 'site', '--target' => ['b2b_site']]));
        self::assertStringContainsString('None of the targets is a SiteAccess of repository "default"', $this->getDisplay($tester));
    }

    public function testStatusSaysWhenTheCachedCopyCannotBeCompared(): void
    {
        $service = $this->createServiceWithStatus(new MaintenanceModeStatus(new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE));
        $service->method('isCacheConsistent')->willThrowException(new RuntimeException('Connection refused'));

        $tester = $this->createTester($service);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'status']));
        self::assertStringContainsString('Unable to compare the cached copy with the stored state: Connection refused', $this->getDisplay($tester));
    }

    /**
     * A lock file owned by another user is still locked through a read-only handle.
     */
    public function testReadOnlyLockFileStillStopsASecondRun(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method('enable');

        chmod($this->lockFile, 0444);
        $handle = fopen($this->lockFile, 'r');
        self::assertNotFalse($handle);
        flock($handle, LOCK_EX);

        try {
            self::assertSame(Command::FAILURE, $this->createTester($service)->execute(['action' => 'enable']));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            chmod($this->lockFile, 0644);
        }
    }

    public function testUnopenableLockFileIsReported(): void
    {
        $passedOptions = null;
        $tester = new CommandTester($this->createCommand($this->createServiceExpectingEnable($passedOptions), ['default'], null, '/nonexistent-directory/maintenance-mode.lock'));

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable']));
        self::assertStringContainsString('this run is not protected against another one on this host', $this->getDisplay($tester));
    }

    /**
     * B17: a second run on the same host stops while the first one holds the lock.
     */
    public function testSecondRunStopsWhileTheFirstHoldsTheLock(): void
    {
        $service = $this->createMock(MaintenanceModeServiceInterface::class);
        $service->expects(self::never())->method('enable');

        $handle = fopen($this->lockFile, 'c');
        self::assertNotFalse($handle);
        flock($handle, LOCK_EX);

        try {
            $tester = $this->createTester($service);

            self::assertSame(Command::FAILURE, $tester->execute(['action' => 'enable']));
            self::assertStringContainsString('Another ibexa:maintenance-mode run is in progress on this host.', $this->getDisplay($tester));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param string[] $repositories
     */
    private function createTester(
        MaintenanceModeServiceInterface $service,
        array $repositories = ['default']
    ): CommandTester {
        return new CommandTester($this->createCommand($service, $repositories));
    }

    /**
     * @param string[] $repositories
     */
    private function createCommand(
        MaintenanceModeServiceInterface $service,
        array $repositories = ['default'],
        ?TargetResolver $targetResolver = null,
        ?string $lockFile = null
    ): MaintenanceModeCommand {
        $siteAccessService = $this->createSiteAccessService();

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static fn (string $name, ?string $namespace = null, ?string $scope = null): ?string => self::SITEACCESSES[(string)$scope][1] ?? null
        );

        $repositoryConfigurationProvider = $this->createStub(RepositoryConfigurationProvider::class);
        $repositoryConfigurationProvider->method('getCurrentRepositoryAlias')->willReturn('default');
        $repositoryConfigurationProvider->method('getDefaultRepositoryAlias')->willReturn('default');

        $runner = $this->createStub(ChildProcessRunnerInterface::class);
        $runner->method('run')->willReturnCallback(function (
            array $arguments,
            array $environment
        ): ChildProcessResult {
            $this->childRuns[] = [$arguments, $environment];

            return $this->childResults[self::getOption($arguments, 'siteaccess') ?? ''] ?? new ChildProcessResult(0, '[OK] Done.');
        });

        $command = new MaintenanceModeCommand(
            $service,
            $targetResolver ?? new TargetResolver($siteAccessService),
            new RepositoryResolver($siteAccessService, $configResolver, $repositoryConfigurationProvider),
            $runner,
            array_fill_keys($repositories, []),
            $lockFile ?? $this->lockFile
        );
        // Added to every command by the application, see ConsoleCommandListener.
        $command->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));

        return $command;
    }

    private function createSiteAccessService(): SiteAccessServiceInterface
    {
        $siteAccesses = [];
        foreach (self::SITEACCESSES as $name => [$group]) {
            $siteAccess = new SiteAccess($name);
            $siteAccess->groups = [new SiteAccessGroup($group)];
            $siteAccesses[] = $siteAccess;
        }

        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willReturn($siteAccesses);

        return $siteAccessService;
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
            static function (MaintenanceModeOptions $options) use (&$passedOptions): ?MaintenanceModeFlag {
                $passedOptions = $options;

                return null;
            }
        );

        return $service;
    }

    /**
     * @return MaintenanceModeServiceInterface&Stub
     */
    private function createServiceWithStatus(MaintenanceModeStatus $status): MaintenanceModeServiceInterface
    {
        $service = $this->createStub(MaintenanceModeServiceInterface::class);
        $service->method('getStatus')->willReturn($status);

        return $service;
    }

    /**
     * The output without the line breaks SymfonyStyle adds to long blocks.
     */
    private function getDisplay(CommandTester $tester): string
    {
        return (string)preg_replace('/\s*\n\s*(?:! |\[[A-Z]+\] )?\s*/', ' ', $tester->getDisplay());
    }

    /**
     * @param string[] $arguments
     */
    private static function getOption(
        array $arguments,
        string $name
    ): ?string {
        foreach ($arguments as $argument) {
            if (strpos($argument, '--' . $name . '=') === 0) {
                return substr($argument, strlen($name) + 3);
            }
        }

        return null;
    }
}
