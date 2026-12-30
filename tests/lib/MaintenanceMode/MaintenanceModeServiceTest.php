<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeChangedEvent;
use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeState;
use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The state model of the Setting storage: see the description of ibexa/core#1037.
 *
 * @covers \Ibexa\Core\MaintenanceMode\MaintenanceModeService
 */
final class MaintenanceModeServiceTest extends TestCase
{
    use TargetResolverFactoryTrait;
    use ValidatorFactoryTrait;

    private const NOW = '2026-12-20 12:00:00';

    /** @var MaintenanceModeChangedEvent[] */
    private array $dispatchedEvents = [];

    private InMemoryStorage $storage;

    protected function setUp(): void
    {
        $this->dispatchedEvents = [];
        $this->storage = new InMemoryStorage();
    }

    /**
     * Rows A1-A8 for the SiteAccess "site" (group "site_group").
     *
     * @dataProvider provideFlagsForSite
     */
    public function testFindActiveFlag(
        InMemoryStorage $storage,
        bool $expectActive
    ): void {
        $this->storage = $storage;

        $flag = $this->createService()->findActiveFlag($this->createSiteAccess('site', 'site_group'));

        self::assertSame($expectActive ? $storage->getFlag() : null, $flag);
    }

    /**
     * @return iterable<string, array{InMemoryStorage, bool}>
     */
    public function provideFlagsForSite(): iterable
    {
        $stored = static fn (?array $targets, ?string $from = null, ?string $until = null): InMemoryStorage => new InMemoryStorage(
            new MaintenanceModeFlag($targets, self::date($from), self::date($until))
        );

        yield 'A1 nothing stored' => [new InMemoryStorage(), false];
        yield 'A2 all SiteAccesses' => [$stored(null), true];
        yield 'A2 by name' => [$stored(['site']), true];
        yield 'A2 by group' => [$stored(['site_group']), true];
        yield 'A3 other SiteAccesses only' => [$stored(['admin', 'admin_group']), false];
        yield 'A4 scheduled' => [$stored(null, '2026-12-21'), false];
        yield 'A5 expired' => [$stored(null, null, '2026-12-19'), false];
        yield 'A6 starts exactly now' => [$stored(null, self::NOW), true];
        yield 'A6 ends exactly now' => [$stored(null, null, self::NOW), false];
        yield 'A8 unreadable, fails open' => [InMemoryStorage::unreadable(), false];
    }

    /**
     * @dataProvider provideStatusCases
     */
    public function testGetStatus(
        InMemoryStorage $storage,
        string $expectedState
    ): void {
        $this->storage = $storage;

        $status = $this->createService()->getStatus();

        self::assertSame($expectedState, $status->getState());
        self::assertSame($storage->getFlag(), $status->getFlag());
    }

    /**
     * @return iterable<string, array{InMemoryStorage, string}>
     */
    public function provideStatusCases(): iterable
    {
        yield 'nothing stored' => [new InMemoryStorage(), MaintenanceModeState::INACTIVE];
        yield 'active' => [new InMemoryStorage(new MaintenanceModeFlag()), MaintenanceModeState::ACTIVE];
        yield 'scheduled' => [new InMemoryStorage(new MaintenanceModeFlag(null, new DateTimeImmutable('2026-12-21'))), MaintenanceModeState::SCHEDULED];
        yield 'expired' => [new InMemoryStorage(new MaintenanceModeFlag(null, null, new DateTimeImmutable('2026-12-19'))), MaintenanceModeState::EXPIRED];
        yield 'unreadable' => [InMemoryStorage::unreadable(), MaintenanceModeState::UNREADABLE];
    }

    public function testUnreadableStateIsLoggedAsWarningWithItsReason(): void
    {
        $this->storage = InMemoryStorage::unreadable('Connection refused');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('Connection refused'));

        $status = $this->createService($logger)->getStatus();

        self::assertSame('Connection refused', $status->getError());
        self::assertFalse($status->isActive());
    }

    /**
     * @dataProvider provideValidEnableOptions
     */
    public function testEnableStoresTheFlagAndDispatchesTheEvent(MaintenanceModeOptions $options): void
    {
        $this->createService()->enable($options);

        $written = $this->storage->getFlag();
        $secret = $options->getSecret();
        self::assertNotNull($written);
        self::assertSame($options->getTargets(), $written->getTargets());
        self::assertEquals($options->getFrom(), $written->getFrom());
        self::assertEquals($options->getUntil(), $written->getUntil());
        self::assertSame($secret !== null ? $this->createTokenManager()->hashToken($secret) : null, $written->getSecretHash());

        self::assertCount(1, $this->dispatchedEvents);
        $event = $this->dispatchedEvents[0];
        self::assertNull($event->getPrevious());
        $current = $event->getCurrent();
        self::assertNotNull($current);
        self::assertSame($options->getTargets(), $current->getTargets());
        self::assertEquals($options->getFrom(), $current->getFrom());
        self::assertEquals($options->getUntil(), $current->getUntil());
        self::assertSame($options->shouldPurge(), $event->shouldPurge());
    }

    /**
     * @return iterable<string, array{MaintenanceModeOptions}>
     */
    public function provideValidEnableOptions(): iterable
    {
        yield 'target, end, secret and purge' => [
            new MaintenanceModeOptions(['admin'], null, new DateTimeImmutable('2026-12-20 14:00:00'), 'open-sesame-please', true),
        ];
        yield 'all SiteAccesses, no secret' => [new MaintenanceModeOptions()];
        yield 'secret of the minimum length' => [
            new MaintenanceModeOptions(null, null, null, str_repeat('a', MaintenanceModeOptions::MIN_SECRET_LENGTH)),
        ];
        yield 'secret with an inner space' => [new MaintenanceModeOptions(null, null, null, 'open sesame please')];
        yield 'purge with a start in the past' => [
            new MaintenanceModeOptions(null, new DateTimeImmutable('2026-12-19'), null, null, true),
        ];
    }

    /**
     * B6: enable replaces the stored flag, returns it and tells listeners what it replaced.
     *
     * @dataProvider provideReplacedStates
     */
    public function testEnableReturnsTheReplacedFlag(
        InMemoryStorage $storage,
        bool $expectReplaced
    ): void {
        $previous = $storage->getFlag();
        $this->storage = $storage;

        $result = $this->createService()->enable(new MaintenanceModeOptions(['site']));

        self::assertTrue($result->isChanged());
        self::assertSame($expectReplaced ? $previous : null, $result->getReplaced());
        self::assertNotNull($this->storage->getFlag());
        self::assertSame(['site'], $this->storage->getFlag()->getTargets());

        self::assertCount(1, $this->dispatchedEvents);
        $eventPrevious = $this->dispatchedEvents[0]->getPrevious();
        self::assertSame($expectReplaced ? ['admin'] : null, $eventPrevious !== null ? $eventPrevious->getTargets() : null);
    }

    /**
     * @return iterable<string, array{InMemoryStorage, bool}>
     */
    public function provideReplacedStates(): iterable
    {
        yield 'nothing stored' => [new InMemoryStorage(), false];
        yield 'previous flag' => [new InMemoryStorage(new MaintenanceModeFlag(['admin'])), true];
        yield 'unreadable value is overwritten' => [InMemoryStorage::unreadable(), false];
    }

    /**
     * Enabling what is already stored writes nothing and dispatches nothing, unless a purge is asked for.
     *
     * @dataProvider provideRepeatedEnables
     */
    public function testEnableSkipsUnchangedMaintenance(
        MaintenanceModeFlag $stored,
        MaintenanceModeOptions $options,
        bool $expectChanged
    ): void {
        $this->storage = new InMemoryStorage($stored);

        $result = $this->createService()->enable($options);

        self::assertSame($expectChanged, $result->isChanged());
        self::assertSame($stored, $result->getReplaced());
        self::assertSame($expectChanged, $this->storage->getFlag() !== $stored, 'The flag is written only when something changed.');
        self::assertCount($expectChanged ? 1 : 0, $this->dispatchedEvents);
    }

    /**
     * @return iterable<string, array{MaintenanceModeFlag, MaintenanceModeOptions, bool}>
     */
    public function provideRepeatedEnables(): iterable
    {
        $until = new DateTimeImmutable('2026-12-20 14:00:00');

        yield 'same maintenance' => [new MaintenanceModeFlag(['site', 'admin'], null, $until), new MaintenanceModeOptions(['site', 'admin'], null, $until), false];
        yield 'same targets in another order' => [new MaintenanceModeFlag(['site', 'admin']), new MaintenanceModeOptions(['admin', 'site']), false];
        yield 'same end in another time zone' => [
            new MaintenanceModeFlag(null, null, $until),
            new MaintenanceModeOptions(null, null, new DateTimeImmutable('2026-12-20 15:00:00+01:00')),
            false,
        ];
        yield 'same maintenance with a purge' => [new MaintenanceModeFlag(), new MaintenanceModeOptions(null, null, null, null, true), true];
        $secretHash = $this->createTokenManager()->hashToken('open-sesame-please');
        yield 'same secret' => [new MaintenanceModeFlag(null, null, null, $secretHash), new MaintenanceModeOptions(null, null, null, 'open-sesame-please'), false];
        yield 'other secret' => [new MaintenanceModeFlag(null, null, null, $secretHash), new MaintenanceModeOptions(null, null, null, 'another-secret-please'), true];
        yield 'secret removed' => [new MaintenanceModeFlag(null, null, null, $secretHash), new MaintenanceModeOptions(), true];
        yield 'other end' => [new MaintenanceModeFlag(null, null, $until), new MaintenanceModeOptions(null, null, $until->modify('+1 hour')), true];
        yield 'other targets' => [new MaintenanceModeFlag(['site']), new MaintenanceModeOptions(['admin']), true];
    }

    /**
     * Enabling for all SiteAccesses needs no SiteAccess list (Site Factory reads it from the database).
     */
    public function testEnableForAllNeedsNoSiteAccessList(): void
    {
        $this->createService(null, $this->createTargetResolverWithoutSiteAccessList())->enable(new MaintenanceModeOptions());

        self::assertNotNull($this->storage->getFlag());
    }

    public function testEnableWithTargetsFailsClearlyWithoutSiteAccessList(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to list the SiteAccesses');

        $this->createService(null, $this->createTargetResolverWithoutSiteAccessList())
            ->enable(new MaintenanceModeOptions(['site']));
    }

    /**
     * @dataProvider provideInvalidEnableOptions
     */
    public function testEnableRejectsInvalidOptions(
        MaintenanceModeOptions $options,
        string $message
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            $this->createService()->enable($options);
        } finally {
            self::assertNull($this->storage->getFlag());
            self::assertSame([], $this->dispatchedEvents);
        }
    }

    /**
     * @return iterable<string, array{MaintenanceModeOptions, string}>
     */
    public function provideInvalidEnableOptions(): iterable
    {
        yield 'unknown target' => [new MaintenanceModeOptions(['nope']), 'nope'];
        yield 'until before from' => [
            new MaintenanceModeOptions(null, new DateTimeImmutable('2026-12-22'), new DateTimeImmutable('2026-12-21')),
            'later than',
        ];
        yield 'until in the past' => [new MaintenanceModeOptions(null, null, new DateTimeImmutable('2026-12-19')), 'in the future'];
        yield 'purge with future from' => [
            new MaintenanceModeOptions(null, new DateTimeImmutable('2026-12-21'), null, null, true),
            'cannot be combined',
        ];
        yield 'secret too short' => [
            new MaintenanceModeOptions(null, null, null, str_repeat('a', MaintenanceModeOptions::MIN_SECRET_LENGTH - 1)),
            'at least 16 characters',
        ];
        yield 'empty secret' => [new MaintenanceModeOptions(null, null, null, ''), 'at least 16 characters'];
        yield 'secret with a comma' => [new MaintenanceModeOptions(null, null, null, 'open,sesame-please'), 'cannot contain commas'];
        yield 'secret with surrounding whitespace' => [new MaintenanceModeOptions(null, null, null, ' open-sesame-please'), 'whitespace'];
        yield 'secret with trailing whitespace' => [new MaintenanceModeOptions(null, null, null, "open-sesame-please\n"), 'whitespace'];
    }

    /**
     * B8-B10: what disabling leaves behind, whether it counts as a change, and what listeners are told.
     *
     * @dataProvider provideDisableCases
     *
     * @param string[]|null $disabled null disables everything
     * @param string[]|null $expectedRemaining targets left stored, null when nothing is left
     */
    public function testDisable(
        InMemoryStorage $storage,
        ?array $disabled,
        bool $expectChanged,
        ?array $expectedRemaining
    ): void {
        $stored = $storage->getFlag();
        $this->storage = $storage;

        $changed = $this->createService()->disable($disabled);

        self::assertSame($expectChanged, $changed);
        $remaining = $this->storage->getFlag();
        self::assertSame($expectedRemaining, $remaining !== null ? $remaining->getTargets() : null);

        self::assertCount($expectChanged ? 1 : 0, $this->dispatchedEvents, 'An event is dispatched only when something changed.');
        if ($expectChanged) {
            $event = $this->dispatchedEvents[0];
            self::assertEquals($stored !== null ? $stored->toWindow() : null, $event->getPrevious());
            self::assertEquals($remaining !== null ? $remaining->toWindow() : null, $event->getCurrent());
            self::assertFalse($event->shouldPurge());
        }
    }

    /**
     * @return iterable<string, array{InMemoryStorage, string[]|null, bool, string[]|null}>
     */
    public function provideDisableCases(): iterable
    {
        yield 'B8 everything' => [new InMemoryStorage(new MaintenanceModeFlag(['site'])), null, true, null];
        yield 'B8 everything, unreadable value is removed' => [InMemoryStorage::unreadable(), null, true, null];
        yield 'B8 everything, nothing stored' => [new InMemoryStorage(), null, false, null];
        yield 'B9 one target, nothing stored' => [new InMemoryStorage(), ['site'], false, null];
        yield 'B9 target that was not in maintenance' => [new InMemoryStorage(new MaintenanceModeFlag(['admin'])), ['site'], false, ['admin']];
        yield 'B10 one SiteAccess out of all' => [new InMemoryStorage(new MaintenanceModeFlag()), ['admin'], true, ['site', 'site_fr']];
        yield 'B10 group out of all' => [new InMemoryStorage(new MaintenanceModeFlag()), ['site_group'], true, ['admin']];
        yield 'one SiteAccess out of a group' => [new InMemoryStorage(new MaintenanceModeFlag(['site_group'])), ['site_fr'], true, ['site']];
        yield 'last remaining target' => [new InMemoryStorage(new MaintenanceModeFlag(['admin'])), ['admin'], true, null];
        yield 'every SiteAccess of the group listed' => [new InMemoryStorage(new MaintenanceModeFlag(['site_group'])), ['site', 'site_fr'], true, null];
    }

    /**
     * B10 with several repositories: narrowing keeps only the SiteAccesses of this repository ("admin" is in another
     * one), so disabling the last of them removes the flag.
     *
     * @dataProvider provideNarrowingInOneOfSeveralRepositories
     *
     * @param string[]|null $stored
     * @param string[] $disabled
     * @param string[]|null $expectedRemaining
     */
    public function testNarrowingOnlyCountsTheSiteAccessesOfThisRepository(
        ?array $stored,
        array $disabled,
        bool $expectChanged,
        ?array $expectedRemaining
    ): void {
        $this->storage = new InMemoryStorage(new MaintenanceModeFlag($stored));

        $changed = $this->createService(null, $this->createTargetResolver(['admin' => 'b2b']))->disable($disabled);

        self::assertSame($expectChanged, $changed);
        $remaining = $this->storage->getFlag();
        self::assertSame($expectedRemaining, $remaining !== null ? $remaining->getTargets() : null);
    }

    /**
     * @return iterable<string, array{string[]|null, string[], bool, string[]|null}>
     */
    public function provideNarrowingInOneOfSeveralRepositories(): iterable
    {
        yield 'all, minus one: the other SiteAccess of this repository is left' => [null, ['site'], true, ['site_fr']];
        yield 'all, minus every SiteAccess of this repository: removed' => [null, ['site_group'], true, null];
        yield 'a SiteAccess of another repository: nothing changes here' => [null, ['admin'], false, null];
        yield 'stored targets of both repositories, minus the ones of this repository: removed' => [['site_group', 'admin'], ['site', 'site_fr'], true, null];
    }

    /**
     * B11: a value that cannot be read cannot be narrowed to some targets.
     */
    public function testDisableTargetsOfUnreadableStateAsksToDisableEverything(): void
    {
        $this->storage = InMemoryStorage::unreadable();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Disable it entirely (without targets) instead.');

        $this->createService()->disable(['site']);
    }

    /**
     * @dataProvider provideInvalidDisableTargets
     *
     * @param string[] $targets
     */
    public function testDisableRejectsInvalidTargets(
        array $targets,
        string $message
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->createService()->disable($targets);
    }

    /**
     * @return iterable<string, array{string[], string}>
     */
    public function provideInvalidDisableTargets(): iterable
    {
        yield 'unknown target' => [['nope'], 'nope'];
        yield 'empty list' => [[], 'use null for all'];
    }

    private function createService(
        ?LoggerInterface $logger = null,
        ?TargetResolver $targetResolver = null
    ): MaintenanceModeService {
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MaintenanceModeChangedEvent::class, function (MaintenanceModeChangedEvent $event): void {
            $this->dispatchedEvents[] = $event;
        });

        return new MaintenanceModeService(
            $this->storage,
            $targetResolver ?? $this->createTargetResolver(),
            $this->createTokenManager(),
            self::createValidator($clock),
            $clock,
            $dispatcher,
            $logger ?? new NullLogger()
        );
    }

    private function createTokenManager(): BypassTokenManager
    {
        return new BypassTokenManager('secret');
    }

    private function createSiteAccess(
        string $name,
        string $group
    ): SiteAccess {
        $siteAccess = new SiteAccess($name);
        $siteAccess->groups = [new SiteAccessGroup($group)];

        return $siteAccess;
    }

    private static function date(?string $value): ?DateTimeImmutable
    {
        return $value !== null ? new DateTimeImmutable($value) : null;
    }
}
