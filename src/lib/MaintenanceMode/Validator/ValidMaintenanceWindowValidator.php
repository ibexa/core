<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Validator;

use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * @internal
 */
final class ValidMaintenanceWindowValidator extends ConstraintValidator
{
    private ClockInterface $clock;

    public function __construct(ClockInterface $clock)
    {
        $this->clock = $clock;
    }

    /**
     * @param mixed $value
     */
    public function validate(
        $value,
        Constraint $constraint
    ): void {
        if (!$constraint instanceof ValidMaintenanceWindow) {
            throw new UnexpectedTypeException($constraint, ValidMaintenanceWindow::class);
        }

        if (!$value instanceof MaintenanceModeOptions) {
            throw new UnexpectedValueException($value, MaintenanceModeOptions::class);
        }

        $from = $value->getFrom();
        $until = $value->getUntil();
        $now = $this->clock->now();

        if ($from !== null && $until !== null && $until <= $from) {
            $this->context->buildViolation($constraint->untilBeforeFromMessage)->atPath('until')->addViolation();
        }

        if ($until !== null && $until <= $now) {
            $this->context->buildViolation($constraint->untilInThePastMessage)->atPath('until')->addViolation();
        }

        if ($value->shouldPurge() && $from !== null && $from > $now) {
            $this->context->buildViolation($constraint->purgeBeforeStartMessage)->atPath('purge')->addViolation();
        }
    }
}
