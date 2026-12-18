<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Integration\Core\Repository\Values\User\Limitation;

use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\OwnerLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\PolicyDraft;
use Ibexa\Contracts\Core\Repository\Values\User\User;

/**
 * @covers \Ibexa\Contracts\Core\Repository\Values\User\Limitation\OwnerLimitation
 * @covers \Ibexa\Core\Limitation\OwnerLimitationType
 *
 * @group integration
 * @group limitation
 */
class OwnerLimitationTest extends BaseLimitationTest
{
    public function testOwnerLimitationAllow()
    {
        $this->expectException(NotFoundException::class);

        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();

        $contentService = $repository->getContentService();

        /* BEGIN: Use Case */
        $user = $this->createUserVersion1();

        $roleService = $repository->getRoleService();

        $role = $roleService->loadRoleByIdentifier('Editor');
        $roleDraft = $roleService->createRoleDraft($role);
        // Search for the new policy instance
        /** @var PolicyDraft $policy */
        $removePolicy = null;
        foreach ($roleDraft->getPolicies() as $policy) {
            if ('content' != $policy->module || 'remove' != $policy->function) {
                continue;
            }
            $removePolicy = $policy;
            break;
        }

        if (null === $removePolicy) {
            self::fail('No content:remove policy found.');
        }

        // Only allow remove for the user's own content
        $policyUpdate = $roleService->newPolicyUpdateStruct();
        $policyUpdate->addLimitation(
            new OwnerLimitation(
                ['limitationValues' => [1]]
            )
        );
        $roleService->updatePolicyByRoleDraft(
            $roleDraft,
            $removePolicy,
            $policyUpdate
        );
        $roleService->publishRoleDraft($roleDraft);

        $roleService->assignRoleToUser($role, $user);

        $content = $this->createWikiPage();

        $metadataUpdate = $contentService->newContentMetadataUpdateStruct();
        $metadataUpdate->ownerId = $user->id;

        $contentService->updateContentMetadata(
            $content->contentInfo,
            $metadataUpdate
        );

        $permissionResolver->setCurrentUserReference($user);

        $contentService->deleteContent(
            $contentService->loadContentInfo($content->id)
        );
        /* END: Use Case */

        $contentService->loadContent($content->id);
    }

    public function testOwnerLimitationForbid()
    {
        $this->expectException(UnauthorizedException::class);

        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();

        $contentService = $repository->getContentService();

        /* BEGIN: Use Case */
        $user = $this->createUserVersion1();

        $roleService = $repository->getRoleService();

        $role = $roleService->loadRoleByIdentifier('Editor');
        $roleDraft = $roleService->createRoleDraft($role);
        // Search for the new policy instance
        /** @var PolicyDraft $policy */
        $removePolicy = null;
        foreach ($roleDraft->getPolicies() as $policy) {
            if ('content' != $policy->module || 'remove' != $policy->function) {
                continue;
            }
            $removePolicy = $policy;
            break;
        }

        if (null === $removePolicy) {
            self::fail('No content:remove policy found.');
        }

        // Only allow remove for the user's own content
        $policyUpdate = $roleService->newPolicyUpdateStruct();
        $policyUpdate->addLimitation(
            new OwnerLimitation(
                ['limitationValues' => [1]]
            )
        );
        $roleService->updatePolicyByRoleDraft(
            $roleDraft,
            $removePolicy,
            $policyUpdate
        );
        $roleService->publishRoleDraft($roleDraft);

        $roleService->assignRoleToUser($role, $user);

        $content = $this->createWikiPage();

        $permissionResolver->setCurrentUserReference($user);

        // This call fails with an UnauthorizedException, because the current
        // user is not the content owner
        $contentService->deleteContent(
            $contentService->loadContentInfo($content->id)
        );
        /* END: Use Case */
    }

    public function testOwnerLimitationAllowsVersionRemoveForOwnDraftOfContentOwnedByAnotherUser(): void
    {
        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();
        $contentService = $repository->getContentService();

        /* BEGIN: Use Case */
        // Content is created (and owned) by the currently logged in admin user
        $content = $this->createWikiPage();

        $user = $this->createUserWithVersionRemoveOwnerLimitation();

        $permissionResolver->setCurrentUserReference($user);

        // $user creates their own draft of content that is still owned by the admin user
        $draft = $contentService->createContentDraft($content->getContentInfo());

        // This must succeed, because $user is the creator of this particular version,
        // even though they do not own the Content itself
        $contentService->deleteVersion($draft->getVersionInfo());
        /* END: Use Case */

        $this->expectException(NotFoundException::class);
        $repository->sudo(static function () use ($contentService, $draft): void {
            $contentService->loadVersionInfo(
                $draft->getContentInfo(),
                $draft->getVersionInfo()->getVersionNo()
            );
        });
    }

    public function testOwnerLimitationForbidsVersionRemoveForDraftCreatedByAnotherUser(): void
    {
        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();
        $contentService = $repository->getContentService();

        /* BEGIN: Use Case */
        // Content and its draft are created (and owned) by the currently logged in admin user
        $content = $this->createWikiPage();
        $draft = $contentService->createContentDraft($content->getContentInfo());

        $user = $this->createUserWithVersionRemoveOwnerLimitation();

        $permissionResolver->setCurrentUserReference($user);

        // This call fails with an UnauthorizedException, because $user neither owns
        // the Content nor created this particular draft/version
        $this->expectException(UnauthorizedException::class);
        $contentService->deleteVersion($draft->getVersionInfo());
        /* END: Use Case */
    }

    public function testOwnerLimitationForbidsVersionRemoveForOwnLastDraftOfContentOwnedByAnotherUser(): void
    {
        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();
        $contentService = $repository->getContentService();
        $adminUser = $permissionResolver->getCurrentUserReference();

        $user = $this->createUserWithVersionRemoveOwnerLimitation();

        /* BEGIN: Use Case */
        // $user creates a never published Content item
        $permissionResolver->setCurrentUserReference($user);
        $draft = $repository->sudo(function () use ($contentService): Content {
            return $contentService->createContent(
                $this->createWikiPageContentCreateStruct(),
                [$this->createWikiPageLocationCreateStruct($this->generateId('location', 60))]
            );
        });

        // Ownership of the Content item is transferred to the admin user
        $permissionResolver->setCurrentUserReference($adminUser);
        $metadataUpdate = $contentService->newContentMetadataUpdateStruct();
        $metadataUpdate->ownerId = $adminUser->getUserId();
        $contentService->updateContentMetadata($draft->getContentInfo(), $metadataUpdate);

        $permissionResolver->setCurrentUserReference($user);
        $versionInfo = $contentService->loadVersionInfo($draft->getContentInfo(), 1);
        self::assertSame($user->getUserId(), $versionInfo->creatorId);

        // This call fails with an UnauthorizedException, because removing the only version
        // removes the whole Content item, which $user does not own
        $this->expectException(UnauthorizedException::class);
        $contentService->deleteVersion($versionInfo);
        /* END: Use Case */
    }

    public function testVersionRemoveReloadsVersionInfoInsteadOfTrustingStaleDraft(): void
    {
        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();
        $contentService = $repository->getContentService();

        $content = $this->createWikiPage();

        $user = $this->createUserWithVersionRemoveOwnerLimitation();

        $permissionResolver->setCurrentUserReference($user);

        $draft = $contentService->createContentDraft($content->getContentInfo());
        $staleVersionInfo = $draft->getVersionInfo();

        // The draft gets published after $user loaded it, so $staleVersionInfo still says draft
        $repository->sudo(static function () use ($contentService, $staleVersionInfo): void {
            $contentService->publishVersion($staleVersionInfo);
        });

        $this->expectException(BadStateException::class);
        $contentService->deleteVersion($staleVersionInfo);
    }

    public function testOwnerLimitationGrantsVersionCreatorOnlyForVersionRemoval(): void
    {
        $repository = $this->getRepository();
        $permissionResolver = $repository->getPermissionResolver();
        $contentService = $repository->getContentService();

        $content = $this->createWikiPage();

        $user = $this->createUserWithVersionRemoveOwnerLimitation();

        $permissionResolver->setCurrentUserReference($user);

        $draft = $contentService->createContentDraft($content->getContentInfo());

        // Without the version removal intent, being the version creator does not substitute ownership
        self::assertFalse(
            $permissionResolver->canUser('content', 'versionremove', $draft->getVersionInfo())
        );
    }

    /**
     * Creates a user assigned to the Editor role, restricted so that the
     * content:versionremove policy only applies to versions the user created themselves.
     */
    private function createUserWithVersionRemoveOwnerLimitation(): User
    {
        $repository = $this->getRepository();
        $roleService = $repository->getRoleService();

        $user = $this->createUserVersion1();

        $role = $roleService->loadRoleByIdentifier('Editor');
        $roleDraft = $roleService->createRoleDraft($role);
        // Search for the new policy instance
        $versionRemovePolicy = null;
        /** @var PolicyDraft $policy */
        foreach ($roleDraft->getPolicies() as $policy) {
            if ('content' != $policy->module || 'versionremove' != $policy->function) {
                continue;
            }
            $versionRemovePolicy = $policy;
            break;
        }

        if (null === $versionRemovePolicy) {
            self::fail('No content:versionremove policy found.');
        }

        // Only allow version removal for versions the current user created themselves
        $policyUpdate = $roleService->newPolicyUpdateStruct();
        $policyUpdate->addLimitation(
            new OwnerLimitation(
                ['limitationValues' => [1]]
            )
        );
        $roleService->updatePolicyByRoleDraft(
            $roleDraft,
            $versionRemovePolicy,
            $policyUpdate
        );
        $roleService->publishRoleDraft($roleDraft);

        $roleService->assignRoleToUser($role, $user);

        return $user;
    }
}

class_alias(OwnerLimitationTest::class, 'eZ\Publish\API\Repository\Tests\Values\User\Limitation\OwnerLimitationTest');
