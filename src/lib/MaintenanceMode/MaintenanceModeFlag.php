<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;

/**
 * Stored maintenance mode state: which targets, within which time window, and how the bypass secret is verified.
 *
 * @internal
 */
final class MaintenanceModeFlag
{
    public const SOURCE_FILE = 'file';
    public const SOURCE_SETTING = 'setting';

    public const STATE_ACTIVE = 'active';
    public const STATE_SCHEDULED = 'scheduled';
    public const STATE_EXPIRED = 'expired';

    private const ALL_TARGETS = '*';

    /** @var string[] */
    private array $targets;

    private ?DateTimeImmutable $from;

    private ?DateTimeImmutable $until;

    private ?string $secretHash;

    private string $source;

    /**
     * @param string[] $targets SiteAccess and SiteAccess group names, an empty array means all SiteAccesses
     */
    public function __construct(
        array $targets = [],
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        ?string $secretHash = null,
        string $source = self::SOURCE_SETTING
    ) {
        $this->targets = array_values(array_unique($targets));
        $this->from = $from;
        $this->until = $until;
        $this->secretHash = $secretHash;
        $this->source = $source;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException when the data cannot be interpreted
     */
    public static function fromArray(
        array $data,
        string $source
    ): self {
        $targets = $data['targets'] ?? self::ALL_TARGETS;
        if ($targets === self::ALL_TARGETS) {
            $targets = [];
        } elseif (!is_array($targets)) {
            throw new InvalidArgumentException('Maintenance mode "targets" must be "*" or a list of names.');
        }

        $secretHash = $data['secret_hash'] ?? null;
        if ($secretHash !== null && !is_string($secretHash)) {
            throw new InvalidArgumentException('Maintenance mode "secret_hash" must be a string.');
        }

        return new self(
            array_map('strval', $targets),
            self::parseDate($data['from'] ?? null, 'from'),
            self::parseDate($data['until'] ?? null, 'until'),
            $secretHash === '' ? null : $secretHash,
            $source
        );
    }

    /**
     * An empty lock file means: all SiteAccesses, no time window, no bypass secret.
     *
     * @throws InvalidArgumentException when the content is not empty and not valid JSON
     */
    public static function fromLockFileContents(string $contents): self
    {
        if (trim($contents) === '') {
            return new self([], null, null, null, self::SOURCE_FILE);
        }

        $data = json_decode($contents, true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('Maintenance lock file does not contain a valid JSON object.');
        }

        return self::fromArray($data, self::SOURCE_FILE);
    }

    /**
     * @return array{targets: string[]|string, from: string|null, until: string|null, secret_hash: string|null}
     */
    public function toArray(): array
    {
        return [
            'targets' => $this->targets === [] ? self::ALL_TARGETS : $this->targets,
            'from' => $this->from !== null ? $this->from->format(DATE_ATOM) : null,
            'until' => $this->until !== null ? $this->until->format(DATE_ATOM) : null,
            'secret_hash' => $this->secretHash,
        ];
    }

    /**
     * @return string[] an empty array means all SiteAccesses
     */
    public function getTargets(): array
    {
        return $this->targets;
    }

    public function appliesToAll(): bool
    {
        return $this->targets === [];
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

    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * @return self::STATE_*
     */
    public function getState(DateTimeImmutable $now): string
    {
        if ($this->from !== null && $now < $this->from) {
            return self::STATE_SCHEDULED;
        }

        if ($this->until !== null && $now >= $this->until) {
            return self::STATE_EXPIRED;
        }

        return self::STATE_ACTIVE;
    }

    /**
     * @param string[] $targets
     */
    public function withTargets(array $targets): self
    {
        return new self($targets, $this->from, $this->until, $this->secretHash, $this->source);
    }

    /**
     * @param mixed $value
     */
    private static function parseDate(
        $value,
        string $key
    ): ?DateTimeImmutable {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Maintenance mode "%s" must be a date string.', $key));
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception $e) {
            throw new InvalidArgumentException(sprintf('Maintenance mode "%s" is not a valid date: %s', $key, $value), 0, $e);
        }
    }
}
