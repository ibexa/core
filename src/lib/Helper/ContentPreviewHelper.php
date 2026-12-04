<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Helper;

use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessRouterInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;

class ContentPreviewHelper
{
    private ?SiteAccess $originalSiteAccess = null;

    /** @var list<SiteAccess> */
    private array $changedSiteAccesses = [];

    /** @var bool */
    private $previewActive = false;

    /** @var Content */
    private $previewedContent;

    /** @var Location */
    private $previewedLocation;

    public function __construct(
        protected SiteAccessRouterInterface $siteAccessRouter,
        private readonly SiteAccessServiceInterface $siteAccessService
    ) {}

    /**
     * Returns the SiteAccess that was current when preview was activated.
     */
    public function getOriginalSiteAccess(): ?SiteAccess
    {
        return $this->originalSiteAccess ?? $this->siteAccessService->getCurrent();
    }

    /**
     * Switches configuration scope to $siteAccessName and returns the new SiteAccess to use for preview.
     *
     * @param string $siteAccessName
     *
     * @return SiteAccess
     */
    public function changeConfigScope($siteAccessName)
    {
        $siteAccess = $this->siteAccessService->changeSiteAccess(
            $this->siteAccessRouter->matchByName($siteAccessName)
        );
        $this->changedSiteAccesses[] = $siteAccess;

        return $siteAccess;
    }

    /**
     * Restores the config scope changed by the last changeConfigScope() call, if it is still current.
     */
    public function restoreConfigScope(): ?SiteAccess
    {
        $changedSiteAccess = array_pop($this->changedSiteAccesses);
        if ($changedSiteAccess === null || $changedSiteAccess !== $this->siteAccessService->getCurrent()) {
            return $this->siteAccessService->getCurrent();
        }

        return $this->siteAccessService->restoreSiteAccess();
    }

    /**
     * @return bool
     */
    public function isPreviewActive()
    {
        return $this->previewActive;
    }

    /**
     * @param bool $previewActive
     */
    public function setPreviewActive($previewActive)
    {
        $this->previewActive = (bool)$previewActive;
        $this->originalSiteAccess = $this->previewActive ? $this->siteAccessService->getCurrent() : null;
    }

    /**
     * @return Content
     */
    public function getPreviewedContent()
    {
        return $this->previewedContent;
    }

    /**
     * @param Content $previewedContent
     */
    public function setPreviewedContent(Content $previewedContent)
    {
        $this->previewedContent = $previewedContent;
    }

    /**
     * @return Location
     */
    public function getPreviewedLocation()
    {
        return $this->previewedLocation;
    }

    /**
     * @param Location $previewedLocation
     */
    public function setPreviewedLocation(Location $previewedLocation)
    {
        $this->previewedLocation = $previewedLocation;
    }
}
