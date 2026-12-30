<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Response;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders an ibexa/rest ErrorMessage shaped body, as JSON (default) or XML depending on the Accept header.
 *
 * @internal
 */
final class RestResponseRenderer implements ResponseRendererInterface
{
    public const MESSAGE = 'Service Unavailable';
    public const DESCRIPTION = 'The service is under maintenance. Please try again later.';

    public function render(
        Request $request,
        ResponseParameters $parameters
    ): Response {
        $statusCode = Response::HTTP_SERVICE_UNAVAILABLE;

        if ($this->prefersXml($request)) {
            $body = sprintf(
                '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<ErrorMessage><errorCode>%d</errorCode><errorMessage>%s</errorMessage><errorDescription>%s</errorDescription></ErrorMessage>',
                $statusCode,
                self::MESSAGE,
                self::DESCRIPTION
            );

            return new Response($body, $statusCode, ['Content-Type' => 'application/vnd.ibexa.api.ErrorMessage+xml']);
        }

        return new JsonResponse(
            [
                'ErrorMessage' => [
                    'errorCode' => $statusCode,
                    'errorMessage' => self::MESSAGE,
                    'errorDescription' => self::DESCRIPTION,
                ],
            ],
            $statusCode,
            ['Content-Type' => 'application/vnd.ibexa.api.ErrorMessage+json']
        );
    }

    private function prefersXml(Request $request): bool
    {
        foreach ($request->getAcceptableContentTypes() as $contentType) {
            if (strpos($contentType, 'html') !== false) {
                // e.g. application/xhtml+xml sent by browsers must not be taken for XML.
                continue;
            }

            if (strpos($contentType, 'json') !== false) {
                return false;
            }

            if (strpos($contentType, 'xml') !== false) {
                return true;
            }
        }

        return false;
    }
}
