<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\Persistence\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter as SymfonyRedisTagAwareAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Makes cache pools configured with Symfony's RedisTagAwareAdapter use the Ibexa one, without changes in project config.
 *
 * @internal
 */
final class RedisTagAwareCachePoolPass implements CompilerPassInterface
{
    private const PRUNE_PAUSE_PARAMETER = 'ibexa.spi.persistence.cache.redis.prune_pause';

    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('cache.pool')) as $id) {
            $definition = $container->getDefinition($id);
            if ($this->hasFactory($container, $definition)) {
                // Returns an instance of the Symfony adapter, regardless of the configured class
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($definition->getClass());
            if (is_string($class) && ltrim($class, '\\') === SymfonyRedisTagAwareAdapter::class) {
                $definition->setClass(RedisTagAwareAdapter::class);
                $definition->addMethodCall('setPrunePause', ['%' . self::PRUNE_PAUSE_PARAMETER . '%']);
            }
        }
    }

    private function hasFactory(
        ContainerBuilder $container,
        Definition $definition
    ): bool {
        while ($definition->getFactory() === null && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
        }

        return $definition->getFactory() !== null;
    }
}
