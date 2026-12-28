<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
final class PathHelper
{
    /**
     * Returns the request path as sent, and without the SiteAccess prefix when it differs (URI matching).
     *
     * @return string[]
     */
    public static function getPaths(Request $request): array
    {
        $paths = [$request->getPathInfo()];

        $semantic = $request->attributes->get('semanticPathinfo');
        if (is_string($semantic) && $semantic !== '' && $semantic !== $paths[0]) {
            $paths[] = $semantic;
        }

        return $paths;
    }

    /**
     * Wraps a pattern without delimiters into a regular expression.
     *
     * A control character is the delimiter, so that any character can be used in the pattern. The D modifier makes
     * `$` match only at the very end: the SiteAccess path is URL-decoded, and "/path%0A" must not match "^/path$".
     */
    public static function toRegex(string $pattern): string
    {
        return "\x01" . $pattern . "\x01D";
    }

    /**
     * @param string $pattern regular expression without delimiters, validated when the configuration is loaded
     */
    public static function matches(
        Request $request,
        string $pattern
    ): bool {
        if ($pattern === '') {
            return false;
        }

        $regex = self::toRegex($pattern);

        foreach (self::getPaths($request) as $path) {
            if (preg_match($regex, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $patterns regular expressions without delimiters
     */
    public static function matchesAny(
        Request $request,
        array $patterns
    ): bool {
        foreach ($patterns as $pattern) {
            if (self::matches($request, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
