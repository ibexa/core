<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\Persistence\Cache;

use Ibexa\Contracts\Core\Persistence\Setting\Handler as SettingHandler;
use Ibexa\Contracts\Core\Persistence\Setting\Setting;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Core\Base\Exceptions\NotFoundException as NotFound;
use Symfony\Component\Cache\CacheItem;

/**
 * Test case for Persistence\Cache\SettingHandler.
 */
class SettingHandlerTest extends AbstractCacheHandlerTest
{
    public function getHandlerMethodName(): string
    {
        return 'settingHandler';
    }

    public function getHandlerClassName(): string
    {
        return SettingHandler::class;
    }

    public function providerForUnCachedMethods(): array
    {
        // string $method, array $arguments, array? $tagGeneratingArguments, array? $keyGeneratingArguments, array? $tags, array? $key, ?mixed $returnValue
        return [
            [
                'create',
                ['group_a1', 'identifier_b2', 'value_c3'],
                [['setting', ['group_a1', 'identifier_b2'], true]],
                null,
                ['ibx-set-group_a1-identifier_b2'],
                null,
                new Setting(),
            ],
            [
                'update',
                ['group_a1', 'identifier_b2', 'update_value_c3'],
                [['setting', ['group_a1', 'identifier_b2'], true]],
                null,
                ['ibx-set-group_a1-identifier_b2'],
                null,
                new Setting(),
            ],
            [
                'delete',
                ['group_a1', 'identifier_b2'],
                [['setting', ['group_a1', 'identifier_b2'], true]],
                null,
                ['ibx-set-group_a1-identifier_b2'],
            ],
        ];
    }

    public function providerForCachedLoadMethodsHit(): array
    {
        $object = new Setting(['group' => 'group_a1', 'identifier' => 'identifier_b2']);

        // string $method, array $arguments, string $key, array? $tagGeneratingArguments, array? $tagGeneratingResults, array? $keyGeneratingArguments, array? $keyGeneratingResults, mixed? $data, bool $multi
        return [
            [
                'load',
                ['group_a1', 'identifier_b2'],
                'ibx-set-group_a1-identifier_b2',
                [['setting', ['group_a1', 'identifier_b2'], true]],
                ['ibx-set-group_a1-identifier_b2'],
                null,
                null,
                $object,
            ],
        ];
    }

    public function providerForCachedLoadMethodsMiss(): array
    {
        $object = new Setting(['group' => 'group_a1', 'identifier' => 'identifier_b2']);

        // string $method, array $arguments, string $key, array? $tagGeneratingArguments, array? $tagGeneratingResults, array? $keyGeneratingArguments, array? $keyGeneratingResults, mixed? $data, bool $multi
        return [
            [
                'load',
                ['group_a1', 'identifier_b2'],
                'ibx-set-group_a1-identifier_b2',
                [
                    ['setting', ['group_a1', 'identifier_b2'], true],
                    ['setting', ['group_a1', 'identifier_b2'], true],
                ],
                ['ibx-set-group_a1-identifier_b2', 'ibx-set-group_a1-identifier_b2'],
                null,
                null,
                $object,
            ],
        ];
    }

    /**
     * A missing setting is cached as "not found" for a short time, tagged so that create() drops it.
     */
    public function testLoadCachesNotFoundBriefly(): void
    {
        $this->cacheIdentifierGeneratorMock->method('generateTag')->willReturn('ibx-set-group_a1-identifier_b2');
        $cacheItem = $this->createCacheItem('ibx-set-group_a1-identifier_b2', null, false);
        $this->cacheMock->method('getItem')->willReturn($cacheItem);
        $this->cacheMock->expects(self::once())->method('save')->with($cacheItem);

        $innerHandler = $this->createMock(SettingHandler::class);
        $innerHandler->method('load')->willThrowException(new NotFound('Setting', ['group' => 'group_a1', 'identifier' => 'identifier_b2']));
        $this->persistenceHandlerMock->method('settingHandler')->willReturn($innerHandler);

        try {
            $this->persistenceCacheHandler->settingHandler()->load('group_a1', 'identifier_b2');
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException $e) {
        }

        self::assertSame(0, $cacheItem->get());
        self::assertSame(['ibx-set-group_a1-identifier_b2' => 'ibx-set-group_a1-identifier_b2'], $this->getNewTags($cacheItem));
        self::assertEqualsWithDelta(time() + 5, $this->getExpiry($cacheItem), 1);
    }

    public function testLoadThrowsNotFoundFromTheCacheWithoutReachingTheDatabase(): void
    {
        $this->cacheIdentifierGeneratorMock->method('generateTag')->willReturn('ibx-set-group_a1-identifier_b2');
        $this->cacheMock->method('getItem')->willReturn($this->createCacheItem('ibx-set-group_a1-identifier_b2', 0, true));
        $this->persistenceHandlerMock->expects(self::never())->method('settingHandler');

        $this->expectException(NotFoundException::class);

        $this->persistenceCacheHandler->settingHandler()->load('group_a1', 'identifier_b2');
    }

    /**
     * @param mixed $value
     */
    private function createCacheItem(
        string $key,
        $value,
        bool $isHit
    ): CacheItem {
        return ($this->cacheItemsClosure)($key, $value, $isHit);
    }

    /**
     * @return array<string, string>
     */
    private function getNewTags(CacheItem $cacheItem): array
    {
        return (fn (): array => $this->newMetadata[CacheItem::METADATA_TAGS] ?? [])->call($cacheItem);
    }

    private function getExpiry(CacheItem $cacheItem): ?float
    {
        return (fn (): ?float => $this->expiry)->call($cacheItem);
    }
}

class_alias(SettingHandlerTest::class, 'eZ\Publish\Core\Persistence\Cache\Tests\SettingHandlerTest');
