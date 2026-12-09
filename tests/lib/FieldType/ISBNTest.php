<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\FieldType;

use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\ISBN\Type as ISBN;
use Ibexa\Core\FieldType\ISBN\Value as ISBNValue;
use Ibexa\Core\FieldType\ValidationError;
use PHPUnit\Framework\Attributes\Group;

#[Group('fieldType')]
#[Group('ibexa_isbn')]
class ISBNTest extends FieldTypeTestCase
{
    protected function createFieldTypeUnderTest(): ISBN
    {
        $fieldType = new ISBN();
        $fieldType->setTransformationProcessor($this->getTransformationProcessorMock());

        return $fieldType;
    }

    protected function getValidatorConfigurationSchemaExpectation(): array
    {
        return [];
    }

    protected function getSettingsSchemaExpectation(): array
    {
        return [
            'isISBN13' => [
                'type' => 'boolean',
                'default' => true,
            ],
        ];
    }

    protected function getEmptyValueExpectation(): ISBNValue
    {
        return new ISBNValue();
    }

    public static function provideInvalidInputForAcceptValue(): iterable
    {
        return [
            [
                1234567890,
                InvalidArgumentException::class,
            ],
            [
                [],
                InvalidArgumentException::class,
            ],
            [
                new \stdClass(),
                InvalidArgumentException::class,
            ],
            [
                44.55,
                InvalidArgumentException::class,
            ],
        ];
    }

    public static function provideValidInputForAcceptValue(): iterable
    {
        yield 'ISBN-13 standard' => [
            '9789722514095',
            new ISBNValue('9789722514095'),
        ];

        yield 'ISBN-13 with dashes' => [
            '978-972-25-1409-5',
            new ISBNValue('978-972-25-1409-5'),
        ];

        yield 'ISBN-10 with X checksum' => [
            '0-9752298-0-X',
            new ISBNValue('0-9752298-0-X'),
        ];
    }

    public static function provideInputForToHash(): iterable
    {
        return [
            [
                new ISBNValue('9789722514095'),
                '9789722514095',
            ],
        ];
    }

    public static function provideInputForFromHash(): iterable
    {
        return [
            [
                '9789722514095',
                new ISBNValue('9789722514095'),
            ],
        ];
    }

    protected function provideFieldTypeIdentifier(): string
    {
        return 'ibexa_isbn';
    }

    public static function provideDataForGetName(): array
    {
        return [
            [new ISBNValue(), '', [], 'en_GB'],
            [new ISBNValue('9789722514095'), '9789722514095', [], 'en_GB'],
        ];
    }

    public static function provideValidDataForValidate(): iterable
    {
        yield 'empty value with ISBN-13' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue(),
        ];

        yield 'empty value with ISBN-10' => [
            [
                'fieldSettings' => [
                    'isISBN13' => false,
                ],
            ],
            new ISBNValue(),
        ];

        yield 'valid ISBN-13' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('9789722514095'),
        ];

        yield 'valid ISBN-10' => [
            [
                'fieldSettings' => [
                    'isISBN13' => false,
                ],
            ],
            new ISBNValue('0-9752298-0-X'),
        ];
    }

    public static function provideInvalidDataForValidate(): iterable
    {
        yield 'ISBN-13 when ISBN-10 required' => [
            [
                'fieldSettings' => [
                    'isISBN13' => false,
                ],
            ],
            new ISBNValue('9789722514095'),
            [
                new ValidationError('ISBN-10 must be 10 character length', null, [], 'isbn'),
            ],
        ];

        yield 'ISBN-13 too short' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('978972251409'),
            [
                new ValidationError(
                    'ISBN-13 must be 13 digit, digit count is: %count%',
                    null,
                    ['%count%' => 12],
                    'isbn'
                ),
            ],
        ];

        yield 'ISBN-13 single digit' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('0'),
            [
                new ValidationError(
                    'ISBN-13 must be 13 digit, digit count is: %count%',
                    null,
                    ['%count%' => 1],
                    'isbn'
                ),
            ],
        ];

        yield 'ISBN-13 wrong prefix' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('1239722514095'),
            [
                new ValidationError(
                    'ISBN-13 value must start with 978 or 979, got: %prefix%',
                    null,
                    ['%prefix%' => '123'],
                    'isbn'
                ),
            ],
        ];

        yield 'ISBN-13 non-numeric character' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('978972251409X'),
            [
                new ValidationError('All ISBN-13 characters need to be numeric', null, [], 'isbn'),
            ],
        ];

        yield 'ISBN-13 bad checksum' => [
            [
                'fieldSettings' => [
                    'isISBN13' => true,
                ],
            ],
            new ISBNValue('9789722514096'),
            [
                new ValidationError(
                    'Bad checksum, last digit of ISBN-13 should be %checkDigit%',
                    null,
                    ['%checkDigit%' => 5],
                    'isbn'
                ),
            ],
        ];
    }
}
