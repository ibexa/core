<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Response;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders the body of the maintenance response. Common headers are added by the caller.
 *
 * @internal
 */
interface ResponseRendererInterface
{
    public function render(
        Request $request,
        ResponseParameters $parameters
    ): Response;
}
