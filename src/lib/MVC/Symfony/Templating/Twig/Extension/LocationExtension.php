<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\Templating\Twig\Extension;

use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Contracts\Core\Repository\Exceptions\ForbiddenException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Core\Repository\LocationResolver\LocationResolver;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @internal
 */
final class LocationExtension extends AbstractExtension
{
    private LocationResolver $locationResolver;

    public function __construct(LocationResolver $locationResolver)
    {
        $this->locationResolver = $locationResolver;
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'ibexa_resolve_location',
                [$this, 'resolveLocation'],
            ),
            new TwigFunction(
                'ibexa_resolve_parent_location',
                [$this, 'resolveParentLocation'],
            ),
        ];
    }

    /**
     * Returns the Content item's main Location, or the first one the current user can read,
     * and null when none of them is readable.
     */
    public function resolveLocation(ContentInfo $contentInfo): ?Location
    {
        try {
            return $this->locationResolver->resolveLocation($contentInfo);
        } catch (NotFoundException | ForbiddenException | BadStateException | UnauthorizedException $e) {
            return null;
        }
    }

    /**
     * Returns the Location's parent Location, and null when the current user cannot read it.
     */
    public function resolveParentLocation(Location $location): ?Location
    {
        $parentLocation = $location->getParentLocation();
        if ($parentLocation === null) {
            return null;
        }

        try {
            // the parent is a lazy proxy, so its permission check runs on the first method call
            $parentLocation->getContentId();
        } catch (NotFoundException | UnauthorizedException $e) {
            return null;
        }

        return $parentLocation;
    }
}
