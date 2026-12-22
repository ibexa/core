<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Validator;

use Ibexa\Contracts\Core\Repository\Values\Translation\Message;
use Ibexa\Core\Repository\Validator\EmptyRequiredFieldValidationErrorFactory;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Repository\Validator\EmptyRequiredFieldValidationErrorFactory
 */
final class EmptyRequiredFieldValidationErrorFactoryTest extends TestCase
{
    private const GENERIC_MESSAGE = "Value for required field definition 'name' with language '%s' is empty";
    private const NON_TRANSLATABLE_MESSAGE = "Value for required field definition 'name' is empty in the main language 'eng-US'. "
        . "The field is not translatable and the 'ger-DE' translation uses the main language value, so fill it in the main language.";

    /**
     * @dataProvider provideDataForTestCreate
     */
    public function testCreate(
        bool $isTranslatable,
        string $languageCode,
        ?string $mainLanguageCode,
        string $expectedMessage
    ): void {
        $error = EmptyRequiredFieldValidationErrorFactory::create(
            new FieldDefinition(['identifier' => 'name', 'isTranslatable' => $isTranslatable]),
            $languageCode,
            $mainLanguageCode
        );

        $message = $error->getTranslatableMessage();
        self::assertInstanceOf(Message::class, $message);
        self::assertSame($expectedMessage, (string)$message);
        self::assertSame('empty', $error->getTarget());
    }

    /**
     * @return iterable<string, array{bool, string, ?string, string}>
     */
    public static function provideDataForTestCreate(): iterable
    {
        yield 'translatable field in main language' => [
            true, 'eng-US', 'eng-US', sprintf(self::GENERIC_MESSAGE, 'eng-US'),
        ];
        yield 'translatable field in another translation' => [
            true, 'ger-DE', 'eng-US', sprintf(self::GENERIC_MESSAGE, 'ger-DE'),
        ];
        yield 'non-translatable field in main language' => [
            false, 'eng-US', 'eng-US', sprintf(self::GENERIC_MESSAGE, 'eng-US'),
        ];
        yield 'non-translatable field with unknown main language' => [
            false, 'ger-DE', null, sprintf(self::GENERIC_MESSAGE, 'ger-DE'),
        ];
        yield 'non-translatable field in another translation' => [
            false, 'ger-DE', 'eng-US', self::NON_TRANSLATABLE_MESSAGE,
        ];
    }
}
