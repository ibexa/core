<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Response;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twig\Environment;

/**
 * @internal
 */
final class WebResponseRenderer implements ResponseRendererInterface
{
    public const FALLBACK_HTML = <<<'HTML'
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="utf-8">
            <meta name="robots" content="noindex">
            <title>Maintenance</title>
        </head>
        <body>
            <h1>We will be back soon</h1>
            <p>The site is undergoing maintenance. Please try again later.</p>
        </body>
        </html>
        HTML;

    private Environment $twig;

    private LoggerInterface $logger;

    public function __construct(
        Environment $twig,
        LoggerInterface $logger
    ) {
        $this->twig = $twig;
        $this->logger = $logger;
    }

    public function render(
        Request $request,
        ResponseParameters $parameters
    ): Response {
        try {
            $content = $this->twig->render($parameters->getTemplate(), [
                'siteaccess' => $parameters->getSiteAccessName(),
                'retry_after' => $parameters->getRetryAfter(),
                'until' => $parameters->getUntil(),
            ]);
        } catch (Throwable $e) {
            $this->logger->error(
                sprintf(
                    'Unable to render maintenance template "%s", using the built-in page: %s',
                    $parameters->getTemplate(),
                    $e->getMessage()
                ),
                ['exception' => $e]
            );

            $content = self::FALLBACK_HTML;
        }

        return new Response(
            $content,
            $parameters->getStatusCode(),
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }
}
