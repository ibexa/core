<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Validates targets against the configured SiteAccesses and groups, resolves them per SiteAccess, and tells which
 * repository each SiteAccess uses.
 *
 * Listing the SiteAccesses can need the database (Site Factory reads its SiteAccesses from it), so nothing that has
 * to work without the database lists them: "all" (null) is never validated or expanded, and matching a request
 * only looks at the matched SiteAccess.
 *
 * @internal
 */
final class TargetResolver
{
    private SiteAccessServiceInterface $siteAccessService;

    private ConfigResolverInterface $configResolver;

    private RepositoryConfigurationProvider $repositoryConfigurationProvider;

    public function __construct(
        SiteAccessServiceInterface $siteAccessService,
        ConfigResolverInterface $configResolver,
        RepositoryConfigurationProvider $repositoryConfigurationProvider
    ) {
        $this->siteAccessService = $siteAccessService;
        $this->configResolver = $configResolver;
        $this->repositoryConfigurationProvider = $repositoryConfigurationProvider;
    }

    /**
     * @param string[]|null $targets null means all SiteAccesses and needs no validation
     *
     * @throws InvalidArgumentException when a target is neither a SiteAccess nor a SiteAccess group
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function validate(?array $targets): void
    {
        if ($targets === null) {
            return;
        }

        $unknown = $this->findUnknown($targets);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown target(s): %s. Use SiteAccess or SiteAccess group names.',
                implode(', ', $unknown)
            ));
        }
    }

    /**
     * @param string[] $targets
     *
     * @return string[] the targets that are neither a SiteAccess nor a SiteAccess group
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function findUnknown(array $targets): array
    {
        $siteAccessesByGroup = $this->getSiteAccessesByGroup();
        $siteAccessNames = $this->getSiteAccessNames();

        return array_values(array_filter(
            $targets,
            static fn (string $target): bool => !in_array($target, $siteAccessNames, true)
                && !isset($siteAccessesByGroup[$target])
        ));
    }

    /**
     * Whether the targets cover the given SiteAccess, directly or through its groups.
     *
     * @param string[]|null $targets null means all SiteAccesses
     */
    public function matches(
        ?array $targets,
        SiteAccess $siteAccess
    ): bool {
        if ($targets === null) {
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
     * Expands targets to the names of the SiteAccesses they cover.
     *
     * @param string[]|null $targets null means all SiteAccesses
     *
     * @return string[]
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function expand(?array $targets): array
    {
        $siteAccessNames = $this->getSiteAccessNames();
        if ($targets === null) {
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
     * SiteAccessService::getSiteAccessesRelation() also splits them by root location and needs one SiteAccess, so the
     * whole map is built here, the way it does.
     *
     * @return array<string, string[]> SiteAccess names indexed by repository alias; repositories without a
     *                                 SiteAccess are left out, as nothing could read their state
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function getSiteAccessNamesByRepository(): array
    {
        $defaultAlias = (string)$this->repositoryConfigurationProvider->getDefaultRepositoryAlias();

        $siteAccessNamesByRepository = [];
        foreach ($this->getSiteAccesses() as $siteAccess) {
            $alias = $this->configResolver->getParameter('repository', 'ibexa.site_access.config', $siteAccess->name) ?: $defaultAlias;
            $siteAccessNamesByRepository[(string)$alias][] = $siteAccess->name;
        }

        return $siteAccessNamesByRepository;
    }

    /**
     * The SiteAccesses of the repository this process runs for.
     *
     * @return string[]
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function getSiteAccessNamesOfCurrentRepository(): array
    {
        return $this->getSiteAccessNamesByRepository()[$this->getCurrentRepositoryAlias()] ?? [];
    }

    public function getCurrentRepositoryAlias(): string
    {
        return $this->repositoryConfigurationProvider->getCurrentRepositoryAlias();
    }

    /**
     * @return string[]
     */
    private function getSiteAccessNames(): array
    {
        $names = [];
        foreach ($this->getSiteAccesses() as $siteAccess) {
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
        foreach ($this->getSiteAccesses() as $siteAccess) {
            foreach ($siteAccess->groups as $group) {
                $siteAccessesByGroup[$this->getGroupName($group)][] = $siteAccess->name;
            }
        }

        return $siteAccessesByGroup;
    }

    /**
     * @return SiteAccess[]
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    private function getSiteAccesses(): array
    {
        try {
            $siteAccesses = [];
            foreach ($this->siteAccessService->getAll() as $siteAccess) {
                $siteAccesses[] = $siteAccess;
            }

            return $siteAccesses;
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Unable to list the SiteAccesses (Site Factory reads them from the database): ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * @param SiteAccessGroup|string $group
     */
    private function getGroupName($group): string
    {
        return $group instanceof SiteAccessGroup ? $group->getName() : (string)$group;
    }
}
