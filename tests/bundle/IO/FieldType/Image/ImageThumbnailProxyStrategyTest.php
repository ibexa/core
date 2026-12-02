<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Bundle\IO\FieldType\Image;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\FieldType\Image\ImageThumbnailProxyStrategy;
use Ibexa\Core\FieldType\Image\ImageThumbnailStrategy;
use Ibexa\Core\Repository\ProxyFactory\ProxyGenerator;
use Ibexa\Core\Repository\ProxyFactory\ProxyGeneratorInterface;
use Ibexa\Core\Repository\Values\Content\VersionInfo as CoreVersionInfo;
use Ibexa\Core\Repository\Values\ContentType\ContentType as CoreContentType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImageThumbnailProxyStrategyTest extends TestCase
{
    /** @var ImageThumbnailStrategy&MockObject */
    private ImageThumbnailStrategy $imageThumbnailStrategyMock;

    private ProxyGeneratorInterface $proxyGeneratorMock;

    private ImageThumbnailProxyStrategy $strategy;

    protected function setUp(): void
    {
        $this->imageThumbnailStrategyMock = $this->createMock(ImageThumbnailStrategy::class);
        $this->proxyGeneratorMock = new ProxyGenerator(__DIR__ . '/../../../../../var/proxy');

        $this->strategy = new ImageThumbnailProxyStrategy(
            $this->imageThumbnailStrategyMock,
            $this->proxyGeneratorMock,
        );
    }

    /**
     * @dataProvider provideForGetThumbnailThrowsExceptionIfWrappedObjectIsNull
     */
    public function testGetThumbnailThrowsExceptionIfWrappedObjectIsNull(
        ?VersionInfo $versionInfo,
        string $expectedMessage
    ): void {
        $this->assertThumbnailInitializationFails($versionInfo, $expectedMessage);
    }

    /**
     * @return iterable<string, array{?VersionInfo, string}>
     */
    public static function provideForGetThumbnailThrowsExceptionIfWrappedObjectIsNull(): iterable
    {
        yield 'with version info' => [
            self::createVersionInfo(new CoreContentType(['identifier' => 'image'])),
            'Failed to prepare thumbnail for field "image" (ID: 449, field type: ezimage, language: eng-GB)'
            . ' of content ID 142 (content type: image), version 4.',
        ];

        yield 'without version info' => [
            null,
            'Failed to prepare thumbnail for field "image" (ID: 449, field type: ezimage, language: eng-GB).',
        ];
    }

    public function testGetThumbnailExceptionOmitsContentTypeIfItCannotBeLoaded(): void
    {
        $contentType = $this->createStub(ContentType::class);
        $contentType
            ->method('getIdentifier')
            ->willThrowException(new NotFoundException('ContentType', 5));

        $this->assertThumbnailInitializationFails(
            self::createVersionInfo($contentType),
            'Failed to prepare thumbnail for field "image" (ID: 449, field type: ezimage, language: eng-GB)'
            . ' of content ID 142, version 4.',
        );
    }

    private static function createVersionInfo(ContentType $contentType): VersionInfo
    {
        return new CoreVersionInfo([
            'versionNo' => 4,
            'contentInfo' => new ContentInfo([
                'id' => 142,
                'contentType' => $contentType,
            ]),
        ]);
    }

    private function assertThumbnailInitializationFails(
        ?VersionInfo $versionInfo,
        string $expectedMessage
    ): void {
        $field = new Field([
            'id' => 449,
            'fieldDefIdentifier' => 'image',
            'languageCode' => 'eng-GB',
            'fieldTypeIdentifier' => 'ezimage',
        ]);

        $this->imageThumbnailStrategyMock
            ->expects(self::once())
            ->method('getThumbnail')
            ->with($field, $versionInfo)
            ->willReturn(null);

        $thumbnail = $this->strategy->getThumbnail($field, $versionInfo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        // Initialize proxy
        // @phpstan-ignore expr.resultUnused
        $thumbnail->mimeType;
    }
}
