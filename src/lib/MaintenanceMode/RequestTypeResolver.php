<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Symfony\Component\HttpFoundation\Request;

/**
 * Tells web, REST and GraphQL requests apart.
 *
 * @internal
 */
final class RequestTypeResolver
{
    public const TYPE_WEB = 'web';
    public const TYPE_REST = 'rest';
    public const TYPE_GRAPHQL = 'graphql';

    /**
     * A request is REST when ibexa/rest marked it so, or when its path matches the REST pattern. The pattern also
     * covers REST versions ibexa/rest does not mark, and works before ibexa/rest has run.
     *
     * @param string $restPathPattern regular expression, without delimiters, matched against the request path
     * @param string $graphQlPathPattern regular expression, without delimiters, matched against the request path
     *
     * @return self::TYPE_*
     */
    public function resolve(
        Request $request,
        string $restPathPattern,
        string $graphQlPathPattern
    ): string {
        if ($request->attributes->get('is_rest_request') === true || PathHelper::matches($request, $restPathPattern)) {
            return self::TYPE_REST;
        }

        if (PathHelper::matches($request, $graphQlPathPattern)) {
            return self::TYPE_GRAPHQL;
        }

        return self::TYPE_WEB;
    }
}
