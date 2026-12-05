<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Security\Voter;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Security\Impersonation\ImpersonationAttribute;
use Ibexa\Contracts\Core\Security\Impersonation\ImpersonationTargetCheckerInterface;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Security\Authorization\Voter\ImpersonationVoter;
use Ibexa\Core\MVC\Symfony\Security\User as IbexaUser;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\UserFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @phpstan-type TPermissions array{
 *     current?: int,
 *     impersonate?: bool,
 *     privileged?: bool,
 *     target_can_impersonate?: bool|array<mixed>,
 * }
 */
final class ImpersonationVoterTest extends TestCase
{
    private const int ANONYMOUS_USER_ID = 10;

    /**
     * @return iterable<string, array{
     *     subject: User|IbexaUser,
     *     permissions: TPermissions,
     *     impersonable: bool,
     *     expected: VoterInterface::ACCESS_*,
     * }>
     */
    public static function provideVotes(): iterable
    {
        $impersonated = UserFixture::createImpersonated();

        yield 'a user, with user/impersonate' => [
            'subject' => $impersonated,
            'permissions' => [],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_GRANTED,
        ];
        yield 'the security user passed by the switch_user listener' => [
            'subject' => new IbexaUser($impersonated, ['ROLE_USER']),
            'permissions' => [],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_GRANTED,
        ];
        yield 'without user/impersonate' => [
            'subject' => $impersonated,
            'permissions' => ['impersonate' => false, 'privileged' => true],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'oneself' => [
            'subject' => UserFixture::createImpersonator(),
            'permissions' => [],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'the anonymous user' => [
            'subject' => UserFixture::create(self::ANONYMOUS_USER_ID, 'anonymous'),
            'permissions' => [],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a disabled user' => [
            'subject' => UserFixture::create(UserFixture::IMPERSONATED_ID, 'jane', enabled: false),
            'permissions' => [],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a user a target checker rules out' => [
            'subject' => $impersonated,
            'permissions' => [],
            'impersonable' => false,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a user a target checker rules out, with user/impersonate_privileged' => [
            'subject' => $impersonated,
            'permissions' => ['privileged' => true],
            'impersonable' => false,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a user who can impersonate' => [
            'subject' => $impersonated,
            'permissions' => ['target_can_impersonate' => true],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a user who can impersonate within limitations' => [
            'subject' => $impersonated,
            'permissions' => ['target_can_impersonate' => [['limitation' => null, 'policies' => []]]],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
        yield 'a user who can impersonate, with user/impersonate_privileged' => [
            'subject' => $impersonated,
            'permissions' => ['target_can_impersonate' => true, 'privileged' => true],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_GRANTED,
        ];
        yield 'when the repository user is not the token user' => [
            'subject' => $impersonated,
            'permissions' => ['current' => 99],
            'impersonable' => true,
            'expected' => VoterInterface::ACCESS_DENIED,
        ];
    }

    /**
     * @param TPermissions $permissions
     * @param VoterInterface::ACCESS_* $expected
     */
    #[DataProvider('provideVotes')]
    public function testVote(
        User | IbexaUser $subject,
        array $permissions,
        bool $impersonable,
        int $expected
    ): void {
        $voter = $this->createVoter($permissions, $impersonable);

        self::assertSame(
            $expected,
            $voter->vote($this->createImpersonatorToken(), $subject, [ImpersonationAttribute::IMPERSONATE]),
        );
    }

    public function testDeniesTokenWithoutRepositoryUser(): void
    {
        $token = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main', ['ROLE_USER']);

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->createVoter()->vote($token, UserFixture::createImpersonated(), [ImpersonationAttribute::IMPERSONATE]),
        );
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideUnsupported(): iterable
    {
        yield 'another attribute' => ['ROLE_ALLOWED_TO_SWITCH', UserFixture::createImpersonated()];
        yield 'a subject that is not a user' => [ImpersonationAttribute::IMPERSONATE, new \stdClass()];
        yield 'no subject' => [ImpersonationAttribute::IMPERSONATE, null];
    }

    #[DataProvider('provideUnsupported')]
    public function testAbstains(
        string $attribute,
        mixed $subject
    ): void {
        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $this->createVoter()->vote($this->createImpersonatorToken(), $subject, [$attribute]),
        );
    }

    /**
     * @param TPermissions $permissions
     */
    private function createVoter(
        array $permissions = [],
        bool $impersonable = true
    ): ImpersonationVoter {
        $permissionResolver = self::createStub(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')->willReturn(
            new UserReference($permissions['current'] ?? UserFixture::IMPERSONATOR_ID),
        );
        $permissionResolver->method('canUser')->willReturnCallback(
            static fn (string $module, string $function): bool => match ($function) {
                ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE => $permissions['impersonate'] ?? true,
                ImpersonationVoter::POLICY_FUNCTION_IMPERSONATE_PRIVILEGED => $permissions['privileged'] ?? false,
                default => self::fail(sprintf('Unexpected permission check: %s/%s.', $module, $function)),
            },
        );
        $permissionResolver->method('hasAccess')->willReturn($permissions['target_can_impersonate'] ?? false);

        $configResolver = self::createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnMap([
            ['anonymous_user_id', null, null, self::ANONYMOUS_USER_ID],
        ]);

        $targetChecker = self::createStub(ImpersonationTargetCheckerInterface::class);
        $targetChecker->method('isImpersonable')->willReturn($impersonable);

        return new ImpersonationVoter($permissionResolver, $configResolver, [$targetChecker]);
    }

    private function createImpersonatorToken(): UsernamePasswordToken
    {
        return new UsernamePasswordToken(
            new IbexaUser(UserFixture::createImpersonator(), ['ROLE_USER']),
            'ibexa_front',
            ['ROLE_USER'],
        );
    }
}
