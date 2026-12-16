<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use InvalidArgumentException;

/**
 * Validates targets against the configured SiteAccesses and groups, and resolves them per SiteAccess.
 *
 * @internal
 */
final class TargetResolver
{
    /** @var string[] */
    private array $siteAccessNames;

    /** @var array<string, string[]> SiteAccess names indexed by group name */
    private array $siteAccessesByGroup;

    /**
     * @param string[] $siteAccessNames
     * @param array<string, string[]> $siteAccessesByGroup
     */
    public function __construct(
        array $siteAccessNames,
        array $siteAccessesByGroup
    ) {
        $this->siteAccessNames = array_values($siteAccessNames);
        $this->siteAccessesByGroup = $siteAccessesByGroup;
    }

    /**
     * @param string[] $targets
     *
     * @throws InvalidArgumentException when a target is neither a SiteAccess nor a SiteAccess group
     */
    public function validate(array $targets): void
    {
        $unknown = [];
        foreach ($targets as $target) {
            if (!in_array($target, $this->siteAccessNames, true) && !isset($this->siteAccessesByGroup[$target])) {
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
            $groupName = $group instanceof SiteAccessGroup ? $group->getName() : (string)$group;
            if (in_array($groupName, $targets, true)) {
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
        if ($targets === []) {
            return $this->siteAccessNames;
        }

        $names = [];
        foreach ($targets as $target) {
            if (isset($this->siteAccessesByGroup[$target])) {
                foreach ($this->siteAccessesByGroup[$target] as $name) {
                    $names[] = $name;
                }
            }

            if (in_array($target, $this->siteAccessNames, true)) {
                $names[] = $target;
            }
        }

        return array_values(array_unique($names));
    }
}
