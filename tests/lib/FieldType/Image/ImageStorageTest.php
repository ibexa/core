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
use Ibexa\Core\FieldType\Image\Type as ImageType;
use Ibexa\Core\FieldType\Validator\FileExtensionBlackListValidator;
use Ibexa\Core\IO\FilePathNormalizerInterface;
use Ibexa\Core\IO\IOConfigProvider;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\MetadataHandler;
use Ibexa\Core\IO\UrlDecorator;
use Ibexa\Core\IO\UrlDecorator\AbsolutePrefix;
use Ibexa\Core\IO\Values\BinaryFile;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\FieldType\Image\ImageStorage
 */
final class ImageStorageTest extends TestCase
{
    private const BINARY_FILE_ID = '1/2/3/image.jpg';

    public function testGetFieldDataStoresUriWithoutUrlPrefix(): void
    {
        $field = $this->getFieldData(
            '/var/site/storage/images/1/2/3/image.jpg',
            $this->createUrlDecorator('var/site/storage')
        );

        self::assertSame('/var/site/storage/images/1/2/3/image.jpg', $this->getData($field)['uri']);
        self::assertSame('images/1/2/3/image.jpg', $this->getData($field)[ImageStorage::UNDECORATED_URI_KEY]);
    }

    public function testGetFieldDataStoresUriWithoutUrlPrefixContainingHost(): void
    {
        $field = $this->getFieldData(
            'https://static.example.com/var/site/storage/images/1/2/3/image.jpg',
            $this->createUrlDecorator('https://static.example.com/var/site/storage')
        );

        self::assertSame('images/1/2/3/image.jpg', $this->getData($field)[ImageStorage::UNDECORATED_URI_KEY]);
    }

    public function testGetFieldDataSkipsUriNotBuiltWithUrlPrefix(): void
    {
        $field = $this->getFieldData(
            'https://cdn.example.com/custom/1/2/3/image.jpg',
            $this->createUrlDecorator('var/site/storage')
        );

        self::assertSame('https://cdn.example.com/custom/1/2/3/image.jpg', $this->getData($field)['uri']);
        self::assertArrayNotHasKey(ImageStorage::UNDECORATED_URI_KEY, $this->getData($field));
    }

    public function testGetFieldDataSkipsUriWhichCannotBeRebuiltFromUndecoratedUri(): void
    {
        $field = $this->getFieldData(
            '/var/site/storage//images/1/2/3/image.jpg',
            $this->createUrlDecorator('var/site/storage')
        );

        self::assertSame('/var/site/storage//images/1/2/3/image.jpg', $this->getData($field)['uri']);
        self::assertArrayNotHasKey(ImageStorage::UNDECORATED_URI_KEY, $this->getData($field));
    }

    public function testGetFieldDataWithoutUrlDecorator(): void
    {
        $field = $this->getFieldData('/var/site/storage/images/1/2/3/image.jpg', null);

        self::assertSame('/var/site/storage/images/1/2/3/image.jpg', $this->getData($field)['uri']);
        self::assertArrayNotHasKey(ImageStorage::UNDECORATED_URI_KEY, $this->getData($field));
    }

    /**
     * The persistence cache hands the field data loaded for one SiteAccess to every other SiteAccess.
     *
     * @dataProvider provideUrlPrefixesOfLoadingAndReadingSiteAccess
     */
    public function testFieldValueUriUsesUrlPrefixOfReadingSiteAccess(
        string $loadingUrlPrefix,
        string $loadedUri,
        string $readingUrlPrefix,
        string $expectedUri
    ): void {
        $field = $this->getFieldData($loadedUri, $this->createUrlDecorator($loadingUrlPrefix));
        $fieldType = new ImageType([], [], $this->createUrlDecorator($readingUrlPrefix));

        $value = $fieldType->fromPersistenceValue($field->value);

        self::assertSame($expectedUri, $value->uri);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public function provideUrlPrefixesOfLoadingAndReadingSiteAccess(): iterable
    {
        yield 'loaded with a host prefix, read with a path prefix' => [
            'https://static.example.com/var/site/storage',
            'https://static.example.com/var/site/storage/images/1/2/3/image.jpg',
            'var/site/storage',
            '/var/site/storage/images/1/2/3/image.jpg',
        ];

        yield 'loaded with a path prefix, read with a host prefix' => [
            'var/site/storage',
            '/var/site/storage/images/1/2/3/image.jpg',
            'https://static.example.com/var/site/storage',
            'https://static.example.com/var/site/storage/images/1/2/3/image.jpg',
        ];

        yield 'loaded and read with the same prefix' => [
            'var/site/storage',
            '/var/site/storage/images/1/2/3/image.jpg',
            'var/site/storage',
            '/var/site/storage/images/1/2/3/image.jpg',
        ];
    }

    private function getFieldData(
        string $binaryFileUri,
        ?UrlDecorator $urlDecorator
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
            $urlDecorator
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

    private function createUrlDecorator(string $urlPrefix): AbsolutePrefix
    {
        $ioConfigProvider = $this->createStub(IOConfigProvider::class);
        $ioConfigProvider->method('getUrlPrefix')->willReturn($urlPrefix);

        return new AbsolutePrefix($ioConfigProvider);
    }
}
