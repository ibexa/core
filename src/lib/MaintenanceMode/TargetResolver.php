<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use InvalidArgumentException;

/**
 * Validates targets against the configured SiteAccesses and groups, and resolves them per SiteAccess.
 *
 * @internal
 */
final class TargetResolver
{
    private SiteAccessServiceInterface $siteAccessService;

    public function __construct(SiteAccessServiceInterface $siteAccessService)
    {
        $this->siteAccessService = $siteAccessService;
    }

    /**
     * @param string[] $targets
     *
     * @throws InvalidArgumentException when a target is neither a SiteAccess nor a SiteAccess group
     */
    public function validate(array $targets): void
    {
        $siteAccessesByGroup = $this->getSiteAccessesByGroup();
        $siteAccessNames = $this->getSiteAccessNames();

        $unknown = [];
        foreach ($targets as $target) {
            if (!in_array($target, $siteAccessNames, true) && !isset($siteAccessesByGroup[$target])) {
                $unknown[] = $target;
            }
        }

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown target(s): %s. Use SiteAccess or SiteAccess group names.',
                implode(', ', $unknown)
            ));
        }
    }

    /**
     * Whether the targets (an empty array means all) cover the given SiteAccess, directly or through its groups.
     *
     * @param string[] $targets
     */
    public function matches(
        array $targets,
        SiteAccess $siteAccess
    ): bool {
        if ($targets === []) {
            return true;
        }

        if (in_array($siteAccess->name, $targets, true)) {
            return true;
        }

        foreach ($siteAccess->groups as $group) {
            if (in_array($this->getGroupName($group), $targets, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Expands targets (an empty array means all) to the names of the SiteAccesses they cover.
     *
     * @param string[] $targets
     *
     * @return string[]
     */
    public function expand(array $targets): array
    {
        $siteAccessNames = $this->getSiteAccessNames();
        if ($targets === []) {
            return $siteAccessNames;
        }

        $siteAccessesByGroup = $this->getSiteAccessesByGroup();

        $names = [];
        foreach ($targets as $target) {
            foreach ($siteAccessesByGroup[$target] ?? [] as $name) {
                $names[] = $name;
            }

            if (in_array($target, $siteAccessNames, true)) {
                $names[] = $target;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return string[]
     */
    private function getSiteAccessNames(): array
    {
        $names = [];
        foreach ($this->siteAccessService->getAll() as $siteAccess) {
            $names[] = $siteAccess->name;
        }

        return $names;
    }

    /**
     * @return array<string, string[]> SiteAccess names indexed by group name
     */
    private function getSiteAccessesByGroup(): array
    {
        $siteAccessesByGroup = [];
        foreach ($this->siteAccessService->getAll() as $siteAccess) {
            foreach ($siteAccess->groups as $group) {
                $siteAccessesByGroup[$this->getGroupName($group)][] = $siteAccess->name;
            }
        }

        return $siteAccessesByGroup;
    }

    /**
     * @param SiteAccessGroup|string $group
     */
    private function getGroupName($group): string
    {
        return $group instanceof SiteAccessGroup ? $group->getName() : (string)$group;
    }
}
