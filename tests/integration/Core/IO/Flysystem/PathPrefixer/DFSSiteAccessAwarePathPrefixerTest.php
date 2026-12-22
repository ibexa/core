<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\IO\Flysystem\PathPrefixer;

use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\IO\Flysystem\PathPrefixer\DFSSiteAccessAwarePathPrefixer;

/**
 * @covers \Ibexa\Core\IO\Flysystem\PathPrefixer\DFSSiteAccessAwarePathPrefixer
 */
final class DFSSiteAccessAwarePathPrefixerTest extends IbexaKernelTestCase
{
    protected static function getKernelClass(): string
    {
        return DFSTestKernel::class;
    }

    protected function tearDown(): void
    {
        unset($_ENV['DFS_NFS_PATH']);

        parent::tearDown();
    }

    public function testAbsoluteRootDirFromEnvIsKept(): void
    {
        $_ENV['DFS_NFS_PATH'] = '/mnt/nfs';
        self::bootKernel();

        self::assertSame('/mnt/nfs/var/storage/foo.png', $this->getPrefixer()->prefixPath('foo.png'));
    }

    public function testRelativeRootDirFromEnvIsResolvedAgainstProjectDir(): void
    {
        $_ENV['DFS_NFS_PATH'] = 'dfsdata';
        $projectDir = self::bootKernel()->getProjectDir();

        self::assertSame(
            $projectDir . '/dfsdata/var/storage/foo.png',
            $this->getPrefixer()->prefixPath('foo.png')
        );
    }

    private function getPrefixer(): DFSSiteAccessAwarePathPrefixer
    {
        return self::getServiceByClassName(DFSSiteAccessAwarePathPrefixer::class);
    }
}
