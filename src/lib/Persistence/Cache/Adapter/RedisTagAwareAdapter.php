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
use Predis\Connection\Cluster\ClusterInterface as Predis2ClusterInterface;
use Predis\Response\ErrorInterface as PredisErrorInterface;
use RedisException;
use Symfony\Component\Cache\Adapter\AbstractTagAwareAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter as SymfonyRedisTagAwareAdapter;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\Cache\Marshaller\TagAwareMarshaller;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\Traits\RedisClusterProxy;
use Symfony\Component\Cache\Traits\RedisProxy;

/**
 * Keeps tag sets consistent with the cache items they reference.
 *
 * Compared to the Symfony adapter:
 *  - saving an item always (re-)adds it to all of its tags, also if another process invalidated them since it was read,
 *  - deleting an item does not remove tag references of an item saved by another process in the meantime,
 *  - invalidating a tag also removes references to the invalidated items from their other tags,
 *  - {@see prune()} removes the remaining references: to items which expired, were evicted, or lost the tag since.
 *
 * All but the first rely on Lua scripts accessing items and tags at once, so they need all keys on a single (master)
 * node. On sharded setups references are left in place on delete and invalidation, and pruning is slower and only
 * removes references to items which don't exist, see {@see pruneShardedTag()}.
 *
 * @internal
 */
final class RedisTagAwareAdapter extends SymfonyRedisTagAwareAdapter implements PruneableInterface
{
    /** @see AbstractTagAwareAdapter::TAGS_PREFIX */
    private const TAGS_PREFIX = "\0tags\0";

    private const SCAN_COUNT = 1000;
    private const TAGS_PER_SCRIPT = 50;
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
            local header = redis.call('GETRANGE', key, 0, 12)
            if #header < 13 or header:byte(1) ~= 0x9D or header:byte(6) ~= 0 or header:byte(10) ~= 0x5F then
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
     * and pairs of id and serialized tags of the deleted items.
     */
    private const INVALIDATE_SCRIPT = self::FUNCTIONS . <<<'LUA'
        local unfinished = {}
        local deleted = {}
        for i = 3, #ARGV, 2 do
            local tagId = ARGV[i]
            local result = redis.call('SSCAN', tagId, ARGV[i + 1], 'COUNT', ARGV[2])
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

        return {unfinished, deleted}
LUA;

    /**
     * ARGV: cursor, pattern, count.
     */
    private const SCAN_SCRIPT = <<<'LUA'
        return redis.call('SCAN', ARGV[1], 'MATCH', ARGV[2], 'COUNT', ARGV[3])
LUA;

    /**
     * ARGV: key prefix, count, followed by pairs of (prefixed) tag id and cursor.
     *
     * Checks one batch of references per tag, returns pairs of tag id and cursor for those with references left to check.
     */
    private const PRUNE_SCRIPT = self::FUNCTIONS . <<<'LUA'
        local unfinished = {}
        for i = 3, #ARGV, 2 do
            local tag = ARGV[i]
            if redis.call('TYPE', tag).ok == 'set' then
                local result = redis.call('SSCAN', tag, ARGV[i + 1], 'COUNT', ARGV[2])
                for _, id in ipairs(result[2]) do
                    if not isTagged(ARGV[1] .. id, tag) then
                        redis.call('SREM', tag, id)
                    end
                end
                if result[1] ~= '0' then
                    table.insert(unfinished, tag)
                    table.insert(unfinished, result[1])
                end
            end
        end

        return unfinished
LUA;

    /** @var mixed One of the clients supported by the constructor, Symfony proxies forward calls using __call() */
    private $redis;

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
        $this->tagIdPrefix = ($namespace === '' ? '' : $namespace . ':') . self::TAGS_PREFIX;
    }

    /**
     * @param int $milliseconds pause between two batches when pruning, leaves Redis time to handle other requests
     */
    public function setPrunePause(int $milliseconds): void
    {
        $this->prunePause = max(0, $milliseconds);
    }

    public function prune(): bool
    {
        try {
            if ($this->isSharded()) {
                $this->pruneShards();
            } else {
                $this->pruneSingleNode();
            }
        } catch (\Exception $e) {
            if ($this->logger !== null) {
                $this->logger->warning('Failed to prune cache tags: ' . $e->getMessage(), ['exception' => $e]);
            }

            return false;
        }

        return true;
    }

    private function pruneSingleNode(): void
    {
        $keyPrefix = $this->getKeyPrefix();
        $cursor = '0';
        do {
            [$cursor, $tagIds] = $this->executeScript(
                self::SCAN_SCRIPT,
                [$cursor, $keyPrefix . $this->tagIdPrefix . '*', self::SCAN_COUNT]
            );

            foreach (array_chunk($tagIds, self::TAGS_PER_SCRIPT) as $chunk) {
                $this->pruneTags($keyPrefix, $chunk);
            }

            if ($cursor !== '0') {
                $this->pausePruning();
            }
        } while ($cursor !== '0');
    }

    private function pruneShards(): void
    {
        $pattern = $this->getKeyPrefix() . $this->tagIdPrefix . '*';
        foreach ($this->getShards() as $executeOnShard) {
            $cursor = '0';
            do {
                [$cursor, $tagIds] = $executeOnShard('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);
                foreach ($tagIds as $tagId) {
                    $this->pruneShardedTag($executeOnShard, $tagId);
                }

                if ($cursor !== '0') {
                    $this->pausePruning();
                }
            } while ($cursor !== '0');
        }
    }

    /**
     * Items can be on other shards than the tag, so checking them and removing references takes separate steps. An item
     * saved in between loses its new reference, which is why removed references are checked again and restored.
     *
     * @param \Closure(string|int ...$arguments): mixed $executeOnShard
     */
    private function pruneShardedTag(
        \Closure $executeOnShard,
        string $tagId
    ): void {
        $cursor = '0';
        do {
            [$cursor, $ids] = $executeOnShard('SSCAN', $tagId, $cursor, 'COUNT', self::SCAN_COUNT);
            $missing = array_filter($ids, fn (string $id): bool => !$this->itemExists($id));
            if (!empty($missing)) {
                $executeOnShard('SREM', $tagId, ...array_values($missing));

                $restored = array_filter($missing, fn (string $id): bool => $this->itemExists($id));
                if (!empty($restored)) {
                    $executeOnShard('SADD', $tagId, ...array_values($restored));
                }
            }

            if ($cursor !== '0') {
                $this->pausePruning();
            }
        } while ($cursor !== '0');
    }

    private function pausePruning(): void
    {
        if ($this->prunePause > 0) {
            usleep($this->prunePause * 1000);
        }
    }

    /**
     * @throws RedisException
     */
    private function itemExists(string $id): bool
    {
        $result = $this->redis->exists($id);
        // Clients return false or an error object on failure, which must not be mistaken for a missing item
        if (!is_int($result)) {
            throw new RedisException('Failed to check if a cache item exists');
        }

        return $result > 0;
    }

    /**
     * Returns a function per (master) node, executing a command on it. Key prefix (if any) is not applied to arguments.
     *
     * @return iterable<\Closure(string|int ...$arguments): mixed>
     */
    private function getShards(): iterable
    {
        if ($this->redis instanceof PredisClientInterface) {
            foreach ($this->redis->getConnection() as $connection) {
                $client = new PredisClient($connection);
                yield static function (...$arguments) use ($client) {
                    $result = $client->executeRaw($arguments);
                    // None of the used commands returns a string, unless it is an error message
                    if (is_string($result)) {
                        throw new RedisException($result);
                    }

                    return $result;
                };
            }
        } elseif ($this->redis instanceof \RedisArray) {
            $hosts = $this->redis->_hosts();
            if (!is_array($hosts)) {
                throw new RedisException('Failed to get hosts of RedisArray');
            }

            foreach ($hosts as $host) {
                $node = $this->redis->_instance($host);
                if (!$node instanceof \Redis) {
                    throw new RedisException("Failed to connect to $host");
                }

                yield static function (...$arguments) use ($node) {
                    $node->clearLastError();
                    $result = $node->rawCommand(...$arguments);
                    if ($result === false) {
                        throw new RedisException($node->getLastError() ?? "Failed to execute {$arguments[0]}");
                    }

                    return $result;
                };
            }
        } else {
            foreach ($this->redis->_masters() as $node) {
                yield function (...$arguments) use ($node) {
                    $this->redis->clearLastError();
                    $result = $this->redis->rawCommand($node, ...$arguments);
                    if ($result === false) {
                        throw new RedisException($this->redis->getLastError() ?? "Failed to execute {$arguments[0]}");
                    }

                    return $result;
                };
            }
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
     * @param string[] $tagIds
     */
    protected function doInvalidate(array $tagIds): bool
    {
        if ($this->isSharded()) {
            return parent::doInvalidate($tagIds);
        }

        $keyPrefix = $this->getKeyPrefix();
        foreach (array_chunk($tagIds, self::TAGS_PER_SCRIPT) as $chunk) {
            $unfinished = [];
            foreach ($chunk as $tagId) {
                array_push($unfinished, $keyPrefix . $tagId, '0');
            }

            while (!empty($unfinished)) {
                [$unfinished, $deleted] = $this->executeScript(
                    self::INVALIDATE_SCRIPT,
                    array_merge([$keyPrefix, self::SCAN_COUNT], $unfinished)
                );
                $this->doDeleteTagRelations($this->getTagRelations($deleted));
            }
        }

        return true;
    }

    /**
     * @param string[] $deletedItems pairs of id and serialized tags
     *
     * @return array<string, string[]>
     */
    private function getTagRelations(array $deletedItems): array
    {
        $tagData = [];
        foreach (array_chunk($deletedItems, 2) as [$id, $serializedTags]) {
            try {
                $tags = $this->tagsMarshaller->unmarshall($serializedTags);
            } catch (\Exception $e) {
                // References are left for prune()
                continue;
            }

            foreach ((array)$tags as $tag) {
                $tagData[$this->tagIdPrefix . $tag][] = $id;
            }
        }

        return $tagData;
    }

    /**
     * @param array<string, string[]> $tagData
     */
    protected function doDeleteTagRelations(array $tagData): bool
    {
        if ($this->isSharded()) {
            return true;
        }

        $keyPrefix = $this->getKeyPrefix();
        $relations = [];
        foreach ($tagData as $tagId => $ids) {
            foreach ($ids as $id) {
                $relations[] = [$tagId, $id];
            }
        }

        foreach (array_chunk($relations, self::RELATIONS_PER_SCRIPT) as $chunk) {
            $this->executeScript(self::REMOVE_RELATIONS_SCRIPT, array_merge([$keyPrefix], ...$chunk));
        }

        return true;
    }

    /**
     * @param string[] $tagIds
     */
    private function pruneTags(
        string $keyPrefix,
        array $tagIds
    ): void {
        $unfinished = [];
        foreach ($tagIds as $tagId) {
            array_push($unfinished, $tagId, '0');
        }

        while (!empty($unfinished)) {
            $unfinished = $this->executeScript(
                self::PRUNE_SCRIPT,
                array_merge([$keyPrefix, self::SCAN_COUNT], $unfinished)
            );

            if (!empty($unfinished)) {
                $this->pausePruning();
            }
        }
    }

    /**
     * Keys are passed as arguments, with key prefix (if any) already applied, as clients only prefix declared keys.
     *
     * @param array<string|int> $arguments
     *
     * @return mixed
     *
     * @throws RedisException
     */
    private function executeScript(
        string $script,
        array $arguments
    ) {
        if ($this->redis instanceof PredisClientInterface) {
            $result = $this->redis->eval($script, 0, ...$arguments);
            if ($result instanceof PredisErrorInterface) {
                throw new RedisException($result->getMessage());
            }

            return $result;
        }

        $this->redis->clearLastError();
        $result = $this->redis->eval($script, $arguments, 0);
        if ($result === false) {
            throw new RedisException($this->redis->getLastError() ?? 'Failed to execute script');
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

        return $this->redis instanceof \RedisArray
            || $this->redis instanceof \RedisCluster
            || $this->redis instanceof RedisClusterProxy;
    }
}
