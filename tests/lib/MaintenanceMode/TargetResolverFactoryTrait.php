<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;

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
        $siteAccesses = [];
        foreach (['site' => 'site_group', 'site_fr' => 'site_group', 'admin' => 'admin_group'] as $name => $group) {
            $siteAccess = new SiteAccess($name);
            $siteAccess->groups = [new SiteAccessGroup($group)];
            $siteAccesses[] = $siteAccess;
        }

        $siteAccessService = $this->createStub(SiteAccessServiceInterface::class);
        $siteAccessService->method('getAll')->willReturn($siteAccesses);

        return new TargetResolver($siteAccessService);
    }
}
