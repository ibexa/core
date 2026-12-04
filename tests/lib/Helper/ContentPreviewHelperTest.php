<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\Helper;

use Ibexa\Contracts\Core\Repository\Values\Content\Content as APIContent;
use Ibexa\Contracts\Core\Repository\Values\Content\Location as APILocation;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Helper\ContentPreviewHelper;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessProviderInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessRouterInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(ContentPreviewHelper::class)]
final class ContentPreviewHelperTest extends TestCase
{
    private SiteAccess $originalSiteAccess;

    private SiteAccessService $siteAccessService;

    private ContentPreviewHelper $previewHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalSiteAccess = new SiteAccess('admin');
        $this->siteAccessService = new SiteAccessService(
            self::createStub(SiteAccessProviderInterface::class),
            self::createStub(ConfigResolverInterface::class),
            new EventDispatcher(),
            $this->originalSiteAccess
        );
        $siteAccessRouter = self::createStub(SiteAccessRouterInterface::class);
        $siteAccessRouter
            ->method('matchByName')
            ->willReturnCallback(static fn (string $name): SiteAccess => new SiteAccess($name));
        $this->previewHelper = new ContentPreviewHelper($siteAccessRouter, $this->siteAccessService);
    }

    public function testChangeConfigScope(): void
    {
        $previewSiteAccess = $this->previewHelper->changeConfigScope('site');

        self::assertSame('site', $previewSiteAccess->name);
        self::assertSame($previewSiteAccess, $this->siteAccessService->getCurrent());
    }

    public function testRestoreConfigScope(): void
    {
        $this->previewHelper->changeConfigScope('site');

        self::assertSame($this->originalSiteAccess, $this->previewHelper->restoreConfigScope());
        self::assertSame($this->originalSiteAccess, $this->siteAccessService->getCurrent());
    }

    public function testRestoreConfigScopeWithoutChangingItKeepsCurrentSiteAccess(): void
    {
        $siteAccess = $this->siteAccessService->changeSiteAccess(new SiteAccess('site'));

        self::assertSame($siteAccess, $this->previewHelper->restoreConfigScope());
        self::assertSame($siteAccess, $this->siteAccessService->getCurrent());
    }

    public function testRestoreConfigScopeDoesNotRestoreSiteAccessChangedByOthers(): void
    {
        $this->previewHelper->changeConfigScope('site');
        $siteAccess = $this->siteAccessService->changeSiteAccess(new SiteAccess('fragment'));

        self::assertSame($siteAccess, $this->previewHelper->restoreConfigScope());
        self::assertSame($siteAccess, $this->siteAccessService->getCurrent());
    }

    public function testGetOriginalSiteAccessReturnsCurrentSiteAccessWhenPreviewIsNotActive(): void
    {
        self::assertSame($this->originalSiteAccess, $this->previewHelper->getOriginalSiteAccess());
    }

    public function testGetOriginalSiteAccessReturnsSiteAccessCurrentWhenPreviewWasActivated(): void
    {
        $this->previewHelper->setPreviewActive(true);
        $this->previewHelper->changeConfigScope('site');

        self::assertSame($this->originalSiteAccess, $this->previewHelper->getOriginalSiteAccess());
    }

    public function testPreviewActive(): void
    {
        self::assertFalse($this->previewHelper->isPreviewActive());
        $this->previewHelper->setPreviewActive(true);
        self::assertTrue($this->previewHelper->isPreviewActive());
        $this->previewHelper->setPreviewActive(false);
        self::assertFalse($this->previewHelper->isPreviewActive());
    }

    public function testPreviewedContent(): void
    {
        self::assertNull($this->previewHelper->getPreviewedContent());
        $content = self::createStub(APIContent::class);
        $this->previewHelper->setPreviewedContent($content);
        self::assertSame($content, $this->previewHelper->getPreviewedContent());
    }

    public function testPreviewedLocation(): void
    {
        self::assertNull($this->previewHelper->getPreviewedLocation());
        $location = self::createStub(APILocation::class);
        $this->previewHelper->setPreviewedLocation($location);
        self::assertSame($location, $this->previewHelper->getPreviewedLocation());
    }
}
