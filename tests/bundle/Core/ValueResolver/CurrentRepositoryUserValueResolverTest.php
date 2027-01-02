<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\ValueResolver;

use Ibexa\Bundle\Core\ValueResolver\CurrentRepositoryUserValueResolver;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference as APIUserReference;
use Ibexa\Core\Repository\Values\User\UserReference;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[CoversClass(CurrentRepositoryUserValueResolver::class)]
final class CurrentRepositoryUserValueResolverTest extends TestCase
{
    private const int USER_ID = 123;

    private UserReference $userReference;

    private MockObject & UserService $userServiceMock;

    private CurrentRepositoryUserValueResolver $resolver;

    protected function setUp(): void
    {
        $this->userReference = new UserReference(self::USER_ID);
        $permissionResolver = self::createStub(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')->willReturn($this->userReference);
        $this->userServiceMock = $this->createMock(UserService::class);

        $this->resolver = new CurrentRepositoryUserValueResolver($permissionResolver, $this->userServiceMock);
    }

    public function testResolvesUserReferenceWithoutLoadingUser(): void
    {
        $this->userServiceMock->expects($this->never())->method('loadUser');

        self::assertSame(
            [$this->userReference],
            $this->resolver->resolve(new Request(), $this->createArgumentMetadata(APIUserReference::class))
        );
    }

    public function testResolvesLoadedUser(): void
    {
        $user = self::createStub(User::class);
        $this->userServiceMock
            ->expects($this->once())
            ->method('loadUser')
            ->with(self::USER_ID)
            ->willReturn($user);

        self::assertSame(
            [$user],
            $this->resolver->resolve(new Request(), $this->createArgumentMetadata(User::class))
        );
    }

    #[DataProvider('provideUnsupportedTypes')]
    public function testThrowsOnUnsupportedType(?string $type): void
    {
        $this->userServiceMock->expects($this->never())->method('loadUser');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "$user" argument of "App\Controller::action" must be typed as');
        $this->resolver->resolve(new Request(), $this->createArgumentMetadata($type));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideUnsupportedTypes(): iterable
    {
        yield 'no type' => [null];
        yield 'scalar' => ['int'];
        yield 'union of supported types' => [User::class . '|' . APIUserReference::class];
    }

    private function createArgumentMetadata(?string $type): ArgumentMetadata
    {
        return new ArgumentMetadata(
            'user',
            $type,
            false,
            false,
            null,
            controllerName: 'App\Controller::action',
        );
    }
}
