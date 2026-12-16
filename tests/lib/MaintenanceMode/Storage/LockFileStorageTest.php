<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Storage;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\Storage\LockFileStorage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Storage\LockFileStorage
 */
final class LockFileStorageTest extends TestCase
{
    private string $directory;

    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ibexa_maintenance_' . bin2hex(random_bytes(6));
        $this->path = $this->directory . '/var/maintenance.lock';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        if (is_dir($this->directory . '/var')) {
            rmdir($this->directory . '/var');
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testReadReturnsNullWithoutFile(): void
    {
        self::assertNull((new LockFileStorage($this->path))->read());
    }

    public function testBareTouchedFileMeansAllSiteAccesses(): void
    {
        mkdir($this->directory . '/var', 0777, true);
        touch($this->path);

        $flag = (new LockFileStorage($this->path))->read();

        self::assertNotNull($flag);
        self::assertTrue($flag->appliesToAll());
        self::assertSame(MaintenanceModeFlag::SOURCE_FILE, $flag->getSource());
    }

    public function testWriteCreatesMissingDirectoryAndReadReturnsTheFlag(): void
    {
        $storage = new LockFileStorage($this->path);

        $storage->write(new MaintenanceModeFlag(['admin'], null, new DateTimeImmutable('2030-01-01T00:00:00+00:00'), 'hash'));
        $flag = $storage->read();

        self::assertNotNull($flag);
        self::assertSame(['admin'], $flag->getTargets());
        self::assertSame('hash', $flag->getSecretHash());
        self::assertSame(MaintenanceModeFlag::SOURCE_FILE, $flag->getSource());
    }

    public function testDeleteRemovesTheFileAndToleratesMissingFile(): void
    {
        $storage = new LockFileStorage($this->path);
        $storage->write(new MaintenanceModeFlag());

        $storage->delete();
        $storage->delete();

        self::assertNull($storage->read());
    }

    public function testReadThrowsOnInvalidContent(): void
    {
        mkdir($this->directory . '/var', 0777, true);
        file_put_contents($this->path, '{broken');

        $this->expectException(InvalidArgumentException::class);

        (new LockFileStorage($this->path))->read();
    }
}
