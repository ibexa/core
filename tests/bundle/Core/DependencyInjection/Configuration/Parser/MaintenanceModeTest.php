<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Configuration\Parser;

use Ibexa\Bundle\Core\DependencyInjection\Configuration\Parser\MaintenanceMode as MaintenanceModeConfigParser;
use Ibexa\Bundle\Core\DependencyInjection\IbexaCoreExtension;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Yaml\Yaml;

/**
 * @covers \Ibexa\Bundle\Core\DependencyInjection\Configuration\Parser\MaintenanceMode
 */
final class MaintenanceModeTest extends AbstractParserTestCase
{
    protected function getContainerExtensions(): array
    {
        return [
            new IbexaCoreExtension([new MaintenanceModeConfigParser()]),
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function getMinimalConfiguration(): array
    {
        $input = file_get_contents(__DIR__ . '/../../Fixtures/ezpublish_minimal.yml');

        if ($input === false) {
            self::fail('Failed to load ezpublish_minimal.yml');
        }

        return Yaml::parse($input);
    }

    public function testDefaultSettings(): void
    {
        $this->load();

        $this->assertConfigResolverParameterValue('maintenance_mode.allowed_ips', [], 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.retry_after', 3600, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.show_end_date', false, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue(
            'maintenance_mode.template',
            '@IbexaCore/maintenance/maintenance.html.twig',
            'ibexa_demo_site'
        );
        $this->assertConfigResolverParameterValue('maintenance_mode.block_rest', true, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.block_graphql', true, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.excluded_paths', [], 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.rest_path_pattern', '^/api/ibexa/', 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.graphql_path_pattern', '^/graphql(/|$)', 'ibexa_demo_site');
    }

    public function testSettingsAreMappedPerSiteAccess(): void
    {
        $this->load([
            'system' => [
                'ibexa_demo_site' => [
                    'maintenance_mode' => [
                        'allowed_ips' => ['203.0.113.0/24', '198.51.100.7'],
                        'retry_after' => 120,
                        'show_end_date' => true,
                        'template' => 'maintenance/custom.html.twig',
                        'block_rest' => false,
                        'block_graphql' => false,
                        'excluded_paths' => ['^/health'],
                        'rest_path_pattern' => '^/rest/',
                        'graphql_path_pattern' => '^/gql',
                    ],
                ],
            ],
        ]);

        $this->assertConfigResolverParameterValue('maintenance_mode.allowed_ips', ['203.0.113.0/24', '198.51.100.7'], 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.retry_after', 120, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.show_end_date', true, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.template', 'maintenance/custom.html.twig', 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.block_rest', false, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.block_graphql', false, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.excluded_paths', ['^/health'], 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.rest_path_pattern', '^/rest/', 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.graphql_path_pattern', '^/gql', 'ibexa_demo_site');
    }

    /**
     * @dataProvider provideInvalidPatterns
     *
     * @param array<string, mixed> $settings
     */
    public function testInvalidPatternIsRejected(
        array $settings,
        string $pattern
    ): void {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($pattern);

        $this->load(['system' => ['ibexa_demo_site' => ['maintenance_mode' => $settings]]]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public function provideInvalidPatterns(): iterable
    {
        yield 'excluded path' => [['excluded_paths' => ['^/health', '(unclosed']], '(unclosed'];
        yield 'excluded paths not a list' => [['excluded_paths' => '^/health'], 'must be a list'];
        yield 'allowed IPs not a list' => [['allowed_ips' => '203.0.113.7'], 'must be a list'];
        yield 'allowed IPs with an empty entry' => [['allowed_ips' => ['203.0.113.7', '']], 'must be a list'];
        yield 'rest path pattern' => [['rest_path_pattern' => '(rest'], '(rest'];
        yield 'graphql path pattern' => [['graphql_path_pattern' => '[a-'], '[a-'];
    }

    public function testUnsetKeysKeepTheirDefaults(): void
    {
        $this->load([
            'system' => [
                'ibexa_demo_site' => [
                    'maintenance_mode' => ['retry_after' => 30],
                ],
            ],
        ]);

        $this->assertConfigResolverParameterValue('maintenance_mode.retry_after', 30, 'ibexa_demo_site');
        $this->assertConfigResolverParameterValue('maintenance_mode.block_rest', true, 'ibexa_demo_site');
    }

    /**
     * Setting another key for a SiteAccess must not drop a list inherited from the default scope.
     *
     * @dataProvider provideInheritedLists
     *
     * @param string[] $inherited
     * @param array<string, mixed> $siteAccessSettings
     * @param string[] $expected
     */
    public function testInheritedListIsKeptUnlessOverridden(
        string $key,
        array $inherited,
        array $siteAccessSettings,
        array $expected
    ): void {
        $this->load([
            'system' => [
                'default' => ['maintenance_mode' => [$key => $inherited]],
                'ibexa_demo_site' => ['maintenance_mode' => $siteAccessSettings],
            ],
        ]);

        $this->assertConfigResolverParameterValue('maintenance_mode.' . $key, $expected, 'ibexa_demo_site');
    }

    /**
     * @return iterable<string, array{string, string[], array<string, mixed>, string[]}>
     */
    public function provideInheritedLists(): iterable
    {
        foreach (['excluded_paths' => ['^/health', '^/status'], 'allowed_ips' => ['203.0.113.0/24', '198.51.100.7']] as $key => [$inherited, $override]) {
            yield $key . ', other key set' => [$key, [$inherited], ['retry_after' => 30], [$inherited]];
            yield $key . ', overridden' => [$key, [$inherited], [$key => [$override]], [$override]];
            yield $key . ', cleared with an empty list' => [$key, [$inherited], [$key => []], []];
        }
    }
}
