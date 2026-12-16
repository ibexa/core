<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Storage;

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
    public function testFirstStorageWithAFlagWins(): void
    {
        $file = new MaintenanceModeFlag([], null, null, null, MaintenanceModeFlag::SOURCE_FILE);
        $setting = new MaintenanceModeFlag(['admin']);

        $chain = new ChainStorage(
            [$this->createStorage(null), $this->createStorage($file), $this->createStorage($setting)],
            $this->createStub(LoggerInterface::class)
        );

        self::assertSame($file, $chain->read());
    }

    public function testReturnsNullWhenNothingIsStored(): void
    {
        $chain = new ChainStorage([$this->createStorage(null)], $this->createStub(LoggerInterface::class));

        self::assertNull($chain->read());
    }

    public function testFailsOpenOnReadErrorsAndLogsThem(): void
    {
        $failing = $this->createStub(ReadableStorageInterface::class);
        $failing->method('read')->willThrowException(new RuntimeException('database is gone'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('database is gone'));

        $chain = new ChainStorage([$failing], $logger);

        self::assertNull($chain->read());
    }

    public function testFallsThroughToTheNextStorageAfterAFailure(): void
    {
        $failing = $this->createStub(ReadableStorageInterface::class);
        $failing->method('read')->willThrowException(new RuntimeException('unreadable'));
        $flag = new MaintenanceModeFlag(['admin']);

        $chain = new ChainStorage([$failing, $this->createStorage($flag)], $this->createStub(LoggerInterface::class));

        self::assertSame($flag, $chain->read());
    }

    private function createStorage(?MaintenanceModeFlag $flag): ReadableStorageInterface
    {
        $storage = $this->createStub(ReadableStorageInterface::class);
        $storage->method('read')->willReturn($flag);

        return $storage;
    }
}
