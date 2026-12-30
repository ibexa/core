<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Limitation;

use Ibexa\Contracts\Core\Persistence\Handler as SPIHandler;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\ParentUserGroupLimitation;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Limitation\LimitationValueValidator;
use Ibexa\Core\Limitation\ParentUserGroupLimitationType;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Limitation\ParentUserGroupLimitationType
 */
final class ParentUserGroupLimitationTypeTest extends TestCase
{
    public function testValidate(): void
    {
        $limitationType = new ParentUserGroupLimitationType(
            $this->createStub(SPIHandler::class),
            new LimitationValueValidator()
        );

        self::assertEquals(
            [
                new ValidationError(
                    "limitationValues[%key%] => '%value%' must be 1 (owner)",
                    null,
                    ['%value%' => 2, '%key%' => 1]
                ),
            ],
            $limitationType->validate(new ParentUserGroupLimitation(['limitationValues' => [1, 2]]))
        );
    }
}
