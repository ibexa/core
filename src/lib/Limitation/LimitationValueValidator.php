<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Limitation;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation;
use Ibexa\Core\Base\Exceptions\InvalidArgumentType;
use Ibexa\Core\FieldType\ValidationError;

/**
 * @internal
 */
final class LimitationValueValidator
{
    private const VALUE_PARAMETER = '%value%';
    private const KEY_PARAMETER = '%key%';

    /**
     * @throws InvalidArgumentType
     */
    public function acceptIntOrStringValues(Limitation $limitationValue): void
    {
        foreach ($limitationValue->limitationValues as $key => $value) {
            if (!is_string($value) && !is_int($value)) {
                throw $this->createInvalidValueTypeException($key, 'int|string', $value);
            }
        }
    }

    /**
     * @throws InvalidArgumentType
     */
    public function acceptIntValues(Limitation $limitationValue): void
    {
        foreach ($limitationValue->limitationValues as $key => $value) {
            if (is_string($value) && ctype_digit($value)) {
                $limitationValue->limitationValues[$key] = (int)$value;
            } elseif (!is_int($value)) {
                throw $this->createInvalidValueTypeException($key, 'int', $value);
            }
        }
    }

    /**
     * @throws InvalidArgumentType
     */
    public function acceptUserGroupValues(Limitation $limitationValue): void
    {
        foreach ($limitationValue->limitationValues as $key => $value) {
            if ($value === true) {
                $limitationValue->limitationValues[$key] = 1;
            }
        }

        $this->acceptIntValues($limitationValue);
    }

    /**
     * @param callable(mixed): mixed $loadValue throws {@see NotFoundException} when the value does not exist
     *
     * @return list<ValidationError>
     */
    public function validateValuesExist(
        Limitation $limitationValue,
        callable $loadValue
    ): array {
        $validationErrors = [];
        foreach ($limitationValue->limitationValues as $key => $value) {
            try {
                $loadValue($value);
            } catch (NotFoundException $e) {
                $validationErrors[] = $this->createValueNotFoundError($key, $value);
            }
        }

        return $validationErrors;
    }

    /**
     * @param int|string $key
     * @param mixed $value
     */
    public function createValueNotFoundError(
        $key,
        $value
    ): ValidationError {
        return new ValidationError(
            "limitationValues[%key%] => '%value%' does not exist in the backend",
            null,
            [
                self::VALUE_PARAMETER => $value,
                self::KEY_PARAMETER => $key,
            ]
        );
    }

    /**
     * @return list<ValidationError>
     */
    public function validateOwnerValues(Limitation $limitationValue): array
    {
        $validationErrors = [];
        foreach ($limitationValue->limitationValues as $key => $value) {
            if ($value !== 1 && $value !== 2) {
                $validationErrors[] = new ValidationError(
                    "limitationValues[%key%] => '%value%' must be either 1 (owner) or 2 (session)",
                    null,
                    [
                        self::VALUE_PARAMETER => $value,
                        self::KEY_PARAMETER => $key,
                    ]
                );
            }
        }

        return $validationErrors;
    }

    /**
     * @return list<ValidationError>
     */
    public function validateUserGroupValues(Limitation $limitationValue): array
    {
        $validationErrors = [];
        foreach ($limitationValue->limitationValues as $key => $value) {
            if ($value !== 1) {
                $validationErrors[] = new ValidationError(
                    "limitationValues[%key%] => '%value%' must be 1 (owner)",
                    null,
                    [
                        self::VALUE_PARAMETER => $value,
                        self::KEY_PARAMETER => $key,
                    ]
                );
            }
        }

        return $validationErrors;
    }

    /**
     * @param int|string $key
     * @param mixed $value
     */
    private function createInvalidValueTypeException(
        $key,
        string $expectedType,
        $value
    ): InvalidArgumentType {
        return new InvalidArgumentType("\$limitationValue->limitationValues[{$key}]", $expectedType, $value);
    }
}
