<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Image;

use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\FieldType\Image\Value as ImageValue;
use Ibexa\Core\MVC\Symfony\Event\PostSiteAccessMatchEvent;
use Ibexa\Core\MVC\Symfony\MVCEvents;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The persistence cache is shared by all SiteAccesses.
 * The one which loads an image first must not decide the image URI for the others.
 *
 * @covers \Ibexa\Core\FieldType\Image\ImageStorage::getFieldData
 * @covers \Ibexa\Core\FieldType\Image\Type::fromPersistenceValue
 */
final class ImageUriSiteAccessTest extends IbexaKernelTestCase
{
    private const HOST_PREFIX = ImageUriSiteAccessTestKernel::HOST_PREFIX_SITE_ACCESS;
    private const PATH_PREFIX = ImageUriSiteAccessTestKernel::PATH_PREFIX_SITE_ACCESS;
    private const CUSTOM_HANDLER = ImageUriSiteAccessTestKernel::CUSTOM_HANDLER_SITE_ACCESS;

    private const EXPECTED_URI_FORMATS = [
        self::HOST_PREFIX => 'https://static.example.com/var/storage/images/%s.png',
        self::PATH_PREFIX => '/var/storage/images/%s.png',
        self::CUSTOM_HANDLER => 'https://bucket.example.com/images/%s.png?v=1',
    ];

    private const IMAGE_PATH = __DIR__ . '/../Repository/_fixtures/image/square.png';

    protected static function getKernelClass(): string
    {
        return ImageUriSiteAccessTestKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::loadSchema();
        self::loadFixtures();
        self::setAdministratorUser();
    }

    /**
     * @dataProvider provideSiteAccessOrder
     */
    public function testImageUriUsesIOConfigOfCurrentSiteAccess(
        string $firstSiteAccess,
        string $secondSiteAccess
    ): void {
        $contentId = $this->publishImage();
        $this->clearPersistenceCache();

        $this->matchSiteAccess($firstSiteAccess);
        self::assertStringMatchesFormat(
            self::EXPECTED_URI_FORMATS[$firstSiteAccess],
            $this->loadImageUri($contentId)
        );

        $this->matchSiteAccess($secondSiteAccess);
        self::assertStringMatchesFormat(
            self::EXPECTED_URI_FORMATS[$secondSiteAccess],
            $this->loadImageUri($contentId)
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSiteAccessOrder(): iterable
    {
        yield 'prefix with a host cached first' => [self::HOST_PREFIX, self::PATH_PREFIX];
        yield 'path prefix cached first' => [self::PATH_PREFIX, self::HOST_PREFIX];
        yield 'default handler cached first' => [self::PATH_PREFIX, self::CUSTOM_HANDLER];
        yield 'custom handler cached first' => [self::CUSTOM_HANDLER, self::PATH_PREFIX];
    }

    private function publishImage(): int
    {
        $contentService = self::getContentService();
        $contentType = self::getContentTypeService()->loadContentTypeByIdentifier('image');

        $createStruct = $contentService->newContentCreateStruct($contentType, 'eng-GB');
        $createStruct->setField('name', 'Image');
        $createStruct->setField('image', new ImageValue([
            'fileName' => 'square.png',
            'inputUri' => self::IMAGE_PATH,
            'fileSize' => filesize(self::IMAGE_PATH),
        ]));
        $draft = $contentService->createContent($createStruct);

        return $contentService->publishVersion($draft->getVersionInfo())->getId();
    }

    private function loadImageUri(int $contentId): string
    {
        $value = self::getContentService()->loadContent($contentId)->getFieldValue('image');
        self::assertInstanceOf(ImageValue::class, $value);
        self::assertIsString($value->uri);

        return $value->uri;
    }

    private function clearPersistenceCache(): void
    {
        self::getServiceByClassName(TagAwareAdapterInterface::class, 'ibexa.cache_pool')->clear();
    }

    /**
     * Does what SiteAccessMatchListener does for a main request: SiteAccessListener copies the matched
     * SiteAccess into the shared SiteAccess service object.
     */
    private function matchSiteAccess(string $siteAccessName): void
    {
        self::getServiceByClassName(EventDispatcherInterface::class, 'event_dispatcher')->dispatch(
            new PostSiteAccessMatchEvent(
                new SiteAccess($siteAccessName, 'header'),
                Request::create('/'),
                HttpKernelInterface::MAIN_REQUEST
            ),
            MVCEvents::SITEACCESS
        );
    }
}
