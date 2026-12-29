<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Storage;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\Storage\ChainStorage;
use Ibexa\Core\MaintenanceMode\Storage\ReadableStorageInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Storage\ChainStorage
 */
final class ChainStorageTest extends TestCase
{
    private const NOW = '2026-12-20 12:00:00';

    /**
     * @dataProvider provideFlagsInOrder
     *
     * @param array<MaintenanceModeFlag|null> $flags in order of precedence
     */
    public function testReturnsTheFlagThatDecidesTheState(
        array $flags,
        ?int $expectedIndex
    ): void {
        $storages = array_map(fn (?MaintenanceModeFlag $flag): ReadableStorageInterface => $this->createStorage($flag), $flags);

        $result = $this->createChain($storages)->read();

        self::assertSame($expectedIndex !== null ? $flags[$expectedIndex] : null, $result);
    }

    /**
     * @return iterable<string, array{array<MaintenanceModeFlag|null>, int|null}>
     */
    public function provideFlagsInOrder(): iterable
    {
        $active = new MaintenanceModeFlag(['admin']);
        $file = new MaintenanceModeFlag([], null, null, null, MaintenanceModeFlag::SOURCE_FILE);
        $scheduled = new MaintenanceModeFlag([], new DateTimeImmutable('2026-12-21'), null, null, MaintenanceModeFlag::SOURCE_FILE);
        $expired = new MaintenanceModeFlag([], null, new DateTimeImmutable('2026-12-19'), null, MaintenanceModeFlag::SOURCE_FILE);
        $otherScheduled = new MaintenanceModeFlag([], new DateTimeImmutable('2026-12-22'));
        $otherExpired = new MaintenanceModeFlag([], null, new DateTimeImmutable('2026-12-18'));

        yield 'nothing stored' => [[null], null];
        yield 'first active flag wins' => [[null, $file, $active], 1];
        yield 'scheduled flag does not end active maintenance in the next storage' => [[$scheduled, $active], 1];
        yield 'expired flag does not hide the next storage' => [[$expired, $active], 1];
        yield 'active flag wins over scheduled and expired ones' => [[$expired, $scheduled, $active], 2];
        yield 'only scheduled flags: the first of them' => [[$scheduled, $otherScheduled], 0];
        yield 'scheduled flag wins over an expired one' => [[$expired, $scheduled], 1];
        yield 'only expired flags: the first of them' => [[$expired, $otherExpired], 0];
    }

    public function testFailsOpenOnReadErrorsAndLogsThem(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('database is gone'));

        self::assertNull($this->createChain([$this->createFailingStorage('database is gone')], $logger)->read());
    }

    public function testFallsThroughToTheNextStorageAfterAFailure(): void
    {
        $flag = new MaintenanceModeFlag(['admin']);

        $chain = $this->createChain([$this->createFailingStorage('unreadable'), $this->createStorage($flag)]);

        self::assertSame($flag, $chain->read());
    }

    /**
     * @param ReadableStorageInterface[] $storages
     */
    private function createChain(
        array $storages,
        ?LoggerInterface $logger = null
    ): ChainStorage {
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        return new ChainStorage($storages, $logger ?? $this->createStub(LoggerInterface::class), $clock);
    }

    private function createStorage(?MaintenanceModeFlag $flag): ReadableStorageInterface
    {
        $storage = $this->createStub(ReadableStorageInterface::class);
        $storage->method('read')->willReturn($flag);

        return $storage;
    }

    private function createFailingStorage(string $message): ReadableStorageInterface
    {
        $storage = $this->createStub(ReadableStorageInterface::class);
        $storage->method('read')->willThrowException(new RuntimeException($message));

        return $storage;
    }
}
