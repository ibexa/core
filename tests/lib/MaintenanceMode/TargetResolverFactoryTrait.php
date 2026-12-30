<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use RuntimeException;

/**
 * @internal
 */
trait TargetResolverFactoryTrait
{
    /**
     * SiteAccesses "site" and "site_fr" in "site_group", "admin" in "admin_group"; the current repository is "default".
     *
     * @param array<string, string> $repositoryBySiteAccess repository alias by SiteAccess name; "default" when missing
     */
    private function createTargetResolver(array $repositoryBySiteAccess = []): TargetResolver
    {
        $siteAccesses = [];
        foreach (['site' => 'site_group', 'site_fr' => 'site_group', 'admin' => 'admin_group'] as $name => $group) {
            $siteAccess = new SiteAccess($name);
            $siteAccess->groups = [new SiteAccessGroup($group)];
            $siteAccesses[] = $siteAccess;
        }

        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willReturn($siteAccesses);

        return $this->createTargetResolverFor($siteAccessService, $repositoryBySiteAccess);
    }

    /**
     * Listing the SiteAccesses fails, as with Site Factory while the database is down.
     */
    private function createTargetResolverWithoutSiteAccessList(): TargetResolver
    {
        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willThrowException(new RuntimeException('Connection refused'));

        return $this->createTargetResolverFor($siteAccessService);
    }

    /**
     * @param array<string, string> $repositoryBySiteAccess repository alias by SiteAccess name; "default" when missing
     */
    private function createTargetResolverFor(
        SiteAccessServiceInterface $siteAccessService,
        array $repositoryBySiteAccess = []
    ): TargetResolver {
        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static fn (string $name, ?string $namespace = null, ?string $scope = null): string => $repositoryBySiteAccess[(string)$scope] ?? 'default'
        );

        $repositoryConfigurationProvider = $this->createStub(RepositoryConfigurationProvider::class);
        $repositoryConfigurationProvider->method('getCurrentRepositoryAlias')->willReturn('default');
        $repositoryConfigurationProvider->method('getDefaultRepositoryAlias')->willReturn('default');

        return new TargetResolver($siteAccessService, $configResolver, $repositoryConfigurationProvider);
    }
}
