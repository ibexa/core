<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\IO\Flysystem;

use Ibexa\Bundle\IO\ApiLoader\HandlerRegistry;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\IO\Flysystem\RangeReader\RangeReaderInterface;
use Ibexa\Core\IO\RangeAwareIOBinarydataHandlerInterface;

/**
 * @covers \Ibexa\Bundle\IO\DependencyInjection\ConfigurationFactory\BinarydataHandler\Flysystem
 */
final class RangeReaderWiringTest extends IbexaKernelTestCase
{
    protected static function getKernelClass(): string
    {
        return RangeReaderTestKernel::class;
    }

    public function testConfiguredRangeReaderIsInjectedIntoBinarydataHandler(): void
    {
        $resource = fopen('php://memory', 'rb');
        $rangeReader = $this->createMock(RangeReaderInterface::class);
        $rangeReader
            ->expects(self::once())
            ->method('readStreamRange')
            ->with('my/file.mp4', 7, 3)
            ->willReturn($resource);
        self::getContainer()->set(RangeReaderTestKernel::RANGE_READER_SERVICE_ID, $rangeReader);

        $handler = $this->getConfiguredHandler(RangeReaderTestKernel::HANDLER_WITH_RANGE_READER);

        self::assertSame($resource, $handler->getResourceRange('my/file.mp4', 7, 3));
    }

    public function testBinarydataHandlerWithoutRangeReaderReturnsNoRange(): void
    {
        $rangeReader = $this->createMock(RangeReaderInterface::class);
        $rangeReader->expects(self::never())->method('readStreamRange');
        self::getContainer()->set(RangeReaderTestKernel::RANGE_READER_SERVICE_ID, $rangeReader);

        $handler = $this->getConfiguredHandler(RangeReaderTestKernel::HANDLER_WITHOUT_RANGE_READER);

        self::assertNull($handler->getResourceRange('my/file.mp4', 7, 3));
    }

    private function getConfiguredHandler(string $name): RangeAwareIOBinarydataHandlerInterface
    {
        $registry = self::getContainer()->get(
            RangeReaderTestKernel::getAliasServiceId(RangeReaderTestKernel::BINARYDATA_HANDLER_REGISTRY_ID)
        );
        self::assertInstanceOf(HandlerRegistry::class, $registry);

        $handler = $registry->getConfiguredHandler($name);
        self::assertInstanceOf(RangeAwareIOBinarydataHandlerInterface::class, $handler);

        return $handler;
    }
}
