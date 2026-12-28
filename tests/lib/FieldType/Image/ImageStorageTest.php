<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\FieldType\Image;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\Image\AliasCleanerInterface;
use Ibexa\Core\FieldType\Image\ImageStorage;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway;
use Ibexa\Core\FieldType\Image\PathGenerator;
use Ibexa\Core\FieldType\Validator\FileExtensionBlackListValidator;
use Ibexa\Core\IO\FilePathNormalizerInterface;
use Ibexa\Core\IO\IOBinarydataHandler;
use Ibexa\Core\IO\IOBinarydataHandler\Flysystem;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\MetadataHandler;
use Ibexa\Core\IO\UrlDecorator\AbsolutePrefix;
use Ibexa\Core\IO\Values\BinaryFile;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\FieldType\Image\ImageStorage
 */
final class ImageStorageTest extends TestCase
{
    private const BINARY_FILE_ID = '1/2/3/image.jpg';

    /**
     * @dataProvider provideDataForTestGetFieldData
     */
    public function testGetFieldData(
        string $urlPrefix,
        string $uri,
        ?string $expectedSpiBinaryFileId
    ): void {
        $data = $this->getData($this->getFieldData($uri, $this->createBinarydataHandler($urlPrefix)));

        self::assertSame($uri, $data['uri']);
        self::assertSame($expectedSpiBinaryFileId, $data[ImageStorage::SPI_BINARY_FILE_ID_KEY] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function provideDataForTestGetFieldData(): iterable
    {
        yield 'path prefix' => [
            'var/site/storage',
            '/var/site/storage/images/1/2/3/image.jpg',
            'images/1/2/3/image.jpg',
        ];

        yield 'prefix with a host' => [
            'https://static.example.com/var/site/storage',
            'https://static.example.com/var/site/storage/images/1/2/3/image.jpg',
            'images/1/2/3/image.jpg',
        ];

        yield 'URI not built with the prefix' => [
            'var/site/storage',
            'https://cdn.example.com/custom/1/2/3/image.jpg',
            null,
        ];

        yield 'URI which cannot be rebuilt from the binary file ID' => [
            'var/site/storage',
            '/var/site/storage//images/1/2/3/image.jpg',
            null,
        ];
    }

    private function getFieldData(
        string $binaryFileUri,
        IOBinarydataHandler $binarydataHandler
    ): Field {
        $ioService = $this->createStub(IOServiceInterface::class);
        $ioService->method('loadBinaryFile')->willReturnMap([
            [
                self::BINARY_FILE_ID,
                new BinaryFile(['id' => self::BINARY_FILE_ID, 'size' => 123, 'uri' => $binaryFileUri]),
            ],
        ]);

        $storage = new ImageStorage(
            $this->createStub(Gateway::class),
            $ioService,
            $this->createStub(PathGenerator::class),
            $this->createStub(MetadataHandler::class),
            $this->createStub(AliasCleanerInterface::class),
            $this->createStub(FilePathNormalizerInterface::class),
            $this->createStub(FileExtensionBlackListValidator::class),
            $binarydataHandler
        );

        $field = new Field([
            'id' => 7,
            'value' => new FieldValue(['data' => ['id' => self::BINARY_FILE_ID]]),
        ]);
        $versionInfo = new VersionInfo([
            'versionNo' => 1,
            'contentInfo' => new ContentInfo(['id' => 42]),
        ]);

        $storage->getFieldData($versionInfo, $field, []);

        return $field;
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(Field $field): array
    {
        $data = $field->value->data;
        self::assertIsArray($data);

        return $data;
    }

    private function createBinarydataHandler(string $urlPrefix): Flysystem
    {
        $ioConfigProvider = $this->createStub(IOConfigProvider::class);
        $ioConfigProvider->method('getUrlPrefix')->willReturn($urlPrefix);

        return new Flysystem($this->createStub(FilesystemOperator::class), new AbsolutePrefix($ioConfigProvider));
    }
}
