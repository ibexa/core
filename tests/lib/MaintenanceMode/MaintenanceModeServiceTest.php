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
use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @covers \Ibexa\Core\MaintenanceMode\MaintenanceModeService
 */
final class MaintenanceModeServiceTest extends TestCase
{
    private const NOW = '2026-12-20 12:00:00';

    /** @var object[] */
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

    public function testEnableWritesToTheSettingAndDispatchesTheEvent(): void
    {
        $written = null;
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->expects(self::once())->method('write')->willReturnCallback(
            static function (MaintenanceModeFlag $flag) use (&$written): void {
                $written = $flag;
            }
        );

        $until = new DateTimeImmutable('2026-12-20 14:00:00');
        $this->createService()->enable(new MaintenanceModeOptions(['admin'], null, $until, 'open-sesame-please', false, true));

        self::assertNotNull($written);
        self::assertSame(['admin'], $written->getTargets());
        self::assertEquals($until, $written->getUntil());
        self::assertTrue((new BypassTokenManager('secret'))->isTokenValid('open-sesame-please', $written->getSecretHash()));
        self::assertSame(MaintenanceModeFlag::SOURCE_SETTING, $written->getSource());

        self::assertCount(1, $this->dispatchedEvents);
        $event = $this->dispatchedEvents[0];
        self::assertInstanceOf(MaintenanceModeEnabledEvent::class, $event);
        self::assertSame(['admin'], $event->getTargets());
        self::assertTrue($event->shouldPurge());
    }

    public function testEnableWithFileOptionWritesTheLockFile(): void
    {
        $this->fileStorage = $this->createMock(StorageInterface::class);
        $this->fileStorage->expects(self::once())->method('write');
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->expects(self::never())->method('write');

        $this->createService()->enable(new MaintenanceModeOptions([], null, null, null, true));
    }

    public function testEnableWithoutSecretStoresNoHash(): void
    {
        $written = null;
        $this->settingStorage = $this->createStub(StorageInterface::class);
        $this->settingStorage->method('write')->willReturnCallback(
            static function (MaintenanceModeFlag $flag) use (&$written): void {
                $written = $flag;
            }
        );

        $this->createService()->enable(new MaintenanceModeOptions());

        self::assertNotNull($written);
        self::assertNull($written->getSecretHash());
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

    public function testEnableAcceptsASecretOfTheMinimumLength(): void
    {
        $this->createService()->enable(
            new MaintenanceModeOptions([], null, null, str_repeat('a', MaintenanceModeService::MIN_SECRET_LENGTH))
        );

        self::assertCount(1, $this->dispatchedEvents);
    }

    public function testEnablePurgeWithPastFromIsAllowed(): void
    {
        $this->createService()->enable(
            new MaintenanceModeOptions([], new DateTimeImmutable('2026-12-19'), null, null, false, true)
        );

        self::assertCount(1, $this->dispatchedEvents);
    }

    public function testDisableWithoutTargetsDeletesTheStoredFlag(): void
    {
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->method('read')->willReturn(new MaintenanceModeFlag(['site']));
        $this->settingStorage->expects(self::once())->method('delete');

        $this->createService()->disable();

        self::assertCount(1, $this->dispatchedEvents);
        self::assertInstanceOf(MaintenanceModeDisabledEvent::class, $this->dispatchedEvents[0]);
        self::assertSame([], $this->dispatchedEvents[0]->getTargets());
    }

    public function testDisableDoesNothingWhenNothingIsStored(): void
    {
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->method('read')->willReturn(null);
        $this->settingStorage->expects(self::never())->method('delete');
        $this->settingStorage->expects(self::never())->method('write');

        $this->createService()->disable(['site']);

        self::assertSame([], $this->dispatchedEvents);
    }

    /**
     * @dataProvider provideDisableTargets
     *
     * @param string[] $storedTargets
     * @param string[] $disabled
     * @param string[]|null $expectedRemaining null when the flag is deleted
     */
    public function testDisableWithTargets(
        array $storedTargets,
        array $disabled,
        ?array $expectedRemaining
    ): void {
        $written = null;
        $this->settingStorage = $this->createMock(StorageInterface::class);
        $this->settingStorage->method('read')->willReturn(new MaintenanceModeFlag($storedTargets));
        $this->settingStorage->expects($expectedRemaining === null ? self::once() : self::never())->method('delete');
        $this->settingStorage->method('write')->willReturnCallback(
            static function (MaintenanceModeFlag $flag) use (&$written): void {
                $written = $flag;
            }
        );

        $this->createService()->disable($disabled);

        if ($expectedRemaining !== null) {
            self::assertNotNull($written);
            self::assertSame($expectedRemaining, $written->getTargets());
        }
    }

    /**
     * @return iterable<string, array{string[], string[], string[]|null}>
     */
    public function provideDisableTargets(): iterable
    {
        yield 'one siteaccess out of all' => [[], ['admin'], ['site', 'site_fr']];
        yield 'group out of all' => [[], ['site_group'], ['admin']];
        yield 'one siteaccess out of a group' => [['site_group'], ['site_fr'], ['site']];
        yield 'last remaining target' => [['admin'], ['admin'], null];
        yield 'everything listed' => [['site_group'], ['site', 'site_fr'], null];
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
        $dispatcher->addListener(MaintenanceModeEnabledEvent::class, function (object $event): void {
            $this->dispatchedEvents[] = $event;
        });
        $dispatcher->addListener(MaintenanceModeDisabledEvent::class, function (object $event): void {
            $this->dispatchedEvents[] = $event;
        });

        return new MaintenanceModeService(
            $readStorage,
            $this->fileStorage,
            $this->settingStorage,
            new TargetResolver(
                ['site', 'site_fr', 'admin'],
                ['site_group' => ['site', 'site_fr'], 'admin_group' => ['admin']]
            ),
            new BypassTokenManager('secret'),
            $clock,
            $dispatcher
        );
    }
}
