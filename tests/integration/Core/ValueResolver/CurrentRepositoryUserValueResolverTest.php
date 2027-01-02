<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\ValueResolver;

use Ibexa\Bundle\Core\ValueResolver\CurrentRepositoryUserValueResolver;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference;
use Ibexa\Contracts\Test\Core\IbexaTestCore;
use Ibexa\InternalContracts\Core\Attribute\CurrentRepositoryUser;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;

#[CoversClass(CurrentRepositoryUser::class)]
#[CoversClass(CurrentRepositoryUserValueResolver::class)]
final class CurrentRepositoryUserValueResolverTest extends RepositoryTestCase
{
    public function testInjectsUserReference(): void
    {
        $userReference = $this->resolveArgument(
            static fn (#[CurrentRepositoryUser] UserReference $user): null => null
        );

        self::assertInstanceOf(UserReference::class, $userReference);
        self::assertSame(self::ADMIN_USER_ID, $userReference->getUserId());
    }

    public function testInjectsUser(): void
    {
        $user = $this->resolveArgument(
            static fn (#[CurrentRepositoryUser] User $user): null => null
        );

        self::assertInstanceOf(User::class, $user);
        self::assertSame('admin', $user->getLogin());
    }

    public function testInjectsAnonymousUser(): void
    {
        $this->getIbexaTestCore()->setAnonymousUser();

        $user = $this->resolveArgument(
            static fn (#[CurrentRepositoryUser] User $user): null => null
        );

        self::assertInstanceOf(User::class, $user);
        self::assertSame(IbexaTestCore::ANONYMOUS_USER_ID, $user->getUserId());
    }

    public function testTakesPrecedenceOverRequestAttributeOfTheSameName(): void
    {
        $userReference = $this->resolveArgument(
            static fn (#[CurrentRepositoryUser] UserReference $user): null => null,
            ['user' => 'from-route']
        );

        self::assertInstanceOf(UserReference::class, $userReference);
        self::assertSame(self::ADMIN_USER_ID, $userReference->getUserId());
    }

    /**
     * @param array<string, string> $requestAttributes
     */
    private function resolveArgument(
        callable $controller,
        array $requestAttributes = []
    ): mixed {
        $argumentResolver = self::getContainer()->get('argument_resolver');
        self::assertInstanceOf(ArgumentResolverInterface::class, $argumentResolver);

        $arguments = $argumentResolver->getArguments(
            new Request(attributes: $requestAttributes),
            $controller
        );
        self::assertCount(1, $arguments);

        return $arguments[0];
    }
}
