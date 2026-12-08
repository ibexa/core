<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Helper;

use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as PersistenceLocationHandler;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content as APIContent;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location as APILocation;
use Ibexa\Core\Repository\LocationResolver\LocationResolver;
use Ibexa\Core\Repository\LocationResolver\PermissionAwareLocationResolver;
use Ibexa\Core\Repository\Values\Content\Location;

/**
 * Provides location(s) for a content. Handles unpublished content that does not have an actual location yet.
 */
class PreviewLocationProvider
{
    private LocationService $locationService;

    /** @var ContentService */
    private $contentService;

    /** @var PersistenceLocationHandler */
    private $locationHandler;

    private LocationResolver $locationResolver;

    public function __construct(
        LocationService $locationService,
        ContentService $contentService,
        PersistenceLocationHandler $locationHandler,
        ?LocationResolver $locationResolver = null
    ) {
        $this->locationService = $locationService;
        $this->contentService = $contentService;
        $this->locationHandler = $locationHandler;
        $this->locationResolver = $locationResolver ?? new PermissionAwareLocationResolver($locationService);
    }

    /**
     * Loads the main location for $contentId.
     *
     * If the content does not have a location (yet), but has a Location draft, it is returned instead.
     * Location drafts do not have an id (it is set to null), and can be tested using the isDraft() method.
     *
     * If the content doesn't have a location nor a location draft, null is returned.
     *
     * @deprecated Since 7.5.4, rather use loadMainLocationByContent.
     * @see loadMainLocationByContent
     *
     * @throws NotFoundException
     * @throws UnauthorizedException
     *
     * @param mixed $contentId
     *
     * @return APILocation|null
     */
    public function loadMainLocation($contentId)
    {
        return $this->loadMainLocationByContent(
            $this->contentService->loadContent($contentId)
        );
    }

    /**
     * Loads the main location for $content.
     *
     * If the content does not have a location (yet), but has a Location draft, it is returned instead.
     * Location drafts do not have an id (it is set to null), and can be tested using the isDraft() method.
     *
     * If the content doesn't have a location nor a location draft, null is returned.
     *
     * @param APIContent $content
     *
     * @return APILocation|null
     */
    public function loadMainLocationByContent(APIContent $content): ?APILocation
    {
        $contentInfo = $content
            ->getVersionInfo()
            ->getContentInfo();

        // mainLocationId already exists, content has been published at least once.
        if ($contentInfo->mainLocationId) {
            return $this->locationService->loadLocation($contentInfo->mainLocationId);
        }

        return $this->loadVirtualDraftLocation($content, $contentInfo);
    }

    /**
     * Loads a Location of $content the current user is allowed to read.
     *
     * Behaves like loadMainLocationByContent(), except that it falls back to another Location of
     * the Content item when the main one is not readable, instead of failing.
     *
     * @throws BadStateException
     * @throws NotFoundException
     * @throws UnauthorizedException
     */
    public function loadReadableLocationByContent(APIContent $content): ?APILocation
    {
        $contentInfo = $content
            ->getVersionInfo()
            ->getContentInfo();

        if ($contentInfo->mainLocationId) {
            return $this->locationResolver->resolveLocation($contentInfo);
        }

        return $this->loadVirtualDraftLocation($content, $contentInfo);
    }

    /**
     * Builds the virtual draft Location of never published Content, and null when it has no parent.
     */
    private function loadVirtualDraftLocation(
        APIContent $content,
        ContentInfo $contentInfo
    ): ?APILocation {
        if ($contentInfo->published) {
            return null;
        }

        // New Content, never published, create a virtual location object.
        // In cases content is missing locations this will return empty array
        $parentLocations = $this->locationHandler->loadParentLocationsForDraftContent($contentInfo->id);
        if (empty($parentLocations)) {
            return null;
        }

        // NOTE: Once Repository adds support for draft locations (and draft  location ops), then this can be removed
        return new Location(
            [
                'content' => $content,
                'contentInfo' => $contentInfo,
                'status' => Location::STATUS_DRAFT,
                'parentLocationId' => $parentLocations[0]->id,
                'depth' => $parentLocations[0]->depth + 1,
                'pathString' => $parentLocations[0]->pathString . 'x/',
            ]
        );
    }
}

class_alias(PreviewLocationProvider::class, 'eZ\Publish\Core\Helper\PreviewLocationProvider');
