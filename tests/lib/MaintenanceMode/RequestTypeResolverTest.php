<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\RequestTypeResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @covers \Ibexa\Core\MaintenanceMode\RequestTypeResolver
 * @covers \Ibexa\Core\MaintenanceMode\PathHelper
 */
final class RequestTypeResolverTest extends TestCase
{
    private const REST_PATTERN = '^/api/ibexa/';
    private const GRAPHQL_PATTERN = '^/graphql(/|$)';

    /**
     * @dataProvider provideRequests
     *
     * @param array<string, mixed> $attributes
     */
    public function testResolve(
        string $uri,
        array $attributes,
        string $restPattern,
        string $graphQlPattern,
        string $expected
    ): void {
        $request = Request::create($uri);
        $request->attributes->add($attributes);

        self::assertSame($expected, (new RequestTypeResolver())->resolve($request, $restPattern, $graphQlPattern));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string, string}>
     */
    public function provideRequests(): iterable
    {
        $rest = self::REST_PATTERN;
        $graphQl = self::GRAPHQL_PATTERN;

        yield 'web page' => ['/products', [], $rest, $graphQl, RequestTypeResolver::TYPE_WEB];
        yield 'rest by attribute' => ['/custom-rest/content', ['is_rest_request' => true], $rest, $graphQl, RequestTypeResolver::TYPE_REST];
        yield 'rest attribute must be strictly true' => ['/api', ['is_rest_request' => 'yes'], $rest, $graphQl, RequestTypeResolver::TYPE_WEB];
        yield 'rest v2 by path' => ['/api/ibexa/v2/content', [], $rest, $graphQl, RequestTypeResolver::TYPE_REST];
        yield 'rest v3 by path, not marked by ibexa/rest' => ['/api/ibexa/v3/products', [], $rest, $graphQl, RequestTypeResolver::TYPE_REST];
        yield 'rest by path without siteaccess prefix' => ['/site/api/ibexa/v2/content', ['semanticPathinfo' => '/api/ibexa/v2/content'], $rest, $graphQl, RequestTypeResolver::TYPE_REST];
        yield 'empty pattern leaves only the attribute' => ['/api/ibexa/v3/products', [], '', $graphQl, RequestTypeResolver::TYPE_WEB];
        yield 'graphql by path' => ['/graphql', [], $rest, $graphQl, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'graphql sub path' => ['/graphql/batch', [], $rest, $graphQl, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'page whose path only starts with graphql' => ['/graphql-guide', [], $rest, $graphQl, RequestTypeResolver::TYPE_WEB];
        yield 'graphql by path without siteaccess prefix' => ['/site/graphql', ['semanticPathinfo' => '/graphql'], $rest, $graphQl, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'custom graphql pattern' => ['/gql/v1', [], $rest, '^/gql', RequestTypeResolver::TYPE_GRAPHQL];
        yield 'end anchor does not match before a decoded trailing newline' => ['/site/graphql%0A', ['semanticPathinfo' => "/graphql\n"], $rest, '^/graphql$', RequestTypeResolver::TYPE_WEB];
        yield 'empty pattern disables graphql' => ['/graphql', [], $rest, '', RequestTypeResolver::TYPE_WEB];
        yield 'rest wins over graphql' => ['/graphql', ['is_rest_request' => true], $rest, $graphQl, RequestTypeResolver::TYPE_REST];
    }
}
