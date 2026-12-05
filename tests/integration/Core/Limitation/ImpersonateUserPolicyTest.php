<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Limitation;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\MemberOfLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SubtreeLimitation;
use Ibexa\Core\Limitation\MemberOfLimitationType;
use Ibexa\Core\MVC\Symfony\Security\Authorization\Voter\ImpersonationVoter;
use Ibexa\Tests\Integration\Core\Repository\Limitation\PermissionResolver\BaseLimitationIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ImpersonateUserPolicyTest extends BaseLimitationIntegrationTestCase
{
    private const int ADMINISTRATOR_USERS_GROUP_ID = 12;

    private const int EDITORS_GROUP_ID = 13;

    /**
     * @return iterable<string, array{
     *     limitation: class-string<MemberOfLimitation|SubtreeLimitation>|null,
     *     groupIds: list<int>,
     *     expected: bool,
     * }>
     */
    public static function provideLimitations(): iterable
    {
        yield 'no limitation' => [
            'limitation' => null,
            'groupIds' => [],
            'expected' => true,
        ];
        yield 'member of the target\'s group' => [
            'limitation' => MemberOfLimitation::class,
            'groupIds' => [self::EDITORS_GROUP_ID],
            'expected' => true,
        ];
        yield 'member of another group' => [
            'limitation' => MemberOfLimitation::class,
            'groupIds' => [self::ADMINISTRATOR_USERS_GROUP_ID],
            'expected' => false,
        ];
        yield 'member of the impersonator\'s own groups' => [
            'limitation' => MemberOfLimitation::class,
            'groupIds' => [MemberOfLimitationType::SELF_USER_GROUP],
            'expected' => false,
        ];
        yield 'subtree of the target\'s group' => [
            'limitation' => SubtreeLimitation::class,
            'groupIds' => [self::EDITORS_GROUP_ID],
            'expected' => true,
        ];
        yield 'subtree of another group' => [
            'limitation' => SubtreeLimitation::class,
            'groupIds' => [self::ADMINISTRATOR_USERS_GROUP_ID],
            'expected' => false,
        ];
    }

    /**
     * @param class-string<MemberOfLimitation|SubtreeLimitation>|null $limitation
     * @param list<int> $groupIds
     */
    #[DataProvider('provideLimitations')]
    public function testCanUserImpersonate(
        ?string $limitation,
        array $groupIds,
        bool $expected
    ): void {
        $target = $this->createUserVersion1(uniqid('impersonated'), userGroupId: self::EDITORS_GROUP_ID);
        $limitations = $limitation === null ? [] : [$this->createLimitation($limitation, $groupIds)];

        $this->loginAsEditorUserWithLimitations(
            ImpersonationVoter::POLICY_MODULE,
            ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE,
            $limitations,
        );

        $this->assertCanUser(
            $expected,
            ImpersonationVoter::POLICY_MODULE,
            ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE,
            $limitations,
            $target,
        );
    }

    public function testPrivilegedPolicyHasNoLimitations(): void
    {
        $target = $this->createUserVersion1(uniqid('impersonated'), userGroupId: self::EDITORS_GROUP_ID);

        $this->loginAsEditorUserWithLimitations(
            ImpersonationVoter::POLICY_MODULE,
            ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE_PRIVILEGED,
        );

        $this->assertCanUser(
            true,
            ImpersonationVoter::POLICY_MODULE,
            ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE_PRIVILEGED,
            [],
            $target,
        );
    }

    /**
     * @param class-string<MemberOfLimitation|SubtreeLimitation> $limitation
     * @param list<int> $groupIds
     */
    private function createLimitation(
        string $limitation,
        array $groupIds
    ): Limitation {
        if ($limitation === MemberOfLimitation::class) {
            return new MemberOfLimitation(['limitationValues' => $groupIds]);
        }

        $repository = $this->getRepository();

        return new SubtreeLimitation([
            'limitationValues' => $repository->sudo(
                static fn (Repository $repository): array => array_map(
                    static fn (int $groupId): string => $repository->getUserService()
                        ->loadUserGroup($groupId)
                        ->getContentInfo()
                        ->getMainLocation()
                        ?->getPathString() ?? '',
                    $groupIds,
                ),
            ),
        ]);
    }
}
