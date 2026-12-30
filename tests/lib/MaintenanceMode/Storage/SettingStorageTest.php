<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Storage;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\SettingService;
use Ibexa\Contracts\Core\Repository\Values\Setting\Setting;
use Ibexa\Contracts\Core\Repository\Values\Setting\SettingCreateStruct;
use Ibexa\Contracts\Core\Repository\Values\Setting\SettingUpdateStruct;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\Storage\SettingStorage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Caching is the persistence cache's job (see Persistence\Cache\SettingHandler); this covers what the storage adds.
 *
 * @covers \Ibexa\Core\MaintenanceMode\Storage\SettingStorage
 */
final class SettingStorageTest extends TestCase
{
    /** @var array<string, mixed>|string|null the stored Setting value, null when there is none */
    private $storedValue;

    /** @var string[] Setting service calls, in order */
    private array $calls;

    protected function setUp(): void
    {
        $this->storedValue = null;
        $this->calls = [];
    }

    public function testNothingStored(): void
    {
        self::assertNull($this->createStorage()->read());
    }

    /**
     * @dataProvider provideFlags
     */
    public function testWriteThenRead(
        ?MaintenanceModeFlag $previous,
        MaintenanceModeFlag $flag,
        string $expectedWrite
    ): void {
        $storage = $this->createStorage();
        if ($previous !== null) {
            $this->storedValue = $previous->toArray();
        }

        $storage->write($flag);

        self::assertContains($expectedWrite, $this->calls);
        self::assertSame($flag->toArray(), $this->storedValue);
        $read = $storage->read();
        self::assertNotNull($read);
        self::assertSame($flag->toArray(), $read->toArray());
    }

    /**
     * @return iterable<string, array{MaintenanceModeFlag|null, MaintenanceModeFlag, string}>
     */
    public function provideFlags(): iterable
    {
        $flag = new MaintenanceModeFlag(['admin'], null, null, 'hash');

        yield 'created' => [null, $flag, 'create'];
        yield 'updated' => [new MaintenanceModeFlag(), $flag, 'update'];
    }

    /**
     * The setting is loaded once more after a write, so the persistence cache holds it before the database could be
     * stopped for planned maintenance.
     */
    public function testWriteLoadsTheSettingAfterwards(): void
    {
        $this->createStorage()->write(new MaintenanceModeFlag());

        self::assertSame('load', end($this->calls));
    }

    public function testDeleteReportsWhetherSomethingWasStored(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag());

        self::assertTrue($storage->delete());
        self::assertNull($this->storedValue);
        self::assertFalse($storage->delete());
    }

    public function testReadThrowsOnMalformedValue(): void
    {
        $this->storedValue = 'oops';

        $this->expectException(InvalidArgumentException::class);

        $this->createStorage()->read();
    }

    /**
     * Writes and deletes run as the repository's sudo user.
     */
    public function testChangesRunAsSudo(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::exactly(2))->method('sudo')->willReturnCallback(
            static fn (callable $callback) => $callback($repository)
        );

        $storage = new SettingStorage($this->createSettingService(), $repository);
        $storage->write(new MaintenanceModeFlag());
        $storage->delete();
    }

    private function createStorage(): SettingStorage
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(static fn (callable $callback) => $callback($repository));

        return new SettingStorage($this->createSettingService(), $repository);
    }

    /**
     * A Setting service holding one value in this test and recording its calls.
     */
    private function createSettingService(): SettingService
    {
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('newSettingCreateStruct')->willReturn(new SettingCreateStruct());
        $settingService->method('newSettingUpdateStruct')->willReturn(new SettingUpdateStruct());
        $settingService->method('loadSetting')->willReturnCallback(function (
            string $group,
            string $identifier
        ): Setting {
            self::assertSame([SettingStorage::GROUP, SettingStorage::IDENTIFIER], [$group, $identifier]);
            $this->calls[] = 'load';
            if ($this->storedValue === null) {
                throw $this->createStub(NotFoundException::class);
            }

            return $this->createSetting($this->storedValue);
        });
        $settingService->method('createSetting')->willReturnCallback(function (SettingCreateStruct $struct): Setting {
            self::assertSame([SettingStorage::GROUP, SettingStorage::IDENTIFIER], [$struct->group, $struct->identifier]);
            $this->calls[] = 'create';
            $this->storedValue = $struct->value;

            return $this->createSetting($struct->value);
        });
        $settingService->method('updateSetting')->willReturnCallback(function (
            Setting $setting,
            SettingUpdateStruct $struct
        ): Setting {
            $this->calls[] = 'update';
            $this->storedValue = $struct->value;

            return $this->createSetting($struct->value);
        });
        $settingService->method('deleteSetting')->willReturnCallback(function (): void {
            $this->calls[] = 'delete';
            $this->storedValue = null;
        });

        return $settingService;
    }

    /**
     * @param mixed $value
     */
    private function createSetting($value): Setting
    {
        return new Setting(['group' => SettingStorage::GROUP, 'identifier' => SettingStorage::IDENTIFIER, 'value' => $value]);
    }
}
