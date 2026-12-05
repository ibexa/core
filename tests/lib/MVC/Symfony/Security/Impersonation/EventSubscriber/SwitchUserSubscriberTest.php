<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\EventSubscriber;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\MVC\Symfony\Security\Impersonation\EventSubscriber\SwitchUserSubscriber;
use Ibexa\Core\MVC\Symfony\Security\User as IbexaUser;
use Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\UserFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final class SwitchUserSubscriberTest extends TestCase
{
    private const string FIREWALL = 'ibexa_front';

    public function testSetsTargetUserAsCurrentRepositoryUser(): void
    {
        $impersonated = UserFixture::createImpersonated();
        $permissionResolver = $this->createMock(PermissionResolver::class);
        $permissionResolver->expects($this->once())
            ->method('setCurrentUserReference')
            ->with($impersonated);

        new SwitchUserSubscriber($permissionResolver)->onSwitchUser(
            $this->createEvent(new IbexaUser($impersonated, ['ROLE_USER']), self::createRequestWithSession()),
        );
    }

    public function testIgnoresUserOutsideRepository(): void
    {
        $permissionResolver = $this->createMock(PermissionResolver::class);
        $permissionResolver->expects($this->never())->method('setCurrentUserReference');

        new SwitchUserSubscriber($permissionResolver)->onSwitchUser(
            $this->createEvent(new InMemoryUser('jane', null), self::createRequestWithSession()),
        );
    }

    public function testMigratesSessionKeepingItsData(): void
    {
        $request = self::createRequestWithSession();
        $session = $request->getSession();
        $session->set('_csrf/token', 'value');
        $sessionId = $session->getId();

        new SwitchUserSubscriber(self::createStub(PermissionResolver::class))->onSwitchUser(
            $this->createEvent(new IbexaUser(UserFixture::createImpersonated(), ['ROLE_USER']), $request),
        );

        self::assertNotSame($sessionId, $session->getId());
        self::assertSame('value', $session->get('_csrf/token'));
    }

    public function testAcceptsRequestWithoutSession(): void
    {
        $request = Request::create('/admin/view/42');

        new SwitchUserSubscriber(self::createStub(PermissionResolver::class))->onSwitchUser(
            $this->createEvent(new IbexaUser(UserFixture::createImpersonated(), ['ROLE_USER']), $request),
        );

        self::assertFalse($request->hasSession());
    }

    public function testRunsAfterHttpCacheUserContextInvalidation(): void
    {
        self::assertSame(
            ['security.switch_user' => ['onSwitchUser', -10]],
            SwitchUserSubscriber::getSubscribedEvents(),
        );
    }

    private function createEvent(
        UserInterface $targetUser,
        Request $request
    ): SwitchUserEvent {
        $originalToken = new UsernamePasswordToken(
            new IbexaUser(UserFixture::createImpersonator(), ['ROLE_USER']),
            self::FIREWALL,
            ['ROLE_USER'],
        );

        return new SwitchUserEvent(
            $request,
            $targetUser,
            new SwitchUserToken($targetUser, self::FIREWALL, ['ROLE_USER'], $originalToken),
        );
    }

    private static function createRequestWithSession(): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $request = Request::create('/admin/view/42');
        $request->setSession($session);

        return $request;
    }
}
