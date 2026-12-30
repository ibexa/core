<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence;

use Ibexa\Core\Persistence\Cache\Adapter\RedisTagAwareAdapter;
use Ibexa\Core\Persistence\Cache\Adapter\TransactionalInMemoryCacheAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Redis;
use RedisArray;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\DeflateMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\Cache\Traits\RedisProxy;

/**
 * Requires Redis, enabled the same way as for the other integration tests: CUSTOM_CACHE_POOL=singleredis.
 *
 * @covers \Ibexa\Core\Persistence\Cache\Adapter\RedisTagAwareAdapter
 */
final class RedisTagAwareAdapterTest extends TestCase
{
    private const KEY = 'ibx-c-1-ger-DE';
    private const CONTENT_TAG = 'c-1';
    private const CONTENT_TYPE_TAG = 'cft-44';

    private string $namespace;

    private Redis $redis;

    protected function setUp(): void
    {
        if (getenv('CUSTOM_CACHE_POOL') !== 'singleredis') {
            self::markTestSkipped('Requires Redis, set CUSTOM_CACHE_POOL=singleredis to run');
        }

        $this->namespace = uniqid('test', false);
        $this->redis = $this->connect(new Redis());
    }

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);

        if (!isset($this->redis)) {
            return;
        }

        $this->redis->setOption(Redis::OPT_PREFIX, '');
        $keys = $this->redis->keys("*{$this->namespace}*");
        if (!empty($keys)) {
            $this->redis->del($keys);
        }
    }

    public function testItemCachedByAnotherProcessDuringCommitIsInvalidatedByTag(): void
    {
        $otherProcess = $this->createAdapter($this->redis);
        $this->save($otherProcess, self::KEY, 'version 1');

        $redis = $this->createRedisCallingBackAfterFirstPipeline(function () use ($otherProcess): void {
            $this->save($otherProcess, self::KEY, 'version 2');
        });
        $publisher = new TransactionalInMemoryCacheAdapter($this->createAdapter($redis), []);

        $publisher->beginTransaction();
        // Saving within transaction defers deletion of the item until commit
        $this->save($publisher, self::KEY, 'version 2');
        $publisher->commitTransaction();
        self::assertSame('version 2', $otherProcess->getItem(self::KEY)->get());

        $publisher->invalidateTags([self::CONTENT_TAG]);

        self::assertFalse($otherProcess->getItem(self::KEY)->isHit());
    }

    public function testItemSavedAgainAfterItsTagWasInvalidatedIsInvalidatedByTag(): void
    {
        $adapter = $this->createAdapter($this->redis);
        $otherProcess = $this->createAdapter($this->redis);
        $this->save($adapter, self::KEY, 'version 1');

        $item = $adapter->getItem(self::KEY);
        $otherProcess->invalidateTags([self::CONTENT_TAG]);
        $adapter->save($item->tag([self::CONTENT_TAG, self::CONTENT_TYPE_TAG]));
        self::assertTrue($otherProcess->getItem(self::KEY)->isHit());

        $otherProcess->invalidateTags([self::CONTENT_TAG]);

        self::assertFalse($otherProcess->getItem(self::KEY)->isHit());
    }

    /**
     * @dataProvider provideKeyPrefixes
     */
    public function testDeleteItemRemovesItsTagReferences(string $keyPrefix): void
    {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = $this->createAdapter($this->redis);
        $this->save($adapter, self::KEY, 'version 1');
        $this->save($adapter, 'ibx-c-2-0', 'other content', ['c-2', self::CONTENT_TYPE_TAG]);

        $adapter->deleteItem(self::KEY);

        self::assertSame([], $this->getReferences(self::CONTENT_TAG));
        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences(self::CONTENT_TYPE_TAG));
    }

    /**
     * @dataProvider provideKeyPrefixes
     */
    public function testPruneRemovesOnlyReferencesToMissingItems(string $keyPrefix): void
    {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = $this->createAdapter($this->redis);
        $this->save($adapter, 'ibx-c-2-0', 'other content', ['c-2', self::CONTENT_TYPE_TAG]);
        $this->save($adapter, self::KEY, 'evicted', [self::CONTENT_TAG, self::CONTENT_TYPE_TAG]);
        $this->redis->del("{$this->namespace}:" . self::KEY);
        // More references than checked by a single script call
        $missing = array_map(fn (int $i): string => "{$this->namespace}:missing-$i", range(1, 5000));
        $this->redis->sAdd($this->getTagId(self::CONTENT_TYPE_TAG), ...$missing);

        $otherNamespaceTagId = "other-{$this->namespace}:\0tags\0" . self::CONTENT_TYPE_TAG;
        $this->redis->sAdd($otherNamespaceTagId, 'missing');

        self::assertTrue($adapter->prune());

        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences(self::CONTENT_TYPE_TAG));
        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences('c-2'));
        self::assertSame(0, $this->redis->exists($this->getTagId(self::CONTENT_TAG)));
        self::assertSame(['missing'], $this->redis->sMembers($otherNamespaceTagId));
        self::assertTrue($adapter->getItem('ibx-c-2-0')->isHit());
    }

    /**
     * @dataProvider provideMarshallers
     */
    public function testInvalidateTagsRemovesReferencesFromOtherTagsOfInvalidatedItems(
        string $keyPrefix,
        ?MarshallerInterface $marshaller
    ): void {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = new RedisTagAwareAdapter($this->redis, $this->namespace, 0, $marshaller);
        $this->save($adapter, self::KEY, 'trashed', [self::CONTENT_TAG, 'l-1', self::CONTENT_TYPE_TAG]);
        $this->save($adapter, 'ibx-c-2-0', 'other content', ['c-2', self::CONTENT_TYPE_TAG]);

        self::assertTrue($adapter->invalidateTags([self::CONTENT_TAG]));

        self::assertFalse($adapter->getItem(self::KEY)->isHit());
        self::assertTrue($adapter->getItem('ibx-c-2-0')->isHit());
        self::assertSame([], $this->getReferences(self::CONTENT_TAG));
        self::assertSame([], $this->getReferences('l-1'));
        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences(self::CONTENT_TYPE_TAG));
    }

    public function testInvalidateTagsInvalidatesAllTagsIfReferencesCanNotBeRemoved(): void
    {
        $adapter = $this->createAdapter($this->redis);
        // More tags than invalidated by a single script call
        $tags = array_map(static fn (int $i): string => "c-$i", range(1, 120));
        foreach ($tags as $tag) {
            $this->save($adapter, "ibx-$tag", 'version 1', [$tag, self::CONTENT_TYPE_TAG]);
        }
        $this->breakTag(self::CONTENT_TYPE_TAG);
        // RedisException must not be used for error replies, it does not exist if Predis is used without ext-redis
        $adapter->setLogger($this->createLoggerExpectingWarning(CacheException::class));

        self::assertTrue($adapter->invalidateTags($tags));

        foreach ($tags as $tag) {
            self::assertFalse($adapter->getItem("ibx-$tag")->isHit());
        }
    }

    public function testInvalidateTagsInvalidatesOtherTagsIfOneFails(): void
    {
        $adapter = $this->createAdapter($this->redis);
        $this->save($adapter, self::KEY, 'version 1', [self::CONTENT_TAG]);
        $this->breakTag('broken');
        $adapter->setLogger($this->createLoggerExpectingWarning(CacheException::class));

        self::assertFalse($adapter->invalidateTags(['broken', self::CONTENT_TAG]));

        self::assertFalse($adapter->getItem(self::KEY)->isHit());
    }

    public function testDeleteItemSucceedsIfReferencesCanNotBeRemoved(): void
    {
        $adapter = $this->createAdapter($this->redis);
        $this->save($adapter, self::KEY, 'version 1');
        $this->breakTag(self::CONTENT_TYPE_TAG);
        $adapter->setLogger($this->createLoggerExpectingWarning(CacheException::class));

        self::assertTrue($adapter->deleteItem(self::KEY));

        self::assertFalse($adapter->getItem(self::KEY)->isHit());
    }

    public function testInvalidateTagsDoesNotLoadAllReferencesIntoMemory(): void
    {
        $adapter = $this->createAdapter($this->redis);
        $tags = array_map(static fn (int $i): string => "c-$i", range(1, 50));
        foreach ($tags as $tag) {
            for ($i = 0; $i < 200; ++$i) {
                $itemTags = array_map(static fn (int $j): string => "other-$j-$i", range(1, 14));
                $adapter->saveDeferred($adapter->getItem("ibx-$tag-$i")->set(1)->tag([$tag, ...$itemTags]));
            }
            $adapter->commit();
        }

        $peak = memory_get_peak_usage();
        self::assertTrue($adapter->invalidateTags($tags));

        // 150,000 references
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $peak);
        self::assertSame([], $this->redis->keys("{$this->namespace}:*"));
    }

    /**
     * @dataProvider provideMarshallers
     */
    public function testPruneRemovesReferencesToItemsWhichLostTheTag(
        string $keyPrefix,
        ?MarshallerInterface $marshaller
    ): void {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = new RedisTagAwareAdapter($this->redis, $this->namespace, 0, $marshaller);
        $this->save($adapter, self::KEY, 'version 1', [self::CONTENT_TAG, 'c-1-v-1']);
        // Evicted, and cached again after another version was published
        $this->redis->del("{$this->namespace}:" . self::KEY);
        $this->save($adapter, self::KEY, 'version 10', [self::CONTENT_TAG, 'c-1-v-10']);

        self::assertTrue($adapter->prune());

        self::assertSame([], $this->getReferences('c-1-v-1'));
        self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences('c-1-v-10'));
        self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences(self::CONTENT_TAG));
    }

    public function testPruneKeepsReferencesToItemsWithUnrecognizedTags(): void
    {
        $marshaller = new DeflateMarshaller(new DefaultMarshaller());
        $adapter = new RedisTagAwareAdapter($this->redis, $this->namespace, 0, $marshaller);
        $this->save($adapter, self::KEY, 'compressed');

        self::assertTrue($adapter->prune());

        self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences(self::CONTENT_TAG));
    }

    /**
     * @dataProvider provideKeyPrefixes
     */
    public function testPruneOnShardedSetupRemovesOnlyReferencesToMissingItems(string $keyPrefix): void
    {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $shards = $this->createShardedRedis();
        $shards->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = $this->createAdapter($shards);
        $this->save($adapter, 'ibx-c-2-0', 'other content', ['c-2', self::CONTENT_TYPE_TAG]);
        $this->save($adapter, self::KEY, 'deleted');
        $adapter->deleteItem(self::KEY);
        // More references than checked at once
        $missing = array_map(fn (int $i): string => "{$this->namespace}:missing-$i", range(1, 1500));
        $this->redis->sAdd($this->getTagId(self::CONTENT_TYPE_TAG), ...$missing);

        self::assertTrue($adapter->prune());

        self::assertSame([], $this->getReferences(self::CONTENT_TAG));
        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences('c-2'));
        self::assertSame(["{$this->namespace}:ibx-c-2-0"], $this->getReferences(self::CONTENT_TYPE_TAG));
    }

    public function testPruneOnShardedSetupKeepsReferencesToItemSavedMeanwhile(): void
    {
        $otherProcess = $this->createAdapter($this->redis);
        $this->redis->sAdd($this->getTagId(self::CONTENT_TAG), "{$this->namespace}:" . self::KEY);
        $adapter = $this->createAdapter($this->createShardedRedis(function () use ($otherProcess): void {
            $this->save($otherProcess, self::KEY, 'version 2');
        }));

        self::assertTrue($adapter->prune());

        self::assertTrue($otherProcess->getItem(self::KEY)->isHit());
        self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences(self::CONTENT_TAG));
    }

    public function testPruneOnShardedSetupKeepsReferencesToItemsWhichCanNotBeChecked(): void
    {
        $adapter = $this->createAdapter($this->createShardedRedis());
        $this->save($adapter, self::KEY, 'version 1');
        $this->createAdapter($this->createShardedRedis(null, true))->prune();

        self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences(self::CONTENT_TAG));
    }

    /**
     * @dataProvider provideShardedSetups
     */
    public function testPruneSkipsKeysWhichAreNotTagSets(bool $isSharded): void
    {
        $adapter = $this->createAdapter($isSharded ? $this->createShardedRedis() : $this->redis);
        $this->redis->set($this->getTagId('not-a-set'), 'value');
        $this->redis->sAdd($this->getTagId(self::CONTENT_TAG), "{$this->namespace}:missing");

        self::assertTrue($adapter->prune());

        self::assertSame('value', $this->redis->get($this->getTagId('not-a-set')));
        self::assertSame([], $this->getReferences(self::CONTENT_TAG));
    }

    /**
     * @dataProvider provideKeyPrefixes
     */
    public function testPruneHandlesMoreTagSetsThanFitInOnePipeline(string $keyPrefix): void
    {
        $this->redis->setOption(Redis::OPT_PREFIX, $keyPrefix);
        $adapter = $this->createAdapter($this->redis);
        $tags = array_map(static fn (int $i): string => "l-$i", range(1, 250));
        $this->save($adapter, self::KEY, 'version 1', $tags);
        foreach ($tags as $tag) {
            $this->redis->sAdd($this->getTagId($tag), "{$this->namespace}:missing");
            $this->redis->sAdd($this->getTagId("dead-$tag"), "{$this->namespace}:missing");
        }

        self::assertTrue($adapter->prune());

        foreach ($tags as $tag) {
            self::assertSame(["{$this->namespace}:" . self::KEY], $this->getReferences($tag));
            self::assertSame([], $this->getReferences("dead-$tag"));
        }
    }

    /**
     * @dataProvider provideShardedSetups
     */
    public function testPrunePausesBetweenBatches(bool $isSharded): void
    {
        $adapter = $this->createAdapter($isSharded ? $this->createShardedRedis() : $this->redis);
        $adapter->setPrunePause(10);

        // Takes at least two batches, so there is at least one pause
        self::assertGreaterThanOrEqual(10, $this->getPauseWhenPruningLargeTag($adapter));
    }

    /**
     * @dataProvider provideShardedSetups
     */
    public function testPruneDoesNotPauseIfDisabled(bool $isSharded): void
    {
        $adapter = $this->createAdapter($isSharded ? $this->createShardedRedis() : $this->redis);
        $adapter->setPrunePause(0);

        self::assertSame(0, $this->getPauseWhenPruningLargeTag($adapter));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideShardedSetups(): iterable
    {
        yield 'single node' => [false];
        yield 'sharded setup' => [true];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeyPrefixes(): iterable
    {
        yield 'without key prefix' => [''];
        yield 'with key prefix' => ['prefix:'];
    }

    /**
     * @return iterable<string, array{string, MarshallerInterface|null}>
     */
    public static function provideMarshallers(): iterable
    {
        yield 'default marshaller' => ['', null];
        yield 'default marshaller with key prefix' => ['prefix:', null];
        yield 'PHP serialization' => ['', new DefaultMarshaller(false)];
        if (extension_loaded('igbinary')) {
            yield 'igbinary serialization' => ['', new DefaultMarshaller(true)];
        }
    }

    /**
     * @return int milliseconds, without actually waiting for them
     */
    private function getPauseWhenPruningLargeTag(RedisTagAwareAdapter $adapter): int
    {
        $missing = array_map(fn (int $i): string => "{$this->namespace}:missing-$i", range(1, 5000));
        $this->redis->sAdd($this->getTagId(self::CONTENT_TYPE_TAG), ...$missing);

        ClockMock::register(RedisTagAwareAdapter::class);
        ClockMock::withClockMock(true);
        $start = ClockMock::microtime(true);

        self::assertTrue($adapter->prune());
        self::assertSame([], $this->getReferences(self::CONTENT_TYPE_TAG));

        return (int)round((ClockMock::microtime(true) - $start) * 1000);
    }

    /**
     * @param Redis|RedisArray|RedisProxy $redis
     */
    private function createAdapter($redis): RedisTagAwareAdapter
    {
        return new RedisTagAwareAdapter($redis, $this->namespace);
    }

    /**
     * Makes Redis reply with an error to all commands for the references of this tag.
     */
    private function breakTag(string $tag): void
    {
        $this->redis->set($this->getTagId($tag), 'not a set');
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    private function createLoggerExpectingWarning(string $exceptionClass): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::atLeastOnce())
            ->method('warning')
            ->with(
                self::anything(),
                self::callback(static fn (array $context): bool => $context['exception'] instanceof $exceptionClass)
            );

        return $logger;
    }

    /**
     * @param string[] $tags
     */
    private function save(
        TagAwareAdapterInterface $adapter,
        string $key,
        string $value,
        array $tags = [self::CONTENT_TAG, self::CONTENT_TYPE_TAG]
    ): void {
        // Item is requested as missing on purpose, as it is by a process which did not find it in cache
        $item = (new RedisTagAwareAdapter($this->redis, "missing-{$this->namespace}"))->getItem($key);
        $adapter->save($item->set($value)->tag($tags));
    }

    /**
     * Deleting items takes two steps: a pipeline deleting items, and removal of tag references. This allows to act between.
     */
    private function createRedisCallingBackAfterFirstPipeline(\Closure $callback): RedisProxy
    {
        $initializer = static fn (): bool => true;

        return new class($this->connect(new Redis()), $initializer, $callback) extends RedisProxy {
            private ?\Closure $callback;

            public function __construct(
                Redis $redis,
                \Closure $initializer,
                \Closure $callback
            ) {
                parent::__construct($redis, $initializer);

                $this->callback = $callback;
            }

            /**
             * @param mixed[] $args
             *
             * @return mixed
             */
            public function __call(
                string $method,
                array $args
            ) {
                $result = parent::__call($method, $args);
                if ($method === 'exec' && $this->callback !== null) {
                    $callback = $this->callback;
                    $this->callback = null;
                    $callback();
                }

                return $result;
            }
        };
    }

    /**
     * A single shard, which is still handled as a sharded setup.
     *
     * @param \Closure|null $callback called before references are removed, after checking which items exist
     * @param bool $isExistsFailing whether Redis replies to EXISTS with an error
     */
    private function createShardedRedis(
        ?\Closure $callback = null,
        bool $isExistsFailing = false
    ): RedisArray {
        $hosts = [sprintf('%s:%d', $this->getHost(), $this->getPort())];
        $shard = $this->connect($this->createShard($callback, $isExistsFailing));

        return new class($hosts, $shard) extends RedisArray {
            private Redis $shard;

            /**
             * @param string[] $hosts
             */
            public function __construct(
                array $hosts,
                Redis $shard
            ) {
                parent::__construct($hosts);

                $this->shard = $shard;
            }

            /**
             * @param string $host
             */
            public function _instance($host): Redis
            {
                $prefix = $this->getOption(Redis::OPT_PREFIX);
                $this->shard->setOption(Redis::OPT_PREFIX, (string)(is_array($prefix) ? reset($prefix) : $prefix));

                return $this->shard;
            }
        };
    }

    /**
     * Overridden methods are only called within a pipeline, so they return the client.
     */
    private function createShard(
        ?\Closure $callback,
        bool $isExistsFailing
    ): Redis {
        return new class($callback, $isExistsFailing) extends Redis {
            private ?\Closure $callback;

            private bool $isExistsFailing;

            public function __construct(
                ?\Closure $callback,
                bool $isExistsFailing
            ) {
                parent::__construct();

                $this->callback = $callback;
                $this->isExistsFailing = $isExistsFailing;
            }

            /**
             * @param mixed $key
             * @param mixed ...$otherKeys
             */
            public function exists(
                $key,
                ...$otherKeys
            ): Redis {
                // Redis replies with an error if there is no key
                return $this->isExistsFailing
                    ? $this->rawCommand('EXISTS')
                    : parent::exists($key, ...$otherKeys);
            }

            /**
             * @param string $key
             * @param mixed $value
             * @param mixed ...$otherValues
             */
            public function sRem(
                $key,
                $value,
                ...$otherValues
            ): Redis {
                if ($this->callback !== null) {
                    $callback = $this->callback;
                    $this->callback = null;
                    $callback();
                }

                return parent::sRem($key, $value, ...$otherValues);
            }
        };
    }

    private function connect(Redis $redis): Redis
    {
        $redis->connect($this->getHost(), $this->getPort(), 2.5);

        return $redis;
    }

    private function getHost(): string
    {
        return getenv('CACHE_HOST') ?: '127.0.0.1';
    }

    private function getPort(): int
    {
        return (int)(getenv('CACHE_PORT') ?: 6379);
    }

    private function getTagId(string $tag): string
    {
        return "{$this->namespace}:\0tags\0{$tag}";
    }

    /**
     * @return string[]
     */
    private function getReferences(string $tag): array
    {
        return $this->redis->sMembers($this->getTagId($tag));
    }
}
