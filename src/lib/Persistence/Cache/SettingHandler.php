<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Persistence\Cache;

use Ibexa\Contracts\Core\Persistence\Setting\Handler as SettingHandlerInterface;
use Ibexa\Contracts\Core\Persistence\Setting\Setting;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException as APINotFoundException;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Psr\Cache\CacheException;
use Psr\Cache\InvalidArgumentException;

final class SettingHandler extends AbstractInMemoryPersistenceHandler implements SettingHandlerInterface
{
    private const SETTING_IDENTIFIER = 'setting';

    /**
     * Cached for a setting that does not exist, like UrlAliasHandler and UrlWildcardHandler do, so that asking for
     * a missing setting (e.g. maintenance mode while it is off) does not reach the database on every request.
     */
    private const NOT_FOUND = 0;

    /**
     * Short, as a request that misses the setting just before it is created can store "not found" after create()
     * invalidated it: the new setting then shows up at the latest this many seconds later.
     */
    private const NOT_FOUND_TTL = 5;

    /**
     * @throws InvalidArgumentException&\Throwable
     */
    public function create(
        string $group,
        string $identifier,
        string $serializedValue
    ): Setting {
        $this->logger->logCall(__METHOD__, ['group' => $group, 'identifier' => $identifier]);

        $setting = $this->persistenceHandler->settingHandler()->create($group, $identifier, $serializedValue);

        // Drops a cached "not found".
        $this->cache->invalidateTags([$this->getSettingTag($group, $identifier)]);

        return $setting;
    }

    /**
     * @throws InvalidArgumentException&\Throwable
     */
    public function update(
        string $group,
        string $identifier,
        string $serializedValue
    ): Setting {
        $this->logger->logCall(__METHOD__, ['group' => $group, 'identifier' => $identifier]);

        $setting = $this->persistenceHandler->settingHandler()->update($group, $identifier, $serializedValue);

        $this->cache->invalidateTags([$this->getSettingTag($group, $identifier)]);

        return $setting;
    }

    /**
     * @throws CacheException&\Throwable
     */
    public function load(
        string $group,
        string $identifier
    ): Setting {
        $cacheItem = $this->cache->getItem($this->getSettingTag($group, $identifier));
        if ($cacheItem->isHit()) {
            $setting = $cacheItem->get();
            if ($setting === self::NOT_FOUND) {
                throw new NotFoundException('Setting', ['group' => $group, 'identifier' => $identifier]);
            }

            return $setting;
        }

        $this->logger->logCall(__METHOD__, ['group' => $group, 'identifier' => $identifier]);

        try {
            $setting = $this->persistenceHandler->settingHandler()->load($group, $identifier);
        } catch (APINotFoundException $e) {
            $cacheItem->set(self::NOT_FOUND)
                ->expiresAfter(self::NOT_FOUND_TTL)
                ->tag([$this->getSettingTag($group, $identifier)]);
            $this->cache->save($cacheItem);

            throw $e;
        }

        $cacheItem->set($setting);
        $cacheItem->tag([
            $this->getSettingTag($setting->group, $setting->identifier),
        ]);
        $this->cache->save($cacheItem);

        return $setting;
    }

    /**
     * @throws (InvalidArgumentException&\Throwable)
     */
    public function delete(
        string $group,
        string $identifier
    ): void {
        $this->logger->logCall(__METHOD__, ['group' => $group, 'identifier' => $identifier]);

        $this->persistenceHandler->settingHandler()->delete($group, $identifier);

        $this->cache->invalidateTags([$this->getSettingTag($group, $identifier)]);
    }

    private function getSettingTag(
        string $group,
        string $identifier
    ): string {
        return $this->cacheIdentifierGenerator->generateTag(
            self::SETTING_IDENTIFIER,
            [$group, $identifier],
            true
        );
    }
}

class_alias(SettingHandler::class, 'eZ\Publish\Core\Persistence\Cache\SettingHandler');
