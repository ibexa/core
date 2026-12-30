<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Configuration\Parser;

use Ibexa\Bundle\Core\DependencyInjection\Configuration\AbstractParser;
use Ibexa\Bundle\Core\DependencyInjection\Configuration\SiteAccessAware\ContextualizerInterface;
use Ibexa\Core\MaintenanceMode\PathHelper;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * Configuration parser for maintenance mode. Whether maintenance mode is on is never configured here,
 * it is switched at runtime with the `ibexa:maintenance-mode` command.
 *
 * Example configuration:
 * ```yaml
 * ibexa:
 *   system:
 *      default: # configuration per siteaccess or siteaccess group
 *          maintenance_mode:
 *              allowed_ips: ['203.0.113.0/24']
 *              retry_after: 3600
 *              show_end_date: false
 *              template: '@IbexaCore/maintenance/maintenance.html.twig'
 *              block_rest: true
 *              block_graphql: true
 *              excluded_paths: ['^/health']
 *              rest_path_pattern: '^/api/ibexa/'
 *              graphql_path_pattern: '^/graphql(/|$)'
 * ```
 *
 * Defaults are defined in default_settings.yml.
 */
final class MaintenanceMode extends AbstractParser
{
    private const KEYS = [
        'allowed_ips',
        'retry_after',
        'show_end_date',
        'template',
        'block_rest',
        'block_graphql',
        'excluded_paths',
        'rest_path_pattern',
        'graphql_path_pattern',
    ];

    public function addSemanticConfig(NodeBuilder $nodeBuilder): void
    {
        $nodeBuilder
            ->arrayNode('maintenance_mode')
                ->info('Maintenance mode settings. Switch it on and off with the ibexa:maintenance-mode command.')
                ->children()
                    // A variable node for the same reason as excluded_paths: an inherited list must survive setting
                    // another key.
                    ->variableNode('allowed_ips')
                        ->info('IP addresses or CIDR ranges that are never shown the maintenance response.')
                        ->example(['203.0.113.10', '198.51.100.0/24'])
                        ->validate()
                            ->ifTrue(static fn ($ips): bool => !self::isListOfNonEmptyStrings($ips))
                            ->thenInvalid('maintenance_mode.allowed_ips must be a list of IP addresses or CIDR ranges: %s.')
                        ->end()
                    ->end()
                    ->integerNode('retry_after')
                        ->info('Retry-After value in seconds, used when there is no end date or it is not shown.')
                        ->min(0)
                    ->end()
                    ->booleanNode('show_end_date')
                        ->info('Whether visitors are told the end date of the maintenance, on the page and as the Retry-After header. Maintenance ends at that date either way.')
                    ->end()
                    ->scalarNode('template')
                        ->info('Twig template of the web maintenance page.')
                    ->end()
                    ->booleanNode('block_rest')
                        ->info('Whether REST requests get the maintenance response. Set to false to keep REST available during maintenance.')
                    ->end()
                    ->booleanNode('block_graphql')
                        ->info('Whether GraphQL requests get the maintenance response. Set to false to keep GraphQL available during maintenance.')
                    ->end()
                    // A variable node, not an array node: an array node would get an empty list when the key is
                    // not set, which would replace the list inherited from another scope. An empty list set
                    // explicitly still clears it.
                    ->variableNode('excluded_paths')
                        ->info('Regular expressions (without delimiters) of paths that are never in maintenance.')
                        ->example(['^/health', '^/api/ibexa/[^/]+/user/sessions'])
                        ->validate()
                            ->ifTrue(static fn ($patterns): bool => !self::isListOfValidPatterns($patterns))
                            ->thenInvalid('maintenance_mode.excluded_paths must be a list of valid regular expressions: %s.')
                        ->end()
                    ->end()
                    ->scalarNode('rest_path_pattern')
                        ->info('Regular expression (without delimiters) of the paths handled as REST requests, in addition to requests ibexa/rest marks as REST. Covers every REST version.')
                        ->validate()
                            ->ifTrue(static fn ($pattern): bool => !self::isValidPattern((string)$pattern))
                            ->thenInvalid('Invalid regular expression in maintenance_mode.rest_path_pattern: %s.')
                        ->end()
                    ->end()
                    ->scalarNode('graphql_path_pattern')
                        ->info('Regular expression (without delimiters) of the paths handled as GraphQL requests.')
                        ->validate()
                            ->ifTrue(static fn ($pattern): bool => !self::isValidPattern((string)$pattern))
                            ->thenInvalid('Invalid regular expression in maintenance_mode.graphql_path_pattern: %s.')
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param mixed $values
     */
    private static function isListOfNonEmptyStrings($values): bool
    {
        if (!is_array($values)) {
            return false;
        }

        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param mixed $patterns
     */
    private static function isListOfValidPatterns($patterns): bool
    {
        if (!is_array($patterns)) {
            return false;
        }

        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || !self::isValidPattern($pattern)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates the pattern exactly as {@see PathHelper::matches()} will use it.
     */
    private static function isValidPattern(string $pattern): bool
    {
        // The warning of an invalid pattern is expected here, the result is reported as a configuration error.
        return @preg_match(PathHelper::toRegex($pattern), '') !== false;
    }

    /**
     * @param array<string, mixed> $scopeSettings
     */
    public function mapConfig(
        array &$scopeSettings,
        $currentScope,
        ContextualizerInterface $contextualizer
    ): void {
        if (empty($scopeSettings['maintenance_mode'])) {
            return;
        }

        foreach (self::KEYS as $key) {
            if (isset($scopeSettings['maintenance_mode'][$key])) {
                $contextualizer->setContextualParameter(
                    'maintenance_mode.' . $key,
                    $currentScope,
                    $scopeSettings['maintenance_mode'][$key]
                );
            }
        }
    }
}
