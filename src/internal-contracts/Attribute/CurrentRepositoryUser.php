<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\InternalContracts\Core\Attribute;

use Attribute;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;

/**
 * Injects the current Repository user into a controller argument typed as UserReference or User.
 *
 * @internal
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class CurrentRepositoryUser extends ValueResolver
{
    public const string RESOLVER_NAME = 'ibexa.current_repository_user';

    public function __construct()
    {
        parent::__construct(self::RESOLVER_NAME);
    }
}
