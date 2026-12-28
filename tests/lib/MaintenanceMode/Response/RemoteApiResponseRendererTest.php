<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Response;

use Ibexa\Core\MaintenanceMode\Response\GraphQlResponseRenderer;
use Ibexa\Core\MaintenanceMode\Response\ResponseParameters;
use Ibexa\Core\MaintenanceMode\Response\RestResponseRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Response\RestResponseRenderer
 * @covers \Ibexa\Core\MaintenanceMode\Response\GraphQlResponseRenderer
 */
/**
 * Response renderers of the remote APIs: REST and GraphQL.
 */
final class RemoteApiResponseRendererTest extends TestCase
{
    /**
     * @dataProvider provideRestAcceptHeaders
     */
    public function testRestResponseFormatFollowsTheAcceptHeader(
        ?string $accept,
        string $expectedContentType
    ): void {
        $request = new Request();
        if ($accept !== null) {
            $request->headers->set('Accept', $accept);
        }

        $response = (new RestResponseRenderer())->render($request, $this->createParameters());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame($expectedContentType, $response->headers->get('Content-Type'));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public function provideRestAcceptHeaders(): iterable
    {
        $json = 'application/vnd.ibexa.api.ErrorMessage+json';
        $xml = 'application/vnd.ibexa.api.ErrorMessage+xml';

        yield 'no accept header' => [null, $json];
        yield 'wildcard' => ['*/*', $json];
        yield 'browser default' => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', $xml];
        yield 'xhtml only' => ['application/xhtml+xml', $json];
        yield 'json' => ['application/json', $json];
        yield 'ibexa json' => ['application/vnd.ibexa.api.Content+json', $json];
        yield 'xml' => ['application/xml', $xml];
        yield 'ibexa xml' => ['application/vnd.ibexa.api.ContentInfo+xml', $xml];
        yield 'xml preferred before json' => ['application/xml, application/json;q=0.5', $xml];
        yield 'json preferred before xml' => ['application/json, application/xml', $json];
    }

    public function testRestJsonBodyIsErrorMessageShaped(): void
    {
        $response = (new RestResponseRenderer())->render(new Request(), $this->createParameters());

        self::assertSame(
            [
                'ErrorMessage' => [
                    'errorCode' => 503,
                    'errorMessage' => 'Service Unavailable',
                    'errorDescription' => RestResponseRenderer::DESCRIPTION,
                ],
            ],
            json_decode((string)$response->getContent(), true)
        );
    }

    public function testRestXmlBodyIsErrorMessageShaped(): void
    {
        $request = new Request();
        $request->headers->set('Accept', 'application/xml');

        $response = (new RestResponseRenderer())->render($request, $this->createParameters());

        $xml = simplexml_load_string((string)$response->getContent());
        self::assertNotFalse($xml);
        self::assertSame('ErrorMessage', $xml->getName());
        self::assertSame('503', (string)$xml->errorCode);
        self::assertSame('Service Unavailable', (string)$xml->errorMessage);
        self::assertSame(RestResponseRenderer::DESCRIPTION, (string)$xml->errorDescription);
    }

    public function testGraphQlResponseContainsAnErrorsList(): void
    {
        $response = (new GraphQlResponseRenderer())->render(new Request(), $this->createParameters());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            ['errors' => [['message' => GraphQlResponseRenderer::MESSAGE]]],
            json_decode((string)$response->getContent(), true)
        );
    }

    private function createParameters(): ResponseParameters
    {
        return new ResponseParameters(503, 60, null, 'site', 'template.twig');
    }
}
