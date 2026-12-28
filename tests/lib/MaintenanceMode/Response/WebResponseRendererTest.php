<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Response;

use DateTimeImmutable;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MaintenanceMode\Response\ResponseParameters;
use Ibexa\Core\MaintenanceMode\Response\WebResponseRenderer;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @covers \Ibexa\Core\MaintenanceMode\Response\WebResponseRenderer
 */
final class WebResponseRendererTest extends TestCase
{
    public function testRendersTheTemplateWithItsVariables(): void
    {
        $until = new DateTimeImmutable('2026-12-20 14:00:00');
        $twig = new Environment(new ArrayLoader([
            'maintenance.twig' => '{{ siteaccess }}|{{ retry_after }}|{{ until|date("Y-m-d") }}|{{ locale }}',
        ]));

        $response = $this->createRenderer($twig)->render(
            new Request(),
            new ResponseParameters(503, 120, $until, 'site_fr', 'maintenance.twig')
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('site_fr|120|2026-12-20|fr_FR', $response->getContent());
        self::assertStringContainsString('text/html', (string)$response->headers->get('Content-Type'));
    }

    public function testLocaleIsNullWhenNoLanguageConverts(): void
    {
        $twig = new Environment(new ArrayLoader([
            'maintenance.twig' => '{{ locale is null ? "none" : locale }}',
        ]));

        $response = $this->createRenderer($twig)->render(
            new Request(),
            new ResponseParameters(503, 120, null, 'site_unknown', 'maintenance.twig')
        );

        self::assertSame('none', $response->getContent());
    }

    public function testFallsBackToStaticHtmlAndLogsWhenTheTemplateFails(): void
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willThrowException(new RuntimeException('Unable to find template'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('missing.twig'));

        $response = $this->createRenderer($twig, $logger)->render(
            new Request(),
            new ResponseParameters(503, 120, null, 'site_fr', 'missing.twig')
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(WebResponseRenderer::FALLBACK_HTML, $response->getContent());
    }

    /**
     * Languages are read for the SiteAccess of the response, not the current scope.
     */
    private function createRenderer(
        Environment $twig,
        ?LoggerInterface $logger = null
    ): WebResponseRenderer {
        $languagesBySiteAccess = [
            'site_fr' => ['fre-FR', 'eng-GB'],
            'site_unknown' => ['xxx-XX'],
        ];

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static fn (string $name, ?string $namespace, ?string $scope): array => $languagesBySiteAccess[$scope] ?? []
        );

        $localeConverter = $this->createStub(LocaleConverterInterface::class);
        $localeConverter->method('convertToPOSIX')->willReturnMap([
            ['fre-FR', 'fr_FR'],
            ['eng-GB', 'en_GB'],
            ['xxx-XX', null],
        ]);

        return new WebResponseRenderer(
            $twig,
            $logger ?? $this->createStub(LoggerInterface::class),
            $configResolver,
            $localeConverter
        );
    }
}
