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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Storage\SettingStorage
 */
final class SettingStorageTest extends TestCase
{
    private const ABSENT_KEY = 'ibx-maintenance-mode-absent';

    /** @var SettingService&Stub */
    private SettingService $settingService;

    private TagAwareAdapterInterface $cache;

    private Repository $repository;

    protected function setUp(): void
    {
        $this->settingService = $this->createStub(SettingService::class);
        $this->settingService->method('newSettingCreateStruct')->willReturn(new SettingCreateStruct());
        $this->settingService->method('newSettingUpdateStruct')->willReturn(new SettingUpdateStruct());

        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(static fn (callable $callback) => $callback($repository));
        $this->repository = $repository;

        $this->cache = new TagAwareAdapter(new ArrayAdapter());
    }

    public function testReadReturnsNullWhenSettingDoesNotExist(): void
    {
        $this->settingService->method('loadSetting')->willThrowException(
            $this->createStub(NotFoundException::class)
        );

        self::assertNull($this->createStorage($this->settingService)->read());
    }

    public function testReadCachesTheAbsence(): void
    {
        $settingService = $this->createMock(SettingService::class);
        $settingService->expects(self::once())
            ->method('loadSetting')
            ->willThrowException($this->createStub(NotFoundException::class));

        $storage = $this->createStorage($settingService);

        self::assertNull($storage->read());
        self::assertTrue($this->cache->getItem(self::ABSENT_KEY)->isHit());
        self::assertNull($storage->read());
    }

    public function testReadGivesTheAbsenceMarkerAShortLifetime(): void
    {
        $this->settingService->method('loadSetting')->willThrowException($this->createStub(NotFoundException::class));

        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item->expects(self::once())->method('expiresAfter')->with(60)->willReturnSelf();

        $cache = $this->createStub(TagAwareAdapterInterface::class);
        $cache->method('getItem')->willReturn($item);

        (new SettingStorage($this->settingService, $this->repository, $cache))->read();
    }

    public function testReadDoesNotCallTheSettingServiceWhenAbsenceIsCached(): void
    {
        $item = $this->cache->getItem(self::ABSENT_KEY);
        $item->set(true);
        $this->cache->save($item);

        $settingService = $this->createMock(SettingService::class);
        $settingService->expects(self::never())->method('loadSetting');

        self::assertNull($this->createStorage($settingService)->read());
    }

    public function testReadBuildsTheFlag(): void
    {
        $settingService = $this->createMock(SettingService::class);
        $settingService->expects(self::once())->method('loadSetting')->with('maintenance_mode', 'state')->willReturn(
            $this->createSetting(['targets' => ['admin'], 'from' => null, 'until' => null, 'secret_hash' => 'hash'])
        );

        $flag = $this->createStorage($settingService)->read();

        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
        self::assertSame('hash', $flag->getSecretHash());
        self::assertSame(MaintenanceModeFlag::SOURCE_SETTING, $flag->getSource());
        self::assertFalse($this->cache->getItem(self::ABSENT_KEY)->isHit());
    }

    public function testReadThrowsOnMalformedValue(): void
    {
        $this->settingService->method('loadSetting')->willReturn($this->createSetting('oops'));

        $this->expectException(InvalidArgumentException::class);

        $this->createStorage($this->settingService)->read();
    }

    public function testWriteCreatesTheSettingWhenMissing(): void
    {
        $settingService = $this->createSettingServiceMock();
        $settingService->method('loadSetting')->willThrowException($this->createStub(NotFoundException::class));
        $settingService->expects(self::once())
            ->method('createSetting')
            ->with(self::callback(static function (SettingCreateStruct $struct): bool {
                return $struct->group === 'maintenance_mode'
                    && $struct->identifier === 'state'
                    && $struct->value['targets'] === ['admin'];
            }))
            ->willReturn($this->createSetting([]));

        $this->createStorage($settingService)->write(new MaintenanceModeFlag(['admin']));
    }

    public function testWriteUpdatesTheExistingSetting(): void
    {
        $existing = $this->createSetting(['targets' => '*']);
        $settingService = $this->createSettingServiceMock();
        $settingService->method('loadSetting')->willReturn($existing);
        $settingService->expects(self::once())
            ->method('updateSetting')
            ->with($existing, self::callback(static function (SettingUpdateStruct $struct): bool {
                return $struct->value['targets'] === ['admin'];
            }))
            ->willReturn($existing);

        $this->createStorage($settingService)->write(new MaintenanceModeFlag(['admin']));
    }

    public function testWriteRemovesTheAbsenceMarker(): void
    {
        $this->cacheAbsence();
        $this->settingService->method('loadSetting')->willThrowException($this->createStub(NotFoundException::class));
        $this->settingService->method('createSetting')->willReturn($this->createSetting([]));

        $this->createStorage($this->settingService)->write(new MaintenanceModeFlag(['admin']));

        self::assertFalse($this->cache->getItem(self::ABSENT_KEY)->isHit());
    }

    public function testDeleteRemovesTheExistingSetting(): void
    {
        $existing = $this->createSetting([]);
        $settingService = $this->createSettingServiceMock();
        $settingService->method('loadSetting')->willReturn($existing);
        $settingService->expects(self::once())->method('deleteSetting')->with($existing);

        $this->createStorage($settingService)->delete();
    }

    public function testDeleteDoesNothingWhenSettingDoesNotExist(): void
    {
        $settingService = $this->createSettingServiceMock();
        $settingService->method('loadSetting')->willThrowException($this->createStub(NotFoundException::class));
        $settingService->expects(self::never())->method('deleteSetting');

        $this->createStorage($settingService)->delete();
    }

    public function testDeleteRemovesTheAbsenceMarker(): void
    {
        $this->cacheAbsence();
        $this->settingService->method('loadSetting')->willReturn($this->createSetting([]));

        $this->createStorage($this->settingService)->delete();

        self::assertFalse($this->cache->getItem(self::ABSENT_KEY)->isHit());
    }

    private function createStorage(SettingService $settingService): SettingStorage
    {
        return new SettingStorage($settingService, $this->repository, $this->cache);
    }

    /**
     * @return SettingService&MockObject
     */
    private function createSettingServiceMock(): SettingService
    {
        $settingService = $this->createMock(SettingService::class);
        $settingService->method('newSettingCreateStruct')->willReturn(new SettingCreateStruct());
        $settingService->method('newSettingUpdateStruct')->willReturn(new SettingUpdateStruct());

        return $settingService;
    }

    private function cacheAbsence(): void
    {
        $item = $this->cache->getItem(self::ABSENT_KEY);
        $item->set(true);
        $this->cache->save($item);
    }

    /**
     * @param mixed $value
     */
    private function createSetting($value): Setting
    {
        return new Setting(['group' => 'maintenance_mode', 'identifier' => 'state', 'value' => $value]);
    }
}
