<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;
use Exception;
use Ibexa\Contracts\Core\MaintenanceMode\MaintenanceWindow;
use InvalidArgumentException;

/**
 * Stored maintenance mode state: which targets, within which time window, and how the bypass secret is verified.
 *
 * @internal
 */
final class MaintenanceModeFlag
{
    /** @var string[]|null */
    private ?array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private ?string $secretHash;

    /**
     * @param string[]|null $targets SiteAccess and SiteAccess group names, null means all SiteAccesses
     *
     * @throws InvalidArgumentException when $targets is an empty list or "until" is not later than "from"
     */
    public function __construct(
        ?array $targets = null,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        ?string $secretHash = null
    ) {
        if ($targets === []) {
            throw new InvalidArgumentException('Maintenance mode targets cannot be an empty list; use null for all SiteAccesses.');
        }

        if ($from !== null && $until !== null && $until <= $from) {
            throw new InvalidArgumentException('The "until" date must be later than the "from" date.');
        }

        $this->targets = $targets !== null ? array_values(array_unique($targets)) : null;
        $this->from = $from;
        $this->until = $until;
        $this->secretHash = $secretHash;
    }

    /**
     * Reads the stored value. It is only ever written by toArray(), so anything else is rejected rather than guessed.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException when the data cannot be interpreted
     */
    public static function fromArray(array $data): self
    {
        // null, or no key at all, means all SiteAccesses.
        $targets = $data['targets'] ?? null;
        if ($targets !== null && (!is_array($targets) || $targets === [] || !self::areNames($targets))) {
            throw new InvalidArgumentException('Maintenance mode "targets" must be null or a non-empty list of names.');
        }

        $secretHash = $data['secret_hash'] ?? null;
        if ($secretHash !== null && !is_string($secretHash)) {
            throw new InvalidArgumentException('Maintenance mode "secret_hash" must be a string.');
        }

        return new self(
            $targets !== null ? array_values($targets) : null,
            self::parseDate($data['from'] ?? null, 'from'),
            self::parseDate($data['until'] ?? null, 'until'),
            $secretHash === '' ? null : $secretHash
        );
    }

    /**
     * @return array{targets: string[]|null, from: string|null, until: string|null, secret_hash: string|null}
     */
    public function toArray(): array
    {
        return [
            'targets' => $this->targets,
            'from' => $this->from !== null ? $this->from->format(DATE_ATOM) : null,
            'until' => $this->until !== null ? $this->until->format(DATE_ATOM) : null,
            'secret_hash' => $this->secretHash,
        ];
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    public function getTargets(): ?array
    {
        return $this->targets;
    }

    public function appliesToAll(): bool
    {
        return $this->targets === null;
    }

    public function getFrom(): ?DateTimeImmutable
    {
        return $this->from;
    }

    public function getUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }

    public function getSecretHash(): ?string
    {
        return $this->secretHash;
    }

    /**
     * @return MaintenanceModeState::ACTIVE|MaintenanceModeState::SCHEDULED|MaintenanceModeState::EXPIRED
     */
    public function getState(DateTimeImmutable $now): string
    {
        if ($this->from !== null && $now < $this->from) {
            return MaintenanceModeState::SCHEDULED;
        }

        if ($this->until !== null && $now >= $this->until) {
            return MaintenanceModeState::EXPIRED;
        }

        return MaintenanceModeState::ACTIVE;
    }

    /**
     * Whether both describe the same maintenance; the order of the targets does not matter.
     */
    public function equals(self $other): bool
    {
        return self::sortedTargets($this->targets) === self::sortedTargets($other->targets)
            && $this->from == $other->from
            && $this->until == $other->until
            && $this->secretHash === $other->secretHash;
    }

    /**
     * The public part of the flag, for listeners: everything but the secret hash.
     */
    public function toWindow(): MaintenanceWindow
    {
        return new MaintenanceWindow($this->targets, $this->from, $this->until);
    }

    /**
     * @param string[] $targets a non-empty list
     */
    public function withTargets(array $targets): self
    {
        return new self($targets, $this->from, $this->until, $this->secretHash);
    }

    /**
     * @param string[]|null $targets
     *
     * @return string[]|null
     */
    private static function sortedTargets(?array $targets): ?array
    {
        if ($targets !== null) {
            sort($targets);
        }

        return $targets;
    }

    /**
     * @param array<mixed> $targets
     */
    private static function areNames(array $targets): bool
    {
        foreach ($targets as $target) {
            if (!is_string($target) || trim($target) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Only absolute dates: a relative one ("tomorrow") would move with every request.
     *
     * @param mixed $value
     */
    private static function parseDate(
        $value,
        string $key
    ): ?DateTimeImmutable {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Maintenance mode "%s" must be a date string.', $key));
        }

        $parsed = date_parse($value);
        if (isset($parsed['relative'])) {
            throw new InvalidArgumentException(sprintf('Maintenance mode "%s" must be an absolute date: %s', $key, $value));
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception $e) {
            throw new InvalidArgumentException(sprintf('Maintenance mode "%s" is not a valid date: %s', $key, $value), 0, $e);
        }
    }
}
