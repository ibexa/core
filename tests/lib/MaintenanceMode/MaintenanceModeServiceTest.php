<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeDisabledEvent;
use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeEnabledEvent;
use Ibexa\Core\MaintenanceMode\BypassTokenManager;
use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use Ibexa\Core\MaintenanceMode\Storage\ReadableStorageInterface;
use Ibexa\Core\MaintenanceMode\Storage\StorageInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @covers \Ibexa\Core\MaintenanceMode\MaintenanceModeService
 */
final class MaintenanceModeServiceTest extends TestCase
{
    use TargetResolverFactoryTrait;

    private const NOW = '2026-12-20 12:00:00';

    /** @var array<MaintenanceModeEnabledEvent|MaintenanceModeDisabledEvent> */
    private array $dispatchedEvents = [];

    private StorageInterface $fileStorage;

    private StorageInterface $settingStorage;

    private ?MaintenanceModeFlag $effectiveFlag = null;

    protected function setUp(): void
    {
        $this->dispatchedEvents = [];
        $this->effectiveFlag = null;
        $this->fileStorage = $this->createStub(StorageInterface::class);
        $this->settingStorage = $this->createStub(StorageInterface::class);
    }

    /**
     * @dataProvider provideStatusCases
     */
    public function testGetStatus(
        ?MaintenanceModeFlag $flag,
        string $expectedState
    ): void {
        $this->effectiveFlag = $flag;

        $status = $this->createService()->getStatus();

        self::assertSame($expectedState, $status->getState());
        self::assertSame($flag, $status->getFlag());
    }

    /**
     * @return iterable<string, array{MaintenanceModeFlag|null, string}>
     */
    public function provideStatusCases(): iterable
    {
        yield 'nothing stored' => [null, MaintenanceModeStatus::STATE_INACTIVE];
        yield 'active' => [new MaintenanceModeFlag(), MaintenanceModeFlag::STATE_ACTIVE];
        yield 'scheduled' => [new MaintenanceModeFlag([], new DateTimeImmutable('2026-12-21')), MaintenanceModeFlag::STATE_SCHEDULED];
        yield 'expired' => [new MaintenanceModeFlag([], null, new DateTimeImmutable('2026-12-19')), MaintenanceModeFlag::STATE_EXPIRED];
    }

    /**
     * @dataProvider provideActiveFlagCases
     */
    public function testFindActiveFlag(
        ?MaintenanceModeFlag $flag,
        string $siteAccess,
        bool $expectActive
    ): void {
        $this->effectiveFlag = $flag;

        $found = $this->createService()->findActiveFlag(new SiteAccess($siteAccess));

        self::assertSame($expectActive ? $flag : null, $found);
    }

    /**
     * @return iterable<string, array{MaintenanceModeFlag|null, string, bool}>
     */
    public function provideActiveFlagCases(): iterable
    {
        yield 'nothing stored' => [null, 'site', false];
        yield 'all siteaccesses' => [new MaintenanceModeFlag(), 'site', true];
        yield 'targeted siteaccess' => [new MaintenanceModeFlag(['site']), 'site', true];
        yield 'other siteaccess' => [new MaintenanceModeFlag(['admin']), 'site', false];
        yield 'scheduled' => [new MaintenanceModeFlag([], new DateTimeImmutable('2026-12-21')), 'site', false];
        yield 'expired' => [new MaintenanceModeFlag([], null, new DateTimeImmutable('2026-12-19')), 'site', false];
    }

    /**
     * @dataProvider provideValidEnableOptions
     */
    public function testEnableWritesTheFlagAndDispatchesTheEvent(MaintenanceModeOptions $options): void
    {
        $written = null;
        $writtenStorage = $this->createMock(StorageInterface::class);
        $writtenStorage->expects(self::once())->method('write')->willReturnCallback(
            static function (MaintenanceModeFlag $flag) use (&$written): void {
                $written = $flag;
            }
        );
        $untouchedStorage = $this->createMock(StorageInterface::class);
        $untouchedStorage->expects(self::never())->method('write');

        $this->fileStorage = $options->useLockFile() ? $writtenStorage : $untouchedStorage;
        $this->settingStorage = $options->useLockFile() ? $untouchedStorage : $writtenStorage;

        $this->createService()->enable($options);

        $secret = $options->getSecret();
        self::assertNotNull($written);
        self::assertSame($options->getTargets(), $written->getTargets());
        self::assertEquals($options->getFrom(), $written->getFrom());
        self::assertEquals($options->getUntil(), $written->getUntil());
        self::assertSame($secret !== null ? $this->createTokenManager()->hashToken($secret) : null, $written->getSecretHash());
        self::assertSame(
            $options->useLockFile() ? MaintenanceModeFlag::SOURCE_FILE : MaintenanceModeFlag::SOURCE_SETTING,
            $written->getSource()
        );

        self::assertCount(1, $this->dispatchedEvents);
        $event = $this->dispatchedEvents[0];
        self::assertInstanceOf(MaintenanceModeEnabledEvent::class, $event);
        self::assertSame($options->getTargets(), $event->getTargets());
        self::assertSame($options->shouldPurge(), $event->shouldPurge());
    }

    /**
     * @return iterable<string, array{MaintenanceModeOptions}>
     */
    public function provideValidEnableOptions(): iterable
    {
        yield 'setting with target, end, secret and purge' => [
            new MaintenanceModeOptions(['admin'], null, new DateTimeImmutable('2026-12-20 14:00:00'), 'open-sesame-please', false, true),
        ];
        yield 'lock file' => [new MaintenanceModeOptions([], null, null, null, true)];
        yield 'without secret' => [new MaintenanceModeOptions()];
        yield 'secret of the minimum length' => [
            new MaintenanceModeOptions([], null, null, str_repeat('a', MaintenanceModeService::MIN_SECRET_LENGTH)),
        ];
        yield 'purge with a start in the past' => [
            new MaintenanceModeOptions([], new DateTimeImmutable('2026-12-19'), null, null, false, true),
        ];
    }

    /**
     * @dataProvider provideInvalidEnableOptions
     */
    public function testEnableRejectsInvalidOptions(
        MaintenanceModeOptions $options,
        string $message
    ): void {
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->expects(self::never())->method('write');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->createService()->enable($options);
    }

    /**
     * @return iterable<string, array{MaintenanceModeOptions, string}>
     */
    public function provideInvalidEnableOptions(): iterable
    {
        yield 'unknown target' => [new MaintenanceModeOptions(['nope']), 'nope'];
        yield 'until before from' => [
            new MaintenanceModeOptions([], new DateTimeImmutable('2026-12-22'), new DateTimeImmutable('2026-12-21')),
            'later than',
        ];
        yield 'until in the past' => [new MaintenanceModeOptions([], null, new DateTimeImmutable('2026-12-19')), 'in the future'];
        yield 'purge with future from' => [
            new MaintenanceModeOptions([], new DateTimeImmutable('2026-12-21'), null, null, false, true),
            'cannot be combined',
        ];
        yield 'secret too short' => [
            new MaintenanceModeOptions([], null, null, str_repeat('a', MaintenanceModeService::MIN_SECRET_LENGTH - 1)),
            'at least 16 characters',
        ];
        yield 'empty secret' => [new MaintenanceModeOptions([], null, null, ''), 'at least 16 characters'];
    }

    /**
     * @dataProvider provideDisableCases
     *
     * @param string[]|null $storedTargets null when nothing is stored
     * @param string[] $disabled
     * @param string[]|null $expectedRemaining targets written back, null when nothing is written
     * @param string[]|null $expectedEventTargets null when no event is dispatched
     */
    public function testDisable(
        ?array $storedTargets,
        array $disabled,
        bool $expectDelete,
        ?array $expectedRemaining,
        ?array $expectedEventTargets
    ): void {
        $written = null;
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->method('read')->willReturn(
            $storedTargets !== null ? new MaintenanceModeFlag($storedTargets) : null
        );
        $this->settingStorage->expects($expectDelete ? self::once() : self::never())->method('delete');
        $this->settingStorage->expects($expectedRemaining !== null ? self::once() : self::never())->method('write')
            ->willReturnCallback(static function (MaintenanceModeFlag $flag) use (&$written): void {
                $written = $flag;
            });

        $this->createService()->disable($disabled);

        self::assertSame($expectedRemaining, $written !== null ? $written->getTargets() : null);
        self::assertSame(
            $expectedEventTargets,
            $this->dispatchedEvents !== [] ? $this->dispatchedEvents[0]->getTargets() : null
        );
    }

    /**
     * @return iterable<string, array{string[]|null, string[], bool, string[]|null, string[]|null}>
     */
    public function provideDisableCases(): iterable
    {
        yield 'everything' => [['site'], [], true, null, []];
        yield 'nothing stored' => [null, ['site'], false, null, null];
        yield 'one siteaccess out of all' => [[], ['admin'], false, ['site', 'site_fr'], ['admin']];
        yield 'group out of all' => [[], ['site_group'], false, ['admin'], ['site_group']];
        yield 'one siteaccess out of a group' => [['site_group'], ['site_fr'], false, ['site'], ['site_fr']];
        yield 'last remaining target' => [['admin'], ['admin'], true, null, ['admin']];
        yield 'everything listed' => [['site_group'], ['site', 'site_fr'], true, null, ['site', 'site_fr']];
    }

    public function testDisableRejectsUnknownTargets(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService()->disable(['nope']);
    }

    public function testDisableWithFileOptionActsOnTheLockFile(): void
    {
        $this->fileStorage = $this->createMock(StorageInterface::class);
        $this->fileStorage->method('read')->willReturn(new MaintenanceModeFlag());
        $this->fileStorage->expects(self::once())->method('delete');

        $this->createService()->disable([], true);
    }

    private function createService(): MaintenanceModeService
    {
        $readStorage = $this->createStub(ReadableStorageInterface::class);
        $readStorage->method('read')->willReturn($this->effectiveFlag);

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MaintenanceModeEnabledEvent::class, function (MaintenanceModeEnabledEvent $event): void {
            $this->dispatchedEvents[] = $event;
        });
        $dispatcher->addListener(MaintenanceModeDisabledEvent::class, function (MaintenanceModeDisabledEvent $event): void {
            $this->dispatchedEvents[] = $event;
        });

        return new MaintenanceModeService(
            $readStorage,
            $this->fileStorage,
            $this->settingStorage,
            $this->createTargetResolver(),
            $this->createTokenManager(),
            $clock,
            $dispatcher
        );
    }

    private function createTokenManager(): BypassTokenManager
    {
        return new BypassTokenManager('secret');
    }
}
