<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\EventSubscriber;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\MVC\Symfony\Security\Impersonation\EventSubscriber\ImpersonatedRepositoryUserSubscriber;
use Ibexa\Core\MVC\Symfony\Security\User as IbexaUser;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\UserFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ImpersonatedRepositoryUserSubscriberTest extends TestCase
{
    private const string FIREWALL = 'ibexa_front';

    public function testSetsImpersonatedUserAsCurrentRepositoryUser(): void
    {
        $impersonated = UserFixture::createImpersonated();
        $permissionResolver = $this->createMock(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')
            ->willReturn(new UserReference(UserFixture::IMPERSONATOR_ID));
        $permissionResolver->expects($this->once())
            ->method('setCurrentUserReference')
            ->with($impersonated);

        $this->dispatch(
            $permissionResolver,
            self::createSwitchUserToken(new IbexaUser($impersonated, ['ROLE_USER'])),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    /**
     * @return iterable<string, array{?TokenInterface, HttpKernelInterface::*_REQUEST}>
     */
    public static function provideRequestsLeftAlone(): iterable
    {
        $impersonated = new IbexaUser(UserFixture::createImpersonated(), ['ROLE_USER']);

        yield 'impersonated user already current' => [
            self::createSwitchUserToken($impersonated),
            HttpKernelInterface::MAIN_REQUEST,
        ];
        yield 'sub-request' => [
            self::createSwitchUserToken($impersonated),
            HttpKernelInterface::SUB_REQUEST,
        ];
        yield 'not impersonating' => [
            new UsernamePasswordToken($impersonated, self::FIREWALL, ['ROLE_USER']),
            HttpKernelInterface::MAIN_REQUEST,
        ];
        yield 'impersonating a user outside the repository' => [
            self::createSwitchUserToken(new InMemoryUser('jane', null)),
            HttpKernelInterface::MAIN_REQUEST,
        ];
        yield 'no token' => [
            null,
            HttpKernelInterface::MAIN_REQUEST,
        ];
    }

    /**
     * @param HttpKernelInterface::*_REQUEST $requestType
     */
    #[DataProvider('provideRequestsLeftAlone')]
    public function testLeavesCurrentRepositoryUser(
        ?TokenInterface $token,
        int $requestType
    ): void {
        $permissionResolver = $this->createMock(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')
            ->willReturn(new UserReference(UserFixture::IMPERSONATED_ID));
        $permissionResolver->expects($this->never())->method('setCurrentUserReference');

        $this->dispatch($permissionResolver, $token, $requestType);
    }

    /**
     * @param HttpKernelInterface::*_REQUEST $requestType
     */
    private function dispatch(
        PermissionResolver $permissionResolver,
        ?TokenInterface $token,
        int $requestType
    ): void {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);

        new ImpersonatedRepositoryUserSubscriber($tokenStorage, $permissionResolver)->onKernelRequest(
            new RequestEvent(self::createStub(HttpKernelInterface::class), Request::create('/admin'), $requestType),
        );
    }

    private static function createSwitchUserToken(
        IbexaUser | InMemoryUser $user
    ): SwitchUserToken {
        $originalToken = new UsernamePasswordToken(
            new IbexaUser(UserFixture::createImpersonator(), ['ROLE_USER']),
            self::FIREWALL,
            ['ROLE_USER'],
        );

        return new SwitchUserToken($user, self::FIREWALL, ['ROLE_USER'], $originalToken);
    }
}
