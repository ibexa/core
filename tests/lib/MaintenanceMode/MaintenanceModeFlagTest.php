<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeState;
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
            null,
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
        yield 'no window' => [null, null, '2026-12-20 12:00', MaintenanceModeState::ACTIVE];
        yield 'before from' => ['2026-12-20 12:00', null, '2026-12-20 11:59', MaintenanceModeState::SCHEDULED];
        yield 'exactly from' => ['2026-12-20 12:00', null, '2026-12-20 12:00', MaintenanceModeState::ACTIVE];
        yield 'inside window' => ['2026-12-20 12:00', '2026-12-20 14:00', '2026-12-20 13:00', MaintenanceModeState::ACTIVE];
        yield 'exactly until' => [null, '2026-12-20 14:00', '2026-12-20 14:00', MaintenanceModeState::EXPIRED];
        yield 'after until' => ['2026-12-20 12:00', '2026-12-20 14:00', '2026-12-21 00:00', MaintenanceModeState::EXPIRED];
    }

    public function testToArrayAndFromArrayRoundTrip(): void
    {
        $flag = new MaintenanceModeFlag(
            ['site_group', 'admin'],
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T14:00:00+00:00'),
            'hash'
        );

        $restored = MaintenanceModeFlag::fromArray($flag->toArray());

        self::assertSame(['site_group', 'admin'], $restored->getTargets());
        self::assertEquals($flag->getFrom(), $restored->getFrom());
        self::assertEquals($flag->getUntil(), $restored->getUntil());
        self::assertSame('hash', $restored->getSecretHash());
    }

    public function testAllTargetsAreStoredAsNull(): void
    {
        $flag = new MaintenanceModeFlag();

        self::assertTrue($flag->appliesToAll());
        self::assertNull($flag->toArray()['targets']);
        self::assertTrue(MaintenanceModeFlag::fromArray($flag->toArray())->appliesToAll());
        self::assertTrue(MaintenanceModeFlag::fromArray([])->appliesToAll());
    }

    /**
     * The stored value is only ever written by toArray(), so anything else is rejected.
     *
     * @dataProvider provideInvalidData
     *
     * @param array<string, mixed> $data
     */
    public function testFromArrayRejectsInvalidData(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        MaintenanceModeFlag::fromArray($data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public function provideInvalidData(): iterable
    {
        yield 'targets neither null nor list' => [['targets' => 'admin']];
        yield 'targets wildcard' => [['targets' => '*']];
        yield 'empty target list' => [['targets' => []]];
        yield 'target not a string' => [['targets' => [1]]];
        yield 'target null' => [['targets' => [null]]];
        yield 'target blank' => [['targets' => [' ']]];
        yield 'target nested list' => [['targets' => [['admin']]]];
        yield 'invalid date' => [['from' => 'not a date']];
        yield 'relative date' => [['until' => '+1 hour']];
        yield 'relative day' => [['from' => 'tomorrow']];
        yield 'blank date' => [['until' => ' ']];
        yield 'date not a string' => [['until' => 123]];
        yield 'until before from' => [['from' => '2026-12-20T14:00:00+00:00', 'until' => '2026-12-20T12:00:00+00:00']];
        yield 'secret not a string' => [['secret_hash' => ['x']]];
    }

    public function testAllTargetsAreNullNeverAnEmptyList(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MaintenanceModeFlag([]);
    }

    public function testWithTargetsKeepsTheRest(): void
    {
        $flag = new MaintenanceModeFlag(null, null, new DateTimeImmutable('2030-01-01'), 'hash');

        $narrowed = $flag->withTargets(['admin']);

        self::assertSame(['admin'], $narrowed->getTargets());
        self::assertSame('hash', $narrowed->getSecretHash());
        self::assertEquals($flag->getUntil(), $narrowed->getUntil());
    }
}
