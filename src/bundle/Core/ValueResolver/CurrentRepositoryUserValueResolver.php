<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\ValueResolver;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference;
use Ibexa\InternalContracts\Core\Attribute\CurrentRepositoryUser;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AsTargetedValueResolver(CurrentRepositoryUser::RESOLVER_NAME)]
final readonly class CurrentRepositoryUserValueResolver implements ValueResolverInterface
{
    public function __construct(
        private PermissionResolver $permissionResolver,
        private UserService $userService
    ) {}

    /**
     * @return array{UserReference}
     *
     * @throws NotFoundException
     */
    public function resolve(
        Request $request,
        ArgumentMetadata $argument
    ): array {
        $userReference = $this->permissionResolver->getCurrentUserReference();

        return match ($argument->getType()) {
            UserReference::class => [$userReference],
            User::class => [$this->userService->loadUser($userReference->getUserId())],
            default => throw new LogicException(
                sprintf(
                    'The "$%s" argument of "%s" must be typed as "%s" or "%s" to use the #[%s] attribute.',
                    $argument->getName(),
                    $argument->getControllerName(),
                    UserReference::class,
                    User::class,
                    CurrentRepositoryUser::class,
                )
            ),
        };
    }
}
