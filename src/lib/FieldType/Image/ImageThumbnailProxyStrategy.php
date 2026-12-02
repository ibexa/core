<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Image;

use Exception;
use Ibexa\Contracts\Core\Repository\Strategy\ContentThumbnail\Field\FieldTypeBasedThumbnailStrategy;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Repository\Values\Content\Thumbnail;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\Repository\ProxyFactory\ProxyGeneratorInterface;
use ProxyManager\Proxy\LazyLoadingInterface;
use RuntimeException;

final class ImageThumbnailProxyStrategy implements FieldTypeBasedThumbnailStrategy
{
    private ImageThumbnailStrategy $imageThumbnailStrategy;

    private ProxyGeneratorInterface $proxyGenerator;

    public function __construct(
        ImageThumbnailStrategy $imageThumbnailStrategy,
        ProxyGeneratorInterface $proxyGenerator
    ) {
        $this->imageThumbnailStrategy = $imageThumbnailStrategy;
        $this->proxyGenerator = $proxyGenerator;
    }

    public function getFieldTypeIdentifier(): string
    {
        return $this->imageThumbnailStrategy->getFieldTypeIdentifier();
    }

    public function getThumbnail(
        Field $field,
        ?VersionInfo $versionInfo = null
    ): Thumbnail {
        $initializer = function (
            &$wrappedObject,
            LazyLoadingInterface $proxy,
            $method,
            array $parameters,
            &$initializer
        ) use ($field, $versionInfo): bool {
            $initializer = null;

            $wrappedObject = $this->imageThumbnailStrategy->getThumbnail($field, $versionInfo);

            if ($wrappedObject === null) {
                throw new RuntimeException(self::buildFailureMessage($field, $versionInfo));
            }

            return true;
        };

        return $this->proxyGenerator->createProxy(Thumbnail::class, $initializer);
    }

    private static function buildFailureMessage(
        Field $field,
        ?VersionInfo $versionInfo
    ): string {
        $contentDetails = '';
        if ($versionInfo !== null) {
            $contentInfo = $versionInfo->getContentInfo();
            $contentDetails = sprintf(
                ' of content ID %d%s, version %d',
                $contentInfo->getId(),
                self::buildContentTypeDetails($contentInfo),
                $versionInfo->getVersionNo(),
            );
        }

        return sprintf(
            'Failed to prepare thumbnail for field "%s" (ID: %s, field type: %s, language: %s)%s.',
            $field->getFieldDefinitionIdentifier(),
            $field->getId(),
            $field->getFieldTypeIdentifier(),
            $field->getLanguageCode(),
            $contentDetails,
        );
    }

    private static function buildContentTypeDetails(ContentInfo $contentInfo): string
    {
        try {
            return sprintf(' (content type: %s)', $contentInfo->getContentType()->getIdentifier());
        } catch (Exception $e) {
            return '';
        }
    }
}

class_alias(ImageThumbnailProxyStrategy::class, 'eZ\Publish\Core\FieldType\Image\ImageThumbnailProxyStrategy');
