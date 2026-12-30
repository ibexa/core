<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Response;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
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

    private ConfigResolverInterface $configResolver;

    private LocaleConverterInterface $localeConverter;

    public function __construct(
        Environment $twig,
        LoggerInterface $logger,
        ConfigResolverInterface $configResolver,
        LocaleConverterInterface $localeConverter
    ) {
        $this->twig = $twig;
        $this->logger = $logger;
        $this->configResolver = $configResolver;
        $this->localeConverter = $localeConverter;
    }

    public function render(
        Request $request,
        ResponseParameters $parameters
    ): Response {
        $locale = $this->getLocale($parameters->getSiteAccessName());

        try {
            $content = $this->twig->render($parameters->getTemplate(), [
                'siteaccess' => $parameters->getSiteAccessName(),
                'retry_after' => $parameters->getRetryAfter(),
                'until' => $parameters->getUntil(),
                'locale' => $locale,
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
            Response::HTTP_SERVICE_UNAVAILABLE,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    /**
     * The locale of the SiteAccess' first language, as the locale listener would set it. The page is rendered before
     * that listener runs, so the translator still holds another locale: the default one, or in a persistent worker the
     * one of the previous request.
     */
    private function getLocale(string $siteAccessName): ?string
    {
        foreach ($this->configResolver->getParameter('languages', null, $siteAccessName) as $language) {
            $locale = $this->localeConverter->convertToPOSIX($language);
            if ($locale !== null) {
                return $locale;
            }
        }

        return null;
    }
}
