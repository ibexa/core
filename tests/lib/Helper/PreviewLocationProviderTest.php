<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\Helper;

use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as SPILocationHandler;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo as APIContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location as APILocation;
use Ibexa\Core\Base\Exceptions\UnauthorizedException;
use Ibexa\Core\Helper\PreviewLocationProvider;
use Ibexa\Core\Repository\Values\Content\Content;
use Ibexa\Core\Repository\Values\Content\Location;
use Ibexa\Core\Repository\Values\Content\VersionInfo;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PreviewLocationProviderTest extends TestCase
{
    /** @var LocationService|MockObject */
    private $contentService;

    /** @var LocationService|MockObject */
    private $locationService;

    /** @var SPILocationHandler|MockObject */
    private $locationHandler;

    /** @var PreviewLocationProvider */
    private $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contentService = $this->createMock(ContentService::class);
        $this->locationService = $this->createMock(LocationService::class);
        $this->locationHandler = $this->createMock(SPILocationHandler::class);
        $this->provider = new PreviewLocationProvider($this->locationService, $this->contentService, $this->locationHandler);
    }

    public function testGetPreviewLocationDraft()
    {
        $contentId = 123;
        $parentLocationId = 456;
        $content = $this->getContentMock($contentId);

        $this->contentService
            ->expects($this->once())
            ->method('loadContent')
            ->with($contentId)
            ->willReturn($content);

        $this->locationService
            ->expects($this->never())
            ->method('loadLocation');

        $this->locationHandler
            ->expects($this->once())
            ->method('loadParentLocationsForDraftContent')
            ->with($contentId)
            ->will($this->returnValue([new Location(['id' => $parentLocationId])]));

        $location = $this->provider->loadMainLocation($contentId);
        $this->assertInstanceOf(APILocation::class, $location);
        $this->assertSame($content, $location->getContent());
        $this->assertNull($location->id);
        $this->assertEquals($parentLocationId, $location->parentLocationId);
    }

    public function testGetPreviewLocation()
    {
        $contentId = 123;
        $locationId = 456;
        $content = $this->getContentMock($contentId, $locationId);

        $location = $this
            ->getMockBuilder(Location::class)
            ->setConstructorArgs([['id' => $locationId, 'content' => $content]])
            ->getMockForAbstractClass();

        $this->contentService
            ->expects($this->once())
            ->method('loadContent')
            ->with($contentId)
            ->willReturn($content);

        $this->locationService
            ->expects($this->once())
            ->method('loadLocation')
            ->with($locationId)
            ->will($this->returnValue($location));

        $this->locationHandler->expects($this->never())->method('loadParentLocationsForDraftContent');

        $returnedLocation = $this->provider->loadMainLocation($contentId);
        $this->assertSame($location, $returnedLocation);
        $this->assertSame($content, $location->getContent());
    }

    public function testLoadReadableLocationByContentFallsBackToReadableLocation(): void
    {
        $contentId = 123;
        $mainLocationId = 456;
        $readableLocationId = 789;
        $content = $this->getContentMock($contentId, $mainLocationId, true);

        $readableLocation = new Location(['id' => $readableLocationId]);

        $this->locationService
            ->expects($this->once())
            ->method('loadLocation')
            ->with($mainLocationId)
            ->willThrowException(new UnauthorizedException('content', 'read'));

        $this->locationService
            ->expects($this->once())
            ->method('loadLocations')
            ->willReturn([$readableLocation]);

        $this->locationHandler->expects($this->never())->method('loadParentLocationsForDraftContent');

        $this->assertSame($readableLocation, $this->provider->loadReadableLocationByContent($content));
    }

    public function testLoadMainLocationByContentKeepsLoadingTheMainLocation(): void
    {
        $contentId = 123;
        $mainLocationId = 456;
        $content = $this->getContentMock($contentId, $mainLocationId, true);

        $mainLocation = new Location(['id' => $mainLocationId]);

        $this->locationService
            ->expects($this->once())
            ->method('loadLocation')
            ->with($mainLocationId)
            ->willReturn($mainLocation);

        $this->locationService->expects($this->never())->method('loadLocations');
        $this->locationHandler->expects($this->never())->method('loadParentLocationsForDraftContent');

        $this->assertSame($mainLocation, $this->provider->loadMainLocationByContent($content));
    }

    public function testGetPreviewLocationNoLocation()
    {
        $contentId = 123;
        $content = $this->getContentMock($contentId);

        $this->contentService
            ->expects($this->once())
            ->method('loadContent')
            ->with($contentId)
            ->willReturn($content);

        $this->locationHandler
            ->expects($this->once())
            ->method('loadParentLocationsForDraftContent')
            ->with($contentId)
            ->will($this->returnValue([]));

        $this->locationHandler->expects($this->never())->method('loadLocationsByContent');

        $this->assertNull($this->provider->loadMainLocation($contentId));
    }

    private function getContentMock(
        int $contentId,
        ?int $mainLocationId = null,
        bool $published = false
    ): Content {
        $contentInfo = new APIContentInfo([
            'id' => $contentId,
            'mainLocationId' => $mainLocationId,
            'published' => $published,
        ]);

        $versionInfo = $this->createMock(VersionInfo::class);
        $versionInfo->expects($this->once())
            ->method('getContentInfo')
            ->willReturn($contentInfo);

        $content = $this->createMock(Content::class);
        $content->expects($this->once())
            ->method('getVersionInfo')
            ->willReturn($versionInfo);

        return $content;
    }
}

class_alias(PreviewLocationProviderTest::class, 'eZ\Publish\Core\Helper\Tests\PreviewLocationProviderTest');
