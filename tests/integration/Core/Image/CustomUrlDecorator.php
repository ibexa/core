<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Image;

use Ibexa\Core\IO\UrlDecorator;

/**
 * Builds URIs which cannot be built with `io.url_prefix` alone, like a handler of a cloud storage could do.
 */
final class CustomUrlDecorator implements UrlDecorator
{
    private const PREFIX = 'https://bucket.example.com/';
    private const SUFFIX = '?v=1';

    private UrlDecorator $defaultUrlDecorator;

    public function __construct(UrlDecorator $defaultUrlDecorator)
    {
        $this->defaultUrlDecorator = $defaultUrlDecorator;
    }

    public function decorate($id): string
    {
        return self::PREFIX . $id . self::SUFFIX;
    }

    /**
     * Accepts default URIs too: ImageConverter passes them to the handler of the current SiteAccess.
     *
     * @param string $url
     */
    public function undecorate($url): string
    {
        if (strpos($url, self::PREFIX) !== 0) {
            return $this->defaultUrlDecorator->undecorate($url);
        }

        return substr($url, strlen(self::PREFIX), -strlen(self::SUFFIX));
    }
}
