<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Bundle\IO\FieldType\Image;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\FieldType\Image\ImageThumbnailProxyStrategy;
use Ibexa\Core\FieldType\Image\ImageThumbnailStrategy;
use Ibexa\Core\Repository\ProxyFactory\ProxyGenerator;
use Ibexa\Core\Repository\ProxyFactory\ProxyGeneratorInterface;
use Ibexa\Core\Repository\Values\Content\VersionInfo as CoreVersionInfo;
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

    /**
     * @return iterable<string, array{?VersionInfo, string}>
     */
    public static function provideForGetThumbnailThrowsExceptionIfWrappedObjectIsNull(): iterable
    {
        yield 'with version info' => [
            new CoreVersionInfo([
                'versionNo' => 4,
                'contentInfo' => new ContentInfo(['id' => 142]),
            ]),
            'Failed to prepare thumbnail for field "image" (ID: 449, field type: ezimage, language: eng-GB)'
            . ' of content ID 142, version 4.',
        ];

        yield 'without version info' => [
            null,
            'Failed to prepare thumbnail for field "image" (ID: 449, field type: ezimage, language: eng-GB).',
        ];
    }
}
