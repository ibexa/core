<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Cache\Adapter;

use Predis\Client as PredisClient;
use Predis\ClientInterface as PredisClientInterface;
use Predis\Connection\Aggregate\ClusterInterface as Predis1ClusterInterface;
use Predis\Connection\Aggregate\ReplicationInterface as Predis1ReplicationInterface;
use Predis\Connection\Cluster\ClusterInterface as Predis2ClusterInterface;
use Predis\Connection\Replication\ReplicationInterface as Predis2ReplicationInterface;
use Predis\Response\ErrorInterface as PredisErrorInterface;
use RedisException;
use Symfony\Component\Cache\Adapter\AbstractTagAwareAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter as SymfonyRedisTagAwareAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\Cache\Marshaller\TagAwareMarshaller;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\Traits\RedisClusterProxy;
use Symfony\Component\Cache\Traits\RedisProxy;
use Symfony\Component\Cache\Traits\RedisTrait;

/**
 * Keeps tag sets consistent with the cache items they reference.
 *
 * Compared to the Symfony adapter:
 *  - saving an item always (re-)adds it to all of its tags, also if another process invalidated them since it was read,
 *  - deleting an item does not remove tag references of an item saved by another process in the meantime,
 *  - invalidating a tag also removes references to the invalidated items from their other tags,
 *  - {@see prune()} removes the remaining references: to items which expired, were evicted, or lost the tag since.
 *
 * Deleting and invalidating rely on Lua scripts accessing items and tags at once, so they need all keys on a single
 * (master) node. On sharded setups references are left in place, until they are removed by {@see prune()}.
 *
 * Not final, as proxies of lazy cache pools extend it.
 *
 * @internal
 */
class RedisTagAwareAdapter extends SymfonyRedisTagAwareAdapter implements PruneableInterface
{
    /** @see AbstractTagAwareAdapter::TAGS_PREFIX */
    private const TAGS_PREFIX = "\0tags\0";

    private const SCAN_COUNT = 1000;
    private const TAGS_PER_SCRIPT = 50;
    private const TAG_SETS_PER_PIPELINE = 100;
    private const RELATIONS_PER_SCRIPT = 1000;

    /**
     * Functions shared by the scripts below, relying on the format of {@see TagAwareMarshaller}.
     *
     * An item is considered tagged if its tags can't be recognized (e.g. are compressed), to never lose a reference.
     */
    private const FUNCTIONS = <<<'LUA'
        redis.replicate_commands()

        -- returns serialized tags of an item, or nil if there is no item or it has an unknown format
        local function getTags(key)
            local header = redis.pcall('GETRANGE', key, 0, 12)
            if type(header) ~= 'string' or #header < 13 or header:byte(1) ~= 0x9D or header:byte(6) ~= 0 or header:byte(10) ~= 0x5F then
                return nil
            end
            local length = header:byte(11) * 65536 + header:byte(12) * 256 + header:byte(13)
            if length == 0 then
                return ''
            end

            return redis.call('GETRANGE', key, 13, 12 + length)
        end

        local function isTagged(key, tagId)
            if redis.call('EXISTS', key) == 0 then
                return false
            end
            local tags = getTags(key)
            if tags == nil then
                return true
            end
            if tags == '' then
                return false
            end

            local _, position = tagId:find('\0tags\0', 1, true)
            local tag = tagId:sub(position + 1)
            if tags:sub(1, 2) == 'a:' then
                return tags:find('"' .. tag .. '"', 1, true) ~= nil
            end
            if tags:sub(1, 4) == '\0\0\0\2' and #tag < 256 then
                -- igbinary, strings are preceded by type and length
                return tags:find('\17' .. string.char(#tag) .. tag, 1, true) ~= nil
            end

            return true
        end

LUA;

    /**
     * ARGV: key prefix, followed by pairs of tag id and item id.
     */
    private const REMOVE_RELATIONS_SCRIPT = self::FUNCTIONS . <<<'LUA'
        for i = 2, #ARGV, 2 do
            if not isTagged(ARGV[1] .. ARGV[i + 1], ARGV[i]) then
                redis.call('SREM', ARGV[1] .. ARGV[i], ARGV[i + 1])
            end
        end

        return 1
LUA;

    /**
     * ARGV: key prefix, count, followed by pairs of (prefixed) tag id and cursor.
     *
     * Deletes one batch of items per tag. Returns pairs of tag id and cursor for tags with references left to check,
     * pairs of id and serialized tags of the deleted items, and pairs of tag id and error for tags which failed.
     */
    private const INVALIDATE_SCRIPT = self::FUNCTIONS . <<<'LUA'
        local unfinished = {}
        local deleted = {}
        local failed = {}
        for i = 3, #ARGV, 2 do
            local tagId = ARGV[i]
            local result = redis.pcall('SSCAN', tagId, ARGV[i + 1], 'COUNT', ARGV[2])
            if result.err then
                table.insert(failed, tagId)
                table.insert(failed, result.err)
                result = {'0', {}}
            end
            for _, id in ipairs(result[2]) do
                local tags = getTags(ARGV[1] .. id)
                redis.call('DEL', ARGV[1] .. id)
                redis.call('SREM', tagId, id)
                if tags ~= nil and tags ~= '' then
                    table.insert(deleted, id)
                    table.insert(deleted, tags)
                end
            end
            if result[1] ~= '0' then
                table.insert(unfinished, tagId)
                table.insert(unfinished, result[1])
            end
        end

        return {unfinished, deleted, failed}
LUA;

    /**
     * KEYS: tag id. ARGV: cursor.
     *
     * Same as in Symfony 8.2: returns the next cursor and one batch of references, or 0 if the key is not a set.
     */
    private const SCAN_TAG_SET_SCRIPT = <<<'LUA'
        if 'set' ~= redis.call('TYPE', KEYS[1]).ok then
            return 0
        end

        return redis.call('SSCAN', KEYS[1], ARGV[1], 'COUNT', 1000)
LUA;

    /**
     * KEYS: tag id. ARGV: cursor, key prefix.
     *
     * Same as {@see SCAN_TAG_SET_SCRIPT}, but already removes the references. Returns none, as none are left to check.
     */
    private const PRUNE_TAG_SET_SCRIPT = self::FUNCTIONS . <<<'LUA'
        if 'set' ~= redis.call('TYPE', KEYS[1]).ok then
            return 0
        end

        local result = redis.call('SSCAN', KEYS[1], ARGV[1], 'COUNT', 1000)
        for _, id in ipairs(result[2]) do
            if not isTagged(ARGV[2] .. id, KEYS[1]) then
                redis.call('SREM', KEYS[1], id)
            end
        end

        return {result[1], {}}
LUA;

    /** @var mixed One of the clients supported by the constructor, Symfony proxies forward calls using __call() */
    private $redis;

    private string $rootNamespace;

    private string $tagIdPrefix;

    private MarshallerInterface $tagsMarshaller;

    private int $prunePause = 0;

    /**
     * @param \Redis|\RedisArray|\RedisCluster|PredisClientInterface|RedisProxy|RedisClusterProxy $redis
     */
    public function __construct(
        $redis,
        string $namespace = '',
        int $defaultLifetime = 0,
        ?MarshallerInterface $marshaller = null
    ) {
        parent::__construct($redis, $namespace, $defaultLifetime, $marshaller);

        $this->redis = $redis;
        $this->tagsMarshaller = $marshaller ?? new DefaultMarshaller();
        $this->rootNamespace = $namespace === '' ? '' : $namespace . ':';
        $this->tagIdPrefix = $this->rootNamespace . self::TAGS_PREFIX;
    }

    /**
     * @param int $milliseconds pause between two batches when pruning, leaves Redis time to handle other requests
     */
    public function setPrunePause(int $milliseconds): void
    {
        $this->prunePause = max(0, $milliseconds);
    }

    /**
     * Port of prune() from Symfony 8.2, {@see pruneTagSets()} and {@see pruneTagSet()} follow its code step by step.
     *
     * Intended differences, marked with their number in the code:
     *  1. On a single node, a reference is checked and removed in one step, by a script. Symfony takes separate steps, and
     *     restores references to items saved in between. An invalidation before they are restored misses these items, so
     *     outdated content would stay cached. The script also removes references to existing items which lost the tag.
     *     On sharded setups items can be on other nodes than the tag, so there it works like in Symfony.
     *  2. On Redis Cluster, replicas are not used while pruning. With the "failover" option set to "distribute" or
     *     "slaves", Symfony might ask a replica which does not have a new item yet, and remove the reference to it.
     *  3. If Redis fails to check an item, its reference is kept. Symfony handles this like a missing item.
     *  4. Pauses between batches, see {@see setPrunePause()}. Symfony does not pause.
     *  5. On a single node, {@see pruneTagSetsInPipeline()} first handles many tag sets per round trip. Symfony needs at
     *     least one per tag set, which takes too long with millions of them. Only what is left goes through its loop.
     */
    public function prune(): bool
    {
        if (!$this->isRedisCluster()) {
            return $this->pruneTagSets();
        }

        // Difference 2
        $failover = $this->redis->getOption(\RedisCluster::OPT_SLAVE_FAILOVER);
        $this->redis->setOption(\RedisCluster::OPT_SLAVE_FAILOVER, \RedisCluster::FAILOVER_NONE);
        try {
            return $this->pruneTagSets();
        } finally {
            $this->redis->setOption(\RedisCluster::OPT_SLAVE_FAILOVER, $failover);
        }
    }

    /**
     * {@see SymfonyRedisTagAwareAdapter::prune()} in Symfony 8.2, without support for Relay (added in Symfony 6.3).
     */
    private function pruneTagSets(): bool
    {
        $prefix = '';
        $prefixLen = 0;
        if ($this->redis instanceof PredisClientInterface) {
            $prefix = $this->getKeyPrefix();
            $prefixLen = strlen($prefix);
        }

        $ok = true;

        $hosts = $this->getHosts();
        $host = reset($hosts);
        if ($host instanceof PredisClient) {
            $connection = $host->getConnection();

            if ($connection instanceof Predis1ReplicationInterface) {
                $hosts = [$host->getClientFor('master')];
            } elseif ($connection instanceof Predis2ReplicationInterface) {
                $connection->switchToMaster();
                $hosts = [$host];
            }
        }

        foreach ($hosts as $host) {
            if (!$host instanceof PredisClientInterface) {
                $prefix = defined('Redis::SCAN_PREFIX') && (\Redis::SCAN_PREFIX & $host->getOption(\Redis::OPT_SCAN))
                    ? ''
                    : $host->getOption(\Redis::OPT_PREFIX);
                $prefixLen = strlen($host->getOption(\Redis::OPT_PREFIX) ?? '');
            }
            $pattern = $prefix . $this->rootNamespace . '*' . self::TAGS_PREFIX . '*';

            $cursor = null;
            do {
                $keys = $host instanceof PredisClientInterface
                    ? $host->scan($cursor ?? 0, ['MATCH' => $pattern, 'COUNT' => 1000])
                    : $host->scan($cursor, $pattern, 1000);
                if (isset($keys[1]) && is_array($keys[1])) {
                    $cursor = $keys[0];
                    $keys = $keys[1];
                }
                $keys = $this->pruneTagSetsInPipeline($keys ?: [], $prefixLen); // Difference 5
                foreach ($keys as $key) {
                    if ($prefixLen) {
                        $key = substr($key, $prefixLen);
                    }
                    $ok = $this->pruneTagSet($key) && $ok;
                }

                if ($cursor) {
                    $this->pausePruning(); // Difference 4
                }
            } while ($cursor);
        }

        return $ok;
    }

    /**
     * Not part of Symfony. Runs the script used by {@see pruneTagSet()} once per tag set, with many calls per round trip.
     *
     * This is enough for tag sets with up to about 1000 references. Each call is still a script of its own, so Redis can
     * handle other requests in between.
     *
     * @param string[] $keys tag sets, including key prefix (if any)
     *
     * @return string[] keys left for {@see pruneTagSet()}: larger tag sets, those which failed, and all on sharded setups
     */
    private function pruneTagSetsInPipeline(
        array $keys,
        int $prefixLen
    ): array {
        if ($this->isSharded()) {
            return $keys;
        }

        $keyPrefix = $this->getKeyPrefix();
        $left = [];
        foreach (array_chunk($keys, self::TAG_SETS_PER_PIPELINE) as $chunk) {
            $setIds = array_map(static fn (string $key): string => substr($key, $prefixLen), $chunk);
            $results = $this->pipeline(function () use ($setIds, $keyPrefix): iterable {
                foreach ($setIds as $setId) {
                    yield 'eval' => $this->redis instanceof PredisClientInterface
                        ? [self::PRUNE_TAG_SET_SCRIPT, 1, $setId, '0', $keyPrefix]
                        : [self::PRUNE_TAG_SET_SCRIPT, [$setId, '0', $keyPrefix], 1];
                }
            });

            $finished = [];
            foreach ($results as $setId => $result) {
                if ($result === 0 || (is_array($result) && $result[0] === '0')) {
                    $finished[] = $setId;
                }
            }

            array_push($left, ...array_values(array_diff_key($chunk, array_intersect($setIds, $finished))));
        }

        return $left;
    }

    /**
     * Method of the same name in Symfony 8.2.
     */
    private function pruneTagSet(string $setId): bool
    {
        // Difference 1: on a single node, the script already removes the references and returns none to check below
        $isSharded = $this->isSharded();
        $lua = $isSharded ? self::SCAN_TAG_SET_SCRIPT : self::PRUNE_TAG_SET_SCRIPT;
        $keyPrefix = $isSharded ? '' : $this->getKeyPrefix();

        $cursor = '0';
        do {
            $results = $this->pipeline(function () use ($lua, $setId, $cursor, $keyPrefix): iterable {
                yield 'eval' => $this->redis instanceof PredisClientInterface
                    ? [$lua, 1, $setId, $cursor, $keyPrefix]
                    : [$lua, [$setId, $cursor, $keyPrefix], 1];
            });

            $ids = null;
            foreach ($results as $result) {
                if ($result instanceof RedisException || $result instanceof PredisErrorInterface) {
                    CacheItem::log(
                        $this->logger,
                        'Failed to prune tag set "{key}": ' . $result->getMessage(),
                        ['key' => $setId, 'exception' => $result]
                    );

                    return false;
                }
                if (is_array($result)) {
                    [$cursor, $ids] = $result;
                }
            }

            if ($ids === null) {
                return true;
            }

            $dead = [];
            if ($ids) {
                foreach ($this->checkIfItemsExist($ids) as $id => $exists) {
                    if ($exists === 0) { // Difference 3
                        $dead[] = $id;
                    }
                }
            }

            if ($dead) {
                foreach ($this->pipeline(static function () use ($setId, $dead): iterable {
                    yield 'sRem' => array_merge([$setId], $dead);
                }) as $result) {
                }

                // Items saved while pruning might have been removed from the set right after their reference was added
                // to it. Checking them again and restoring their reference makes no save be lost.
                $revived = [];
                foreach ($this->checkIfItemsExist($dead) as $id => $exists) {
                    if ($exists !== 0) { // Difference 3
                        $revived[] = $id;
                    }
                }

                if ($revived) {
                    foreach ($this->pipeline(static function () use ($setId, $revived): iterable {
                        yield 'sAdd' => array_merge([$setId], $revived);
                    }) as $result) {
                    }
                }
            }

            if ($cursor !== '0') {
                $this->pausePruning(); // Difference 4
            }
        } while ($cursor !== '0');

        return true;
    }

    /**
     * @param string[] $ids
     *
     * @return iterable<string, mixed> 1 or 0, anything else means that Redis failed to check the item
     */
    private function checkIfItemsExist(array $ids): iterable
    {
        return $this->pipeline(static function () use ($ids): iterable {
            foreach ($ids as $id) {
                yield 'exists' => [$id];
            }
        });
    }

    /**
     * Gives access to the private method of the parent, from {@see RedisTrait}.
     *
     * @param \Closure(): iterable<string, mixed[]> $generator
     *
     * @return iterable<string, mixed>
     */
    private function pipeline(\Closure $generator): iterable
    {
        return (function () use ($generator): iterable {
            return $this->pipeline($generator);
        })->bindTo($this, SymfonyRedisTagAwareAdapter::class)();
    }

    /**
     * Gives access to the private method of the parent, from {@see RedisTrait}.
     *
     * @return array<mixed> clients, one per (master) node
     */
    private function getHosts(): array
    {
        return (function (): array {
            return $this->getHosts();
        })->bindTo($this, SymfonyRedisTagAwareAdapter::class)();
    }

    private function pausePruning(): void
    {
        if ($this->prunePause > 0) {
            usleep($this->prunePause * 1000);
        }
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string[]> $addTagData
     * @param array<string, string[]> $delTagData
     *
     * @return string[]
     */
    protected function doSave(
        array $values,
        int $lifetime,
        array $addTagData = [],
        array $delTagData = []
    ): array {
        // Symfony only passes tags which were not on the item when it was read, but these might be invalidated since
        foreach ($values as $id => $value) {
            foreach ($value['tags'] ?? [] as $tag) {
                $tagId = $this->tagIdPrefix . $tag;
                if (!in_array($id, $addTagData[$tagId] ?? [], true)) {
                    $addTagData[$tagId][] = $id;
                }
            }
        }

        return parent::doSave($values, $lifetime, $addTagData, $delTagData);
    }

    /**
     * Unlike the parent, also removes references to the invalidated items from all of their other tags.
     *
     * A failure must not keep other tags from being invalidated, as outdated content would stay cached.
     *
     * @param string[] $tagIds
     */
    protected function doInvalidate(array $tagIds): bool
    {
        if ($this->isSharded()) {
            return parent::doInvalidate($tagIds);
        }

        $ok = true;
        $keyPrefix = $this->getKeyPrefix();
        foreach (array_chunk($tagIds, self::TAGS_PER_SCRIPT) as $chunk) {
            $unfinished = [];
            foreach ($chunk as $tagId) {
                array_push($unfinished, $keyPrefix . $tagId, '0');
            }

            try {
                while (!empty($unfinished)) {
                    [$unfinished, $deleted, $failed] = $this->executeScript(
                        self::INVALIDATE_SCRIPT,
                        array_merge([$keyPrefix, self::SCAN_COUNT], $unfinished)
                    );
                    foreach (array_chunk($failed, 2) as [$tagId, $error]) {
                        $this->logFailure("Failed to invalidate tag \"$tagId\"", new CacheException($error));
                        $ok = false;
                    }
                    $this->removeTagRelations($this->getTagRelations($deleted));
                }
            } catch (\Exception $e) {
                $this->logFailure('Failed to invalidate tags', $e);
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * @param string[] $deletedItems pairs of id and serialized tags
     *
     * @return iterable<array{string, string}> pairs of tag id and item id
     */
    private function getTagRelations(array $deletedItems): iterable
    {
        for ($i = 0, $count = count($deletedItems); $i < $count; $i += 2) {
            try {
                $tags = $this->tagsMarshaller->unmarshall($deletedItems[$i + 1]);
            } catch (\Exception $e) {
                // References are left for prune()
                continue;
            }

            foreach ((array)$tags as $tag) {
                yield [$this->tagIdPrefix . $tag, $deletedItems[$i]];
            }
        }
    }

    /**
     * @param array<string, string[]> $tagData
     */
    protected function doDeleteTagRelations(array $tagData): bool
    {
        if ($this->isSharded()) {
            return true;
        }

        $this->removeTagRelations((static function () use ($tagData): iterable {
            foreach ($tagData as $tagId => $ids) {
                foreach ($ids as $id) {
                    yield [$tagId, $id];
                }
            }
        })());

        return true;
    }

    /**
     * Failures are only logged: the items are already deleted, and references left behind are removed by {@see prune()}.
     *
     * @param iterable<array{string, string}> $relations pairs of tag id and item id, there can be too many for an array
     */
    private function removeTagRelations(iterable $relations): void
    {
        $arguments = [];
        foreach ($relations as [$tagId, $id]) {
            array_push($arguments, $tagId, $id);
            if (count($arguments) === 2 * self::RELATIONS_PER_SCRIPT) {
                $this->executeRemoveRelationsScript($arguments);
                $arguments = [];
            }
        }

        if (!empty($arguments)) {
            $this->executeRemoveRelationsScript($arguments);
        }
    }

    /**
     * @param string[] $arguments pairs of tag id and item id
     */
    private function executeRemoveRelationsScript(array $arguments): void
    {
        try {
            $this->executeScript(self::REMOVE_RELATIONS_SCRIPT, array_merge([$this->getKeyPrefix()], $arguments));
        } catch (\Exception $e) {
            $this->logFailure('Failed to remove references to deleted cache items', $e);
        }
    }

    private function logFailure(
        string $message,
        \Exception $exception
    ): void {
        CacheItem::log($this->logger, $message . ': ' . $exception->getMessage(), ['exception' => $exception]);
    }

    /**
     * Keys are passed as arguments, with key prefix (if any) already applied, as clients only prefix declared keys.
     *
     * @param array<string|int> $arguments
     *
     * @return mixed
     *
     * @throws CacheException if Redis replies with an error, RedisException does not exist without ext-redis
     */
    private function executeScript(
        string $script,
        array $arguments
    ) {
        if ($this->redis instanceof PredisClientInterface) {
            $result = $this->redis->eval($script, 0, ...$arguments);
            if ($result instanceof PredisErrorInterface) {
                throw new CacheException($result->getMessage());
            }

            return $result;
        }

        $this->redis->clearLastError();
        $result = $this->redis->eval($script, $arguments, 0);
        if ($result === false) {
            throw new CacheException($this->redis->getLastError() ?? 'Failed to execute script');
        }

        return $result;
    }

    private function getKeyPrefix(): string
    {
        if ($this->redis instanceof PredisClientInterface) {
            $prefix = $this->redis->getOptions()->prefix;

            return $prefix ? $prefix->getPrefix() : '';
        }

        $prefix = $this->redis->getOption(\Redis::OPT_PREFIX);

        // RedisArray returns an option per host
        return (string)(is_array($prefix) ? reset($prefix) : $prefix);
    }

    private function isSharded(): bool
    {
        if ($this->redis instanceof PredisClientInterface) {
            $connection = $this->redis->getConnection();

            return $connection instanceof Predis1ClusterInterface || $connection instanceof Predis2ClusterInterface;
        }

        return $this->redis instanceof \RedisArray || $this->isRedisCluster();
    }

    private function isRedisCluster(): bool
    {
        return $this->redis instanceof \RedisCluster || $this->redis instanceof RedisClusterProxy;
    }
}
