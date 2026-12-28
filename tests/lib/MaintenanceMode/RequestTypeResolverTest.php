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
    private const DEFAULT_GRAPHQL_PATTERN = '^/graphql(/|$)';

    /**
     * @dataProvider provideRequests
     *
     * @param array<string, mixed> $attributes
     */
    public function testResolve(
        string $uri,
        array $attributes,
        string $pattern,
        string $expected
    ): void {
        $request = Request::create($uri);
        $request->attributes->add($attributes);

        self::assertSame($expected, (new RequestTypeResolver())->resolve($request, $pattern));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public function provideRequests(): iterable
    {
        yield 'web page' => ['/products', [], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_WEB];
        yield 'rest by attribute' => ['/api/ibexa/v2/content', ['is_rest_request' => true], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_REST];
        yield 'rest attribute must be strictly true' => ['/api', ['is_rest_request' => 'yes'], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_WEB];
        yield 'graphql by path' => ['/graphql', [], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'graphql sub path' => ['/graphql/batch', [], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'page whose path only starts with graphql' => ['/graphql-guide', [], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_WEB];
        yield 'graphql by path without siteaccess prefix' => ['/site/graphql', ['semanticPathinfo' => '/graphql'], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_GRAPHQL];
        yield 'custom graphql pattern' => ['/gql/v1', [], '^/gql', RequestTypeResolver::TYPE_GRAPHQL];
        yield 'empty pattern disables graphql' => ['/graphql', [], '', RequestTypeResolver::TYPE_WEB];
        yield 'rest wins over graphql' => ['/graphql', ['is_rest_request' => true], self::DEFAULT_GRAPHQL_PATTERN, RequestTypeResolver::TYPE_REST];
    }
}
