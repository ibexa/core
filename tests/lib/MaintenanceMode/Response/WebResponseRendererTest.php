<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode\Response;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\Response\ResponseParameters;
use Ibexa\Core\MaintenanceMode\Response\WebResponseRenderer;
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
            'maintenance.twig' => '{{ siteaccess }}|{{ retry_after }}|{{ until|date("Y-m-d") }}',
        ]));

        $response = (new WebResponseRenderer($twig, $this->createStub(LoggerInterface::class)))->render(
            new Request(),
            new ResponseParameters(503, 120, $until, 'site', 'maintenance.twig')
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('site|120|2026-12-20', $response->getContent());
        self::assertStringContainsString('text/html', (string)$response->headers->get('Content-Type'));
    }

    public function testFallsBackToStaticHtmlAndLogsWhenTheTemplateFails(): void
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willThrowException(new RuntimeException('Unable to find template'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('missing.twig'));

        $response = (new WebResponseRenderer($twig, $logger))->render(
            new Request(),
            new ResponseParameters(503, 120, null, 'site', 'missing.twig')
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(WebResponseRenderer::FALLBACK_HTML, $response->getContent());
    }
}
