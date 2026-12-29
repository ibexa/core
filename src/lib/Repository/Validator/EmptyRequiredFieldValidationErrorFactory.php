<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Repository\Validator;

use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\FieldType\ValidationError;

/**
 * Builds the validation error for a required field with an empty value.
 *
 * A non-translatable field takes its value from the main language, so it cannot be filled
 * while editing another translation. In that case the error explains that the field has to be
 * filled in the main language first.
 *
 * @internal
 */
final class EmptyRequiredFieldValidationErrorFactory
{
    private const EMPTY_FIELD_MESSAGE = "Value for required field definition '%identifier%' with language '%languageCode%' is empty";

    // If you want to change this message, please remember to change it also in Content Forms in lib/Validator/Constraints/FieldValueValidatorMessages class
    private const EMPTY_NON_TRANSLATABLE_FIELD_MESSAGE = "Value for required field definition '%identifier%' is empty in the main language '%mainLanguageCode%'. The field is not translatable and the '%languageCode%' translation uses the main language value, so fill it in the main language.";

    public static function create(
        FieldDefinition $fieldDefinition,
        string $languageCode,
        ?string $mainLanguageCode = null
    ): ValidationError {
        if (self::isFilledInMainLanguageOnly($fieldDefinition, $languageCode, $mainLanguageCode)) {
            return new ValidationError(
                self::EMPTY_NON_TRANSLATABLE_FIELD_MESSAGE,
                null,
                [
                    '%identifier%' => $fieldDefinition->getIdentifier(),
                    '%languageCode%' => $languageCode,
                    '%mainLanguageCode%' => $mainLanguageCode,
                ],
                'empty'
            );
        }

        return new ValidationError(
            self::EMPTY_FIELD_MESSAGE,
            null,
            ['%identifier%' => $fieldDefinition->getIdentifier(), '%languageCode%' => $languageCode],
            'empty'
        );
    }

    private static function isFilledInMainLanguageOnly(
        FieldDefinition $fieldDefinition,
        string $languageCode,
        ?string $mainLanguageCode
    ): bool {
        return $mainLanguageCode !== null
            && $languageCode !== $mainLanguageCode
            && !$fieldDefinition->isTranslatable();
    }
}
