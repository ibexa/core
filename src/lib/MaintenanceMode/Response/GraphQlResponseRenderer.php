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
 * @internal
 */
final class GraphQlResponseRenderer implements ResponseRendererInterface
{
    public const MESSAGE = 'The service is under maintenance. Please try again later.';

    public function render(
        Request $request,
        ResponseParameters $parameters
    ): Response {
        return new JsonResponse(
            ['errors' => [['message' => self::MESSAGE]]],
            Response::HTTP_SERVICE_UNAVAILABLE
        );
    }
}
