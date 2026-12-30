<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\ClockInterface;
use Ibexa\Core\MaintenanceMode\Validator\ValidMaintenanceWindowValidator;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Validator\ContainerConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A real Symfony validator reading the static metadata of the maintenance mode classes, as the framework does.
 */
trait ValidatorFactoryTrait
{
    private static function createValidator(ClockInterface $clock): ValidatorInterface
    {
        $validators = new Container();
        $validators->set(ValidMaintenanceWindowValidator::class, new ValidMaintenanceWindowValidator($clock));

        return Validation::createValidatorBuilder()
            ->addMethodMapping('loadValidatorMetadata')
            ->setConstraintValidatorFactory(new ContainerConstraintValidatorFactory($validators))
            ->getValidator();
    }
}
