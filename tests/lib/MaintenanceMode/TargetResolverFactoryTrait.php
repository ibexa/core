<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MaintenanceMode\RepositoryResolver;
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
     * SiteAccesses "site" and "site_fr" in "site_group", "admin" in "admin_group".
     */
    private function createTargetResolver(): TargetResolver
    {
        return new TargetResolver($this->createSiteAccessServiceStub());
    }

    /**
     * The SiteAccesses of createTargetResolver(), in the given repositories; the current one is "default".
     *
     * @param array<string, string> $repositoryBySiteAccess repository alias by SiteAccess name; "default" when missing
     */
    private function createRepositoryResolver(array $repositoryBySiteAccess = []): RepositoryResolver
    {
        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static fn (string $name, ?string $namespace = null, ?string $scope = null): string => $repositoryBySiteAccess[(string)$scope] ?? 'default'
        );

        $repositoryConfigurationProvider = $this->createStub(RepositoryConfigurationProvider::class);
        $repositoryConfigurationProvider->method('getCurrentRepositoryAlias')->willReturn('default');
        $repositoryConfigurationProvider->method('getDefaultRepositoryAlias')->willReturn('default');

        return new RepositoryResolver($this->createSiteAccessServiceStub(), $configResolver, $repositoryConfigurationProvider);
    }

    private function createSiteAccessServiceStub(): SiteAccessServiceInterface
    {
        $siteAccesses = [];
        foreach (['site' => 'site_group', 'site_fr' => 'site_group', 'admin' => 'admin_group'] as $name => $group) {
            $siteAccess = new SiteAccess($name);
            $siteAccess->groups = [new SiteAccessGroup($group)];
            $siteAccesses[] = $siteAccess;
        }

        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willReturn($siteAccesses);

        return $siteAccessService;
    }

    /**
     * Listing the SiteAccesses fails, as with Site Factory while the database is down.
     */
    private function createTargetResolverWithoutSiteAccessList(): TargetResolver
    {
        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willThrowException(new RuntimeException('Connection refused'));

        return new TargetResolver($siteAccessService);
    }
}
