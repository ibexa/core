<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\MVC\Symfony\Templating\Twig\Extension;

use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SubtreeLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Core\MVC\Symfony\Templating\Twig\Extension\LocationExtension;
use Ibexa\Core\Repository\LocationResolver\PermissionAwareLocationResolver;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * @covers \Ibexa\Core\MVC\Symfony\Templating\Twig\Extension\LocationExtension
 */
final class LocationExtensionTest extends RepositoryTestCase
{
    private LocationExtension $extension;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension = new LocationExtension(
            new PermissionAwareLocationResolver($this->getIbexaTestCore()->getLocationService())
        );
    }

    public function testResolveParentLocationReturnsParentWhenItIsReadable(): void
    {
        [$parentLocation, $childLocation] = $this->createFolderTree();

        $resolvedLocation = $this->extension->resolveParentLocation($childLocation);

        self::assertNotNull($resolvedLocation);
        self::assertSame($parentLocation->getId(), $resolvedLocation->getId());
    }

    public function testResolveParentLocationReturnsNullWhenParentIsNotReadable(): void
    {
        [, $childLocation] = $this->createFolderTree();

        $permissionResolver = $this->getIbexaTestCore()->getPermissionResolver();
        $permissionResolver->setCurrentUserReference($this->createSubtreeLimitedUser($childLocation));

        // the Location itself stays readable, so a view built around it still has something to link to
        $location = $this->getIbexaTestCore()->getLocationService()->loadLocation($childLocation->getId());

        self::assertNull($this->extension->resolveParentLocation($location));
    }

    public function testResolveParentLocationStaysNullWhenCalledTwice(): void
    {
        [, $childLocation] = $this->createFolderTree();

        $permissionResolver = $this->getIbexaTestCore()->getPermissionResolver();
        $permissionResolver->setCurrentUserReference($this->createSubtreeLimitedUser($childLocation));

        $location = $this->getIbexaTestCore()->getLocationService()->loadLocation($childLocation->getId());

        // a template calls the function more than once for the same Location, once in a condition
        // and once to print it
        self::assertNull($this->extension->resolveParentLocation($location));
        self::assertNull($this->extension->resolveParentLocation($location));
    }

    public function testResolveParentLocationReturnsNullForTheRootLocation(): void
    {
        $rootLocation = $this->getIbexaTestCore()->getLocationService()->loadLocation(1);

        self::assertNull($this->extension->resolveParentLocation($rootLocation));
    }

    public function testResolveLocationReturnsTheReadableLocationWhenTheMainOneIsNot(): void
    {
        [, $childLocation] = $this->createFolderTree();
        $locationService = $this->getIbexaTestCore()->getLocationService();

        // a second, readable Location for a Content item whose main Location stays out of reach
        $readableParent = $this->createFolder(['eng-GB' => 'Readable parent']);
        $readableParentLocationId = $readableParent->getContentInfo()->getMainLocationId();
        self::assertNotNull($readableParentLocationId);

        $content = $this->createFolder(['eng-GB' => 'Shared'], $childLocation->getId());
        $secondLocation = $locationService->createLocation(
            $content->getContentInfo(),
            $locationService->newLocationCreateStruct($readableParentLocationId)
        );

        $permissionResolver = $this->getIbexaTestCore()->getPermissionResolver();
        $permissionResolver->setCurrentUserReference(
            $this->createSubtreeLimitedUser($locationService->loadLocation($secondLocation->getId()))
        );

        $resolvedLocation = $this->extension->resolveLocation($content->getContentInfo());

        self::assertNotNull($resolvedLocation);
        self::assertSame($secondLocation->getId(), $resolvedLocation->getId());
    }

    /**
     * @return array{Location, Location}
     */
    private function createFolderTree(): array
    {
        $locationService = $this->getIbexaTestCore()->getLocationService();

        $parent = $this->createFolder(['eng-GB' => 'Parent folder']);
        $parentLocationId = $parent->getContentInfo()->getMainLocationId();
        self::assertNotNull($parentLocationId);

        $child = $this->createFolder(['eng-GB' => 'Child folder'], $parentLocationId);
        $childLocationId = $child->getContentInfo()->getMainLocationId();
        self::assertNotNull($childLocationId);

        return [
            $locationService->loadLocation($parentLocationId),
            $locationService->loadLocation($childLocationId),
        ];
    }

    private function createSubtreeLimitedUser(Location $location): User
    {
        $roleService = $this->getIbexaTestCore()->getRoleService();
        $user = $this->createUser('subtree_editor', 'Subtree', 'Editor');

        $roleCreateStruct = $roleService->newRoleCreateStruct('subtree_reader');
        foreach (['read', 'versionread'] as $function) {
            $roleCreateStruct->addPolicy($roleService->newPolicyCreateStruct('content', $function));
        }
        $roleService->publishRoleDraft($roleService->createRole($roleCreateStruct));

        $roleService->assignRoleToUser(
            $roleService->loadRoleByIdentifier('subtree_reader'),
            $user,
            new SubtreeLimitation(['limitationValues' => [$location->getPathString()]])
        );

        return $user;
    }
}
