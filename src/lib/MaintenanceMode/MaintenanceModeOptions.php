<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Core\MaintenanceMode\Validator\ValidMaintenanceWindow;
use InvalidArgumentException;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * Input for enabling maintenance mode. Its rules are checked with the Symfony validator, see loadValidatorMetadata().
 *
 * @internal
 */
final class MaintenanceModeOptions
{
    public const MIN_SECRET_LENGTH = 16;

    /** @var string[]|null */
    private ?array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private ?string $secret;

    private bool $purge;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all SiteAccesses
     *
     * @throws InvalidArgumentException when $targets is an empty list
     */
    public function __construct(
        ?array $targets = null,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        ?string $secret = null,
        bool $purge = false
    ) {
        if ($targets === []) {
            throw new InvalidArgumentException('Maintenance mode targets cannot be an empty list; use null for all SiteAccesses.');
        }

        $this->targets = $targets;
        $this->from = $from;
        $this->until = $until;
        $this->secret = $secret;
        $this->purge = $purge;
    }

    /**
     * Read by the Symfony validator: PHP 7.4 has no attributes.
     */
    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addConstraint(new ValidMaintenanceWindow());

        $metadata->addPropertyConstraint('secret', new Length([
            'min' => self::MIN_SECRET_LENGTH,
            'minMessage' => 'The bypass secret must be at least {{ limit }} characters long.',
        ]));
        // The bypass header carries a comma-separated list and trims the values, so neither can be part of a secret.
        $metadata->addPropertyConstraint('secret', new Regex([
            'pattern' => '/\A[^\s,](?:[^,]*[^\s,])?\z/s',
            'message' => 'The bypass secret cannot contain commas or start or end with whitespace.',
        ]));
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    public function getTargets(): ?array
    {
        return $this->targets;
    }

    public function getFrom(): ?DateTimeImmutable
    {
        return $this->from;
    }

    public function getUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }

    public function getSecret(): ?string
    {
        return $this->secret;
    }

    public function shouldPurge(): bool
    {
        return $this->purge;
    }
}
