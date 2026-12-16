<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\MaintenanceMode\MaintenanceModeFlag
 */
final class MaintenanceModeFlagTest extends TestCase
{
    /**
     * @dataProvider provideWindows
     */
    public function testGetState(
        ?string $from,
        ?string $until,
        string $now,
        string $expectedState
    ): void {
        $flag = new MaintenanceModeFlag(
            [],
            $from !== null ? new DateTimeImmutable($from) : null,
            $until !== null ? new DateTimeImmutable($until) : null
        );

        self::assertSame($expectedState, $flag->getState(new DateTimeImmutable($now)));
    }

    /**
     * @return iterable<string, array{string|null, string|null, string, string}>
     */
    public function provideWindows(): iterable
    {
        yield 'no window' => [null, null, '2026-12-20 12:00', MaintenanceModeFlag::STATE_ACTIVE];
        yield 'before from' => ['2026-12-20 12:00', null, '2026-12-20 11:59', MaintenanceModeFlag::STATE_SCHEDULED];
        yield 'exactly from' => ['2026-12-20 12:00', null, '2026-12-20 12:00', MaintenanceModeFlag::STATE_ACTIVE];
        yield 'inside window' => ['2026-12-20 12:00', '2026-12-20 14:00', '2026-12-20 13:00', MaintenanceModeFlag::STATE_ACTIVE];
        yield 'exactly until' => [null, '2026-12-20 14:00', '2026-12-20 14:00', MaintenanceModeFlag::STATE_EXPIRED];
        yield 'after until' => ['2026-12-20 12:00', '2026-12-20 14:00', '2026-12-21 00:00', MaintenanceModeFlag::STATE_EXPIRED];
    }

    public function testToArrayAndFromArrayRoundTrip(): void
    {
        $flag = new MaintenanceModeFlag(
            ['site_group', 'admin'],
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T14:00:00+00:00'),
            'hash'
        );

        $restored = MaintenanceModeFlag::fromArray($flag->toArray(), MaintenanceModeFlag::SOURCE_SETTING);

        self::assertSame(['site_group', 'admin'], $restored->getTargets());
        self::assertEquals($flag->getFrom(), $restored->getFrom());
        self::assertEquals($flag->getUntil(), $restored->getUntil());
        self::assertSame('hash', $restored->getSecretHash());
        self::assertSame(MaintenanceModeFlag::SOURCE_SETTING, $restored->getSource());
    }

    public function testAllTargetsAreSerializedAsWildcard(): void
    {
        $flag = new MaintenanceModeFlag();

        self::assertTrue($flag->appliesToAll());
        self::assertSame('*', $flag->toArray()['targets']);
        self::assertTrue(MaintenanceModeFlag::fromArray(['targets' => '*'], MaintenanceModeFlag::SOURCE_FILE)->appliesToAll());
    }

    /**
     * @dataProvider provideEmptyLockFileContents
     */
    public function testEmptyLockFileMeansAllSiteAccessesWithoutWindowOrSecret(string $contents): void
    {
        $flag = MaintenanceModeFlag::fromLockFileContents($contents);

        self::assertTrue($flag->appliesToAll());
        self::assertNull($flag->getFrom());
        self::assertNull($flag->getUntil());
        self::assertNull($flag->getSecretHash());
        self::assertSame(MaintenanceModeFlag::SOURCE_FILE, $flag->getSource());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function provideEmptyLockFileContents(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ["  \n"];
    }

    /**
     * @dataProvider provideInvalidData
     *
     * @param array<string, mixed> $data
     */
    public function testFromArrayRejectsInvalidData(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        MaintenanceModeFlag::fromArray($data, MaintenanceModeFlag::SOURCE_SETTING);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public function provideInvalidData(): iterable
    {
        yield 'targets neither wildcard nor list' => [['targets' => 'admin']];
        yield 'invalid date' => [['from' => 'not a date']];
        yield 'date not a string' => [['until' => 123]];
        yield 'secret not a string' => [['secret_hash' => ['x']]];
    }

    public function testFromLockFileContentsRejectsInvalidJson(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MaintenanceModeFlag::fromLockFileContents('{not json');
    }

    public function testWithTargetsKeepsTheRest(): void
    {
        $flag = new MaintenanceModeFlag([], null, new DateTimeImmutable('2030-01-01'), 'hash', MaintenanceModeFlag::SOURCE_FILE);

        $narrowed = $flag->withTargets(['admin']);

        self::assertSame(['admin'], $narrowed->getTargets());
        self::assertSame('hash', $narrowed->getSecretHash());
        self::assertSame(MaintenanceModeFlag::SOURCE_FILE, $narrowed->getSource());
        self::assertEquals($flag->getUntil(), $narrowed->getUntil());
    }
}
