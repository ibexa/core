<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Validator;

use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Symfony\Component\Validator\Constraint;

/**
 * The time window of {@see MaintenanceModeOptions}: "until" after "from" and in the future,
 * and no cache purge before maintenance starts.
 *
 * @internal
 */
final class ValidMaintenanceWindow extends Constraint
{
    public string $untilBeforeFromMessage = 'The "until" date must be later than the "from" date.';

    public string $untilInThePastMessage = 'The "until" date must be in the future.';

    public string $purgeBeforeStartMessage = 'Purging the HTTP cache cannot be combined with a future "from" date: '
        . 'the cache would be purged before maintenance starts.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
