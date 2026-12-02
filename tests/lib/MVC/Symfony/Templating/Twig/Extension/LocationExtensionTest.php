<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Templating\Twig\Extension;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location as APILocation;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Base\Exceptions\UnauthorizedException;
use Ibexa\Core\MVC\Symfony\Templating\Twig\Extension\LocationExtension;
use Ibexa\Core\Repository\LocationResolver\LocationResolver;
use Ibexa\Core\Repository\Values\Content\Location;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\MVC\Symfony\Templating\Twig\Extension\LocationExtension
 */
final class LocationExtensionTest extends TestCase
{
    private const LOCATION_ID = 101;
    private const CONTENT_ID = 42;

    /** @var LocationResolver&MockObject */
    private LocationResolver $locationResolver;

    private LocationExtension $extension;

    protected function setUp(): void
    {
        $this->locationResolver = $this->createMock(LocationResolver::class);
        $this->extension = new LocationExtension($this->locationResolver);
    }

    public function testResolveLocation(): void
    {
        $contentInfo = new ContentInfo(['id' => self::CONTENT_ID]);
        $location = new Location(['id' => self::LOCATION_ID]);

        $this->locationResolver
            ->expects(self::once())
            ->method('resolveLocation')
            ->with($contentInfo)
            ->willReturn($location);

        self::assertSame($location, $this->extension->resolveLocation($contentInfo));
    }

    public function testResolveLocationReturnsNullWhenNoLocationIsReadable(): void
    {
        $contentInfo = new ContentInfo(['id' => self::CONTENT_ID]);

        $this->locationResolver
            ->expects(self::once())
            ->method('resolveLocation')
            ->with($contentInfo)
            ->willThrowException(new UnauthorizedException('content', 'read'));

        self::assertNull($this->extension->resolveLocation($contentInfo));
    }

    public function testResolveLocationReturnsNullWhenContentHasNoLocation(): void
    {
        $contentInfo = new ContentInfo(['id' => self::CONTENT_ID]);

        $this->locationResolver
            ->expects(self::once())
            ->method('resolveLocation')
            ->with($contentInfo)
            ->willThrowException(new NotFoundException('Location', self::CONTENT_ID));

        self::assertNull($this->extension->resolveLocation($contentInfo));
    }

    public function testResolveParentLocation(): void
    {
        $parentLocation = new Location(['id' => 1, 'contentInfo' => new ContentInfo(['id' => 2])]);
        $location = new Location(['id' => self::LOCATION_ID, 'parentLocation' => $parentLocation]);

        self::assertSame($parentLocation, $this->extension->resolveParentLocation($location));
    }

    public function testResolveParentLocationReturnsNullWhenParentIsNotReadable(): void
    {
        // the parent is a lazy proxy: the accessor hands it back, the permission check runs on
        // the first method call
        $parentLocation = $this->createMock(APILocation::class);
        $parentLocation
            ->expects(self::once())
            ->method('getContentId')
            ->willThrowException(new UnauthorizedException('content', 'read'));

        $location = new Location(['id' => self::LOCATION_ID, 'parentLocation' => $parentLocation]);

        self::assertNull($this->extension->resolveParentLocation($location));
    }

    public function testResolveParentLocationReturnsNullWhenLocationHasNoParent(): void
    {
        $location = new Location(['id' => self::LOCATION_ID]);

        self::assertNull($this->extension->resolveParentLocation($location));
    }
}
