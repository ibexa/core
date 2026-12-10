<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Limitation;

use Ibexa\Contracts\Core\Persistence\Handler as SPIHandler;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\OwnerLimitation;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Limitation\LimitationValueValidator;
use Ibexa\Core\Limitation\OwnerLimitationType;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Limitation\OwnerLimitationType
 */
final class OwnerLimitationTypeTest extends TestCase
{
    public function testValidate(): void
    {
        $limitationType = new OwnerLimitationType(
            $this->createStub(SPIHandler::class),
            new LimitationValueValidator()
        );

        self::assertEquals(
            [
                new ValidationError(
                    "limitationValues[%key%] => '%value%' must be either 1 (owner) or 2 (session)",
                    null,
                    ['%value%' => 3, '%key%' => 1]
                ),
            ],
            $limitationType->validate(new OwnerLimitation(['limitationValues' => [1, 3]]))
        );
    }
}
