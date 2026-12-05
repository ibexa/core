<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Security\Impersonation\EventSubscriber;

use Ibexa\Core\MVC\Symfony\Security\Impersonation\EventSubscriber\StaleImpersonationExitSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class StaleImpersonationExitSubscriberTest extends TestCase
{
    public function testRedirectsToUrlWithoutExitParameter(): void
    {
        $event = $this->createEvent(
            Request::create('/admin/dashboard?page=2&_switch_user=_exit'),
            new AuthenticationCredentialsNotFoundException('Could not find original Token object.'),
        );

        $this->createSubscriber(['parameter' => '_switch_user'])->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('http://localhost/admin/dashboard?page=2', $response->getTargetUrl());
    }

    public function testUsesFirewallParameter(): void
    {
        $event = $this->createEvent(
            Request::create('/admin/dashboard?_impersonate=_exit'),
            new AuthenticationCredentialsNotFoundException(),
        );

        $this->createSubscriber(['parameter' => '_impersonate'])->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('http://localhost/admin/dashboard', $response->getTargetUrl());
    }

    /**
     * @return iterable<string, array{Request, \Throwable, array{parameter: string}|null}>
     */
    public static function provideExceptionsLeftAlone(): iterable
    {
        yield 'another authentication exception' => [
            Request::create('/admin/dashboard?_switch_user=_exit'),
            new BadCredentialsException(),
            ['parameter' => '_switch_user'],
        ];
        yield 'no exit parameter' => [
            Request::create('/admin/dashboard'),
            new AuthenticationCredentialsNotFoundException(),
            ['parameter' => '_switch_user'],
        ];
        yield 'switching to a user' => [
            Request::create('/admin/dashboard?_switch_user=jane'),
            new AuthenticationCredentialsNotFoundException(),
            ['parameter' => '_switch_user'],
        ];
        yield 'firewall without switch_user' => [
            Request::create('/admin/dashboard?_switch_user=_exit'),
            new AuthenticationCredentialsNotFoundException(),
            null,
        ];
    }

    /**
     * @param array{parameter: string}|null $switchUser
     */
    #[DataProvider('provideExceptionsLeftAlone')]
    public function testLeavesException(
        Request $request,
        \Throwable $exception,
        ?array $switchUser
    ): void {
        $event = $this->createEvent($request, $exception);

        $this->createSubscriber($switchUser)->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    public function testRunsBeforeFirewallExceptionListener(): void
    {
        self::assertSame(
            ['kernel.exception' => ['onKernelException', 2]],
            StaleImpersonationExitSubscriber::getSubscribedEvents(),
        );
    }

    /**
     * @param array{parameter: string}|null $switchUser
     */
    private function createSubscriber(?array $switchUser): StaleImpersonationExitSubscriber
    {
        $security = self::createStub(Security::class);
        $security->method('getFirewallConfig')->willReturn(
            new FirewallConfig('ibexa_front', 'security.user_checker', switchUser: $switchUser),
        );

        return new StaleImpersonationExitSubscriber($security);
    }

    private function createEvent(
        Request $request,
        \Throwable $exception
    ): ExceptionEvent {
        return new ExceptionEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
    }
}
