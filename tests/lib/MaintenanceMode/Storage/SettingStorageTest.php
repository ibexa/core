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
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * Rows C1-C9 of the state model (the cached copy of the flag and the "absent" marker): see ibexa/core#1037.
 *
 * @covers \Ibexa\Core\MaintenanceMode\Storage\SettingStorage
 */
final class SettingStorageTest extends TestCase
{
    private const COPY_KEY = 'ibx-mm-f';
    private const ABSENT_KEY = 'ibx-mm-a';

    private TagAwareAdapterInterface $cache;

    /** @var array<string, mixed>|string|null the stored Setting value, null when there is none */
    private $storedValue;

    private bool $databaseDown;

    private int $loadCount;

    protected function setUp(): void
    {
        $this->cache = new TagAwareAdapter(new ArrayAdapter());
        $this->storedValue = null;
        $this->databaseDown = false;
        $this->loadCount = 0;
    }

    public function testNothingStored(): void
    {
        self::assertNull($this->createStorage()->read());
    }

    public function testWriteThenReadReturnsTheFlag(): void
    {
        $storage = $this->createStorage();

        $storage->write(new MaintenanceModeFlag(['admin'], null, null, 'hash'));
        $flag = $storage->read();

        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
        self::assertSame('hash', $flag->getSecretHash());
        self::assertSame(['targets' => ['admin'], 'from' => null, 'until' => null, 'secret_hash' => 'hash'], $this->storedValue);
    }

    /**
     * C3: the "off" state is cached, so it does not reach the database on every request.
     */
    public function testAbsenceIsCachedWithAShortLifetime(): void
    {
        $storage = $this->createStorage();

        self::assertNull($storage->read());
        self::assertNull($storage->read());

        self::assertSame(1, $this->loadCount);
    }

    public function testAbsenceMarkerExpiresAfterAMinute(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item->expects(self::once())->method('expiresAfter')->with(60)->willReturnSelf();

        $cache = $this->createStub(TagAwareAdapterInterface::class);
        $cache->method('getItem')->willReturn($item);

        (new SettingStorage($this->createSettingService(), $this->createRepository(), $cache))->read();
    }

    /**
     * A7: maintenance enabled before a planned database stop keeps working from the copy.
     */
    public function testCopyIsReadWhileTheDatabaseIsDown(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag(['site']));
        $this->databaseDown = true;

        $flag = $storage->read();

        self::assertNotNull($flag);
        self::assertSame(['site'], $flag->getTargets());
    }

    /**
     * A8: without a copy, a database failure reaches the caller, which treats it as no maintenance.
     */
    public function testDatabaseFailureWithoutCopyIsThrown(): void
    {
        $this->databaseDown = true;

        $this->expectException(RuntimeException::class);

        $this->createStorage()->read();
    }

    /**
     * C5: a request that saw "none" just before enable writes the marker after it; the copy is read first.
     */
    public function testCopyWinsOverAnAbsenceMarkerSavedLate(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag());
        $this->saveCacheItem(self::ABSENT_KEY, true);

        self::assertNotNull($storage->read());
    }

    /**
     * C2: after disable, no copy is left, and the "off" state is cached at once.
     */
    public function testDeleteRemovesTheSettingAndTheCopy(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag());

        self::assertTrue($storage->delete());

        self::assertNull($this->storedValue);
        self::assertFalse($this->cache->getItem(self::COPY_KEY)->isHit());
        self::assertTrue($this->cache->getItem(self::ABSENT_KEY)->isHit());
        self::assertNull($storage->read());
    }

    public function testDeleteReportsWhenNothingWasStored(): void
    {
        self::assertFalse($this->createStorage()->delete());
    }

    /**
     * C4: a command killed between deleting the copy and writing the Setting leaves no copy: the Setting decides.
     */
    public function testCopyIsDeletedBeforeTheSettingIsWritten(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag(['admin']));
        $copyWhileWriting = 'not checked';
        $settingService = $this->createSettingService();

        $storage = new SettingStorage($settingService, $this->createRepositoryCallingBack(function () use (&$copyWhileWriting): void {
            $copyWhileWriting = $this->cache->getItem(self::COPY_KEY)->isHit();
        }), $this->cache);
        $storage->write(new MaintenanceModeFlag(['site']));

        self::assertFalse($copyWhileWriting);
    }

    /**
     * C10: a write or delete failing on the database (e.g. stopped for planned maintenance) puts the previous copy
     * back, so maintenance the copy was keeping on stays on.
     *
     * @dataProvider provideFailingChanges
     */
    public function testFailingDatabaseKeepsThePreviousCopy(callable $change): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag(['admin']));
        $this->databaseDown = true;

        try {
            $change($storage);
            self::fail('Expected the change to fail.');
        } catch (RuntimeException $e) {
            self::assertSame('Connection refused', $e->getMessage());
        }

        $flag = $storage->read();
        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
    }

    /**
     * @return iterable<string, array{callable(SettingStorage): void}>
     */
    public function provideFailingChanges(): iterable
    {
        yield 'write' => [static function (SettingStorage $storage): void {
            $storage->write(new MaintenanceModeFlag(['site']));
        }];
        yield 'delete' => [static function (SettingStorage $storage): void {
            $storage->delete();
        }];
    }

    /**
     * C11: cache adapters report failures by returning false; a copy that cannot be removed or saved is an error.
     *
     * @dataProvider provideCacheFailures
     */
    public function testCacheFailuresAreReported(
        bool $deleteFails,
        bool $saveFails,
        callable $change,
        string $expectedMessage
    ): void {
        $cache = $this->createStub(TagAwareAdapterInterface::class);
        $cache->method('getItem')->willReturnCallback(fn (string $key): CacheItemInterface => $this->cache->getItem($key));
        $cache->method('deleteItem')->willReturn(!$deleteFails);
        $cache->method('save')->willReturn(!$saveFails);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $change(new SettingStorage($this->createSettingService(), $this->createRepository(), $cache));
    }

    /**
     * @return iterable<string, array{bool, bool, callable(SettingStorage): mixed, string}>
     */
    public function provideCacheFailures(): iterable
    {
        $write = static fn (SettingStorage $storage) => $storage->write(new MaintenanceModeFlag());
        $delete = static fn (SettingStorage $storage): bool => $storage->delete();

        yield 'copy cannot be removed before a write' => [true, false, $write, 'Unable to remove the cached copy'];
        yield 'copy cannot be removed before a delete' => [true, false, $delete, 'Unable to remove the cached copy'];
        yield 'copy cannot be saved after a write' => [false, true, $write, 'its cached copy could not be saved'];
    }

    /**
     * A9: a cache pool that fails on reads is treated as a miss: the Setting decides.
     */
    public function testFailingCacheReadsFallBackToTheSetting(): void
    {
        $this->storedValue = (new MaintenanceModeFlag(['admin']))->toArray();
        $cache = $this->createStub(TagAwareAdapterInterface::class);
        $cache->method('getItem')->willThrowException(new RuntimeException('Redis is down'));

        $flag = (new SettingStorage($this->createSettingService(), $this->createRepository(), $cache))->read();

        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
    }

    /**
     * I4: a request reading the Setting never writes the copy, so a read that overlaps a disable cannot leave a copy
     * behind that keeps maintenance on.
     */
    public function testReadNeverWritesTheCopy(): void
    {
        $this->storedValue = (new MaintenanceModeFlag(['admin']))->toArray();

        self::assertNotNull($this->createStorage()->read());

        self::assertFalse($this->cache->getItem(self::COPY_KEY)->isHit());
    }

    /**
     * C6: a cleared cache pool leaves the Setting in charge.
     */
    public function testClearedCacheFallsBackToTheSetting(): void
    {
        $storage = $this->createStorage();
        $storage->write(new MaintenanceModeFlag(['admin']));
        $this->cache->clear();

        $flag = $storage->read();

        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
    }

    /**
     * C9: the copy and the Setting can differ (Setting changed outside the command, interleaved runs).
     *
     * @dataProvider provideConsistencyCases
     *
     * @param array<string, mixed>|null $copy
     * @param array<string, mixed>|null $setting
     */
    public function testIsCacheConsistent(
        ?array $copy,
        ?array $setting,
        bool $expected
    ): void {
        if ($copy !== null) {
            $this->saveCacheItem(self::COPY_KEY, $copy);
        }
        $this->storedValue = $setting;

        self::assertSame($expected, $this->createStorage()->isCacheConsistent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, array<string, mixed>|null, bool}>
     */
    public function provideConsistencyCases(): iterable
    {
        $admin = (new MaintenanceModeFlag(['admin']))->toArray();
        $all = (new MaintenanceModeFlag())->toArray();

        yield 'no copy, no setting' => [null, null, true];
        yield 'no copy, the setting decides' => [null, $admin, true];
        yield 'same' => [$admin, $admin, true];
        yield 'different' => [$admin, $all, false];
        yield 'copy left after the setting was removed' => [$admin, null, false];
    }

    public function testReadThrowsOnMalformedValue(): void
    {
        $this->storedValue = 'oops';

        $this->expectException(InvalidArgumentException::class);

        $this->createStorage()->read();
    }

    /**
     * Writes go to the Setting with its fixed group and identifier, as the repository's sudo user.
     */
    public function testWriteUsesTheMaintenanceModeSetting(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::atLeastOnce())->method('sudo')->willReturnCallback(
            static fn (callable $callback) => $callback($repository)
        );

        (new SettingStorage($this->createSettingService(), $repository, $this->cache))->write(new MaintenanceModeFlag(['admin']));

        self::assertSame(['admin'], is_array($this->storedValue) ? $this->storedValue['targets'] : null);
    }

    private function createStorage(): SettingStorage
    {
        return new SettingStorage($this->createSettingService(), $this->createRepository(), $this->cache);
    }

    /**
     * A repository whose sudo() runs $before, then the callback.
     */
    private function createRepositoryCallingBack(callable $before): Repository
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(static function (callable $callback) use ($before, $repository) {
            $before();

            return $callback($repository);
        });

        return $repository;
    }

    private function createRepository(): Repository
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(static fn (callable $callback) => $callback($repository));

        return $repository;
    }

    /**
     * A Setting service holding one value in this test, failing every call while the database is down.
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
            $this->assertDatabaseUp();
            self::assertSame([SettingStorage::GROUP, SettingStorage::IDENTIFIER], [$group, $identifier]);
            ++$this->loadCount;
            if ($this->storedValue === null) {
                throw $this->createStub(NotFoundException::class);
            }

            return $this->createSetting($this->storedValue);
        });
        $settingService->method('createSetting')->willReturnCallback(function (SettingCreateStruct $struct): Setting {
            $this->assertDatabaseUp();
            self::assertSame([SettingStorage::GROUP, SettingStorage::IDENTIFIER], [$struct->group, $struct->identifier]);
            $this->storedValue = $struct->value;

            return $this->createSetting($struct->value);
        });
        $settingService->method('updateSetting')->willReturnCallback(function (
            Setting $setting,
            SettingUpdateStruct $struct
        ): Setting {
            $this->assertDatabaseUp();
            $this->storedValue = $struct->value;

            return $this->createSetting($struct->value);
        });
        $settingService->method('deleteSetting')->willReturnCallback(function (): void {
            $this->assertDatabaseUp();
            $this->storedValue = null;
        });

        return $settingService;
    }

    private function assertDatabaseUp(): void
    {
        if ($this->databaseDown) {
            throw new RuntimeException('Connection refused');
        }
    }

    /**
     * @param mixed $value
     */
    private function saveCacheItem(
        string $key,
        $value
    ): void {
        $item = $this->cache->getItem($key);
        $item->set($value);
        $this->cache->save($item);
    }

    /**
     * @param mixed $value
     */
    private function createSetting($value): Setting
    {
        return new Setting(['group' => SettingStorage::GROUP, 'identifier' => SettingStorage::IDENTIFIER, 'value' => $value]);
    }
}
