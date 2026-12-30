<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\RedisTagAwareCachePoolPass;
use Ibexa\Core\Persistence\Cache\Adapter\RedisTagAwareAdapter;
use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractCompilerPassTestCase;
use Symfony\Bridge\ProxyManager\LazyProxy\PhpDumper\ProxyDumper;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter as SymfonyRedisTagAwareAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class RedisTagAwareCachePoolPassTest extends AbstractCompilerPassTestCase
{
    protected function registerCompilerPass(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new RedisTagAwareCachePoolPass());
    }

    /**
     * @dataProvider provideCachePoolClasses
     */
    public function testProcess(
        string $configuredClass,
        string $expectedClass
    ): void {
        $this->setParameter('adapter_class', SymfonyRedisTagAwareAdapter::class);
        $this->setDefinition('cache.redis', (new Definition($configuredClass))->setPublic(true)->addTag('cache.pool'));

        $this->compile();

        $this->assertContainerBuilderHasService('cache.redis', $expectedClass);
    }

    public function testProcessSetsPrunePause(): void
    {
        $this->setDefinition(
            'cache.redis',
            (new Definition(SymfonyRedisTagAwareAdapter::class))->setPublic(true)->addTag('cache.pool')
        );

        $this->compile();

        $this->assertContainerBuilderHasServiceDefinitionWithMethodCall(
            'cache.redis',
            'setPrunePause',
            ['%ibexa.spi.persistence.cache.redis.prune_pause%']
        );
    }

    /**
     * The factory still returns the Symfony adapter, whatever class is configured.
     *
     * @dataProvider provideDefinitionsWithFactory
     */
    public function testProcessSkipsPoolsCreatedByFactory(Definition $definition): void
    {
        $this->setDefinition(
            'app.parent_pool',
            (new Definition(SymfonyRedisTagAwareAdapter::class))->setAbstract(true)->setFactory(['Factory', 'create'])
        );
        $this->setDefinition('cache.redis', $definition->setPublic(true)->addTag('cache.pool'));

        $this->compile();

        $this->assertContainerBuilderHasService('cache.redis', SymfonyRedisTagAwareAdapter::class);
        self::assertSame([], $this->container->getDefinition('cache.redis')->getMethodCalls());
    }

    public function testLazyPoolCanBeProxied(): void
    {
        $this->setDefinition(
            'cache.redis',
            (new Definition(SymfonyRedisTagAwareAdapter::class))->setPublic(true)->setLazy(true)->addTag('cache.pool')
        );

        $this->compile();

        self::assertStringContainsString(
            '\\' . RedisTagAwareAdapter::class,
            (new ProxyDumper())->getProxyCode($this->container->getDefinition('cache.redis'))
        );
    }

    /**
     * @return iterable<string, array{Definition}>
     */
    public static function provideDefinitionsWithFactory(): iterable
    {
        yield 'own factory' => [
            (new Definition(SymfonyRedisTagAwareAdapter::class))->setFactory(['Factory', 'create']),
        ];
        yield 'inherited factory' => [
            (new ChildDefinition('app.parent_pool'))->setClass(SymfonyRedisTagAwareAdapter::class),
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCachePoolClasses(): iterable
    {
        yield 'Symfony tag aware Redis adapter' => [SymfonyRedisTagAwareAdapter::class, RedisTagAwareAdapter::class];
        yield 'class set by parameter' => ['%adapter_class%', RedisTagAwareAdapter::class];
        yield 'other adapter' => [RedisAdapter::class, RedisAdapter::class];
    }
}
