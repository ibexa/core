<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use RuntimeException;
use Throwable;

/**
 * Groups the SiteAccesses by the repository they use, so the command can store the state in every repository.
 *
 * @internal
 */
final class RepositoryResolver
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
     * The SiteAccesses of the repository this process runs for.
     *
     * @return string[]
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function getSiteAccessNamesOfCurrentRepository(): array
    {
        return $this->getSiteAccessNamesByRepository()[$this->repositoryConfigurationProvider->getCurrentRepositoryAlias()] ?? [];
    }

    public function getCurrentRepositoryAlias(): string
    {
        return $this->repositoryConfigurationProvider->getCurrentRepositoryAlias();
    }

    /**
     * @return array<string, string[]> SiteAccess names indexed by repository alias; repositories without a
     *                                 SiteAccess are left out, as nothing could read their state
     *
     * @throws RuntimeException when the SiteAccesses cannot be listed
     */
    public function getSiteAccessNamesByRepository(): array
    {
        $defaultAlias = $this->repositoryConfigurationProvider->getDefaultRepositoryAlias();

        try {
            $siteAccessNamesByRepository = [];
            foreach ($this->siteAccessService->getAll() as $siteAccess) {
                $alias = $this->configResolver->getParameter('repository', null, $siteAccess->name) ?: $defaultAlias;
                $siteAccessNamesByRepository[(string)$alias][] = $siteAccess->name;
            }

            return $siteAccessNamesByRepository;
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Unable to list the SiteAccesses (Site Factory reads them from the database): ' . $e->getMessage(),
                0,
                $e
            );
        }
    }
}
