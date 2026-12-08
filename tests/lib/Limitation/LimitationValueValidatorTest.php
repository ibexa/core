<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Limitation;

use Ibexa\Contracts\Core\Repository\Values\User\Limitation\OwnerLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SectionLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\UserGroupLimitation;
use Ibexa\Core\Base\Exceptions\InvalidArgumentType;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Limitation\LimitationValueValidator;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Limitation\LimitationValueValidator
 */
final class LimitationValueValidatorTest extends TestCase
{
    private const MISSING_VALUE = 'missing';

    private LimitationValueValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new LimitationValueValidator();
    }

    public function testValidateValuesExist(): void
    {
        $limitation = new SectionLimitation(['limitationValues' => [3, self::MISSING_VALUE]]);

        $validationErrors = $this->validator->validateValuesExist(
            $limitation,
            static function ($value): void {
                if ($value === self::MISSING_VALUE) {
                    throw new NotFoundException('Section', $value);
                }
            }
        );

        self::assertEquals(
            [
                new ValidationError(
                    "limitationValues[%key%] => '%value%' does not exist in the backend",
                    null,
                    ['%value%' => self::MISSING_VALUE, '%key%' => 1]
                ),
            ],
            $validationErrors
        );
    }

    /**
     * @dataProvider providerForTestValidateOwnerValues
     *
     * @param list<int> $values
     * @param list<ValidationError> $expectedErrors
     */
    public function testValidateOwnerValues(
        array $values,
        array $expectedErrors
    ): void {
        self::assertEquals(
            $expectedErrors,
            $this->validator->validateOwnerValues(new OwnerLimitation(['limitationValues' => $values]))
        );
    }

    /**
     * @return iterable<string, array{list<int>, list<ValidationError>}>
     */
    public function providerForTestValidateOwnerValues(): iterable
    {
        yield 'owner and session' => [[1, 2], []];
        yield 'unknown value' => [
            [1, 3],
            [
                new ValidationError(
                    "limitationValues[%key%] => '%value%' must be either 1 (owner) or 2 (session)",
                    null,
                    ['%value%' => 3, '%key%' => 1]
                ),
            ],
        ];
    }

    /**
     * @dataProvider providerForTestValidateUserGroupValues
     *
     * @param list<int> $values
     * @param list<ValidationError> $expectedErrors
     */
    public function testValidateUserGroupValues(
        array $values,
        array $expectedErrors
    ): void {
        self::assertEquals(
            $expectedErrors,
            $this->validator->validateUserGroupValues(new UserGroupLimitation(['limitationValues' => $values]))
        );
    }

    /**
     * @return iterable<string, array{list<int>, list<ValidationError>}>
     */
    public function providerForTestValidateUserGroupValues(): iterable
    {
        yield 'owner' => [[1], []];
        yield 'session' => [
            [1, 2],
            [
                new ValidationError(
                    "limitationValues[%key%] => '%value%' must be 1 (owner)",
                    null,
                    ['%value%' => 2, '%key%' => 1]
                ),
            ],
        ];
    }

    public function testAcceptIntOrStringValuesKeepsValuesUnchanged(): void
    {
        $limitation = new SectionLimitation(['limitationValues' => [1, 'abc', '2']]);

        $this->validator->acceptIntOrStringValues($limitation);

        self::assertSame([1, 'abc', '2'], $limitation->limitationValues);
    }

    public function testAcceptIntOrStringValuesThrowsOnFloatValue(): void
    {
        $this->expectException(InvalidArgumentType::class);
        $this->expectExceptionMessage('$limitationValue->limitationValues[1]');

        $this->validator->acceptIntOrStringValues(new SectionLimitation(['limitationValues' => [1, 2.5]]));
    }

    public function testAcceptIntValuesCastsNumericStrings(): void
    {
        $limitation = new OwnerLimitation(['limitationValues' => ['1', 2]]);

        $this->validator->acceptIntValues($limitation);

        self::assertSame([1, 2], $limitation->limitationValues);
    }

    public function testAcceptIntValuesThrowsOnNonNumericValue(): void
    {
        $this->expectException(InvalidArgumentType::class);

        $this->validator->acceptIntValues(new OwnerLimitation(['limitationValues' => [1, 'owner']]));
    }

    public function testAcceptUserGroupValuesCastsTrueAndNumericStrings(): void
    {
        $limitation = new UserGroupLimitation(['limitationValues' => [true, '1']]);

        $this->validator->acceptUserGroupValues($limitation);

        self::assertSame([1, 1], $limitation->limitationValues);
    }
}
