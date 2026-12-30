<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode;

use DateTimeImmutable;
use Ibexa\Contracts\Core\MaintenanceMode\Event\MaintenanceModeChangedEvent;
use Ibexa\Core\MaintenanceMode\Storage\StorageInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * @internal
 */
final class MaintenanceModeService implements MaintenanceModeServiceInterface
{
    public const MIN_SECRET_LENGTH = 16;

    private StorageInterface $storage;

    private TargetResolver $targetResolver;

    private BypassTokenManager $bypassTokenManager;

    private ClockInterface $clock;

    private EventDispatcherInterface $eventDispatcher;

    private LoggerInterface $logger;

    public function __construct(
        StorageInterface $storage,
        TargetResolver $targetResolver,
        BypassTokenManager $bypassTokenManager,
        ClockInterface $clock,
        EventDispatcherInterface $eventDispatcher,
        LoggerInterface $logger
    ) {
        $this->storage = $storage;
        $this->targetResolver = $targetResolver;
        $this->bypassTokenManager = $bypassTokenManager;
        $this->clock = $clock;
        $this->eventDispatcher = $eventDispatcher;
        $this->logger = $logger;
    }

    public function enable(MaintenanceModeOptions $options): ?MaintenanceModeFlag
    {
        $this->targetResolver->validate($options->getTargets());

        $from = $options->getFrom();
        $until = $options->getUntil();
        self::assertValidWindow($from, $until, $options->shouldPurge(), $this->clock->now());

        $secret = $options->getSecret();
        if ($secret !== null) {
            self::assertValidSecret($secret);
        }

        $flag = new MaintenanceModeFlag(
            $options->getTargets(),
            $from,
            $until,
            $secret !== null ? $this->bypassTokenManager->hashToken($secret) : null
        );

        // Whatever was there is overwritten anyway.
        $replaced = $this->readIgnoringFailures();

        $this->storage->write($flag);

        $this->dispatchChanged($replaced, $flag, $options->shouldPurge());

        return $replaced;
    }

    /**
     * Also used by the command before it starts a process per repository, so an invalid window fails once, up front.
     *
     * @throws InvalidArgumentException when the window is invalid
     */
    public static function assertValidWindow(
        ?DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        bool $purge,
        DateTimeImmutable $now
    ): void {
        if ($from !== null && $until !== null && $until <= $from) {
            throw new InvalidArgumentException('The "until" date must be later than the "from" date.');
        }

        if ($until !== null && $until <= $now) {
            throw new InvalidArgumentException('The "until" date must be in the future.');
        }

        if ($purge && $from !== null && $from > $now) {
            throw new InvalidArgumentException(
                'Purging the HTTP cache cannot be combined with a future "from" date: '
                . 'the cache would be purged before maintenance starts.'
            );
        }
    }

    /**
     * @throws InvalidArgumentException when the secret is too short, or has a comma or surrounding whitespace, which
     *                                  the bypass header could not carry
     */
    public static function assertValidSecret(string $secret): void
    {
        if (strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('The bypass secret must be at least %d characters long.', self::MIN_SECRET_LENGTH)
            );
        }

        if (trim($secret) !== $secret || strpos($secret, ',') !== false) {
            throw new InvalidArgumentException('The bypass secret cannot contain commas or start or end with whitespace.');
        }
    }

    public function disable(?array $targets = null): bool
    {
        if ($targets === []) {
            throw new InvalidArgumentException('Targets cannot be an empty list; use null for all SiteAccesses.');
        }

        $this->targetResolver->validate($targets);

        return $targets === null ? $this->disableAll() : $this->disableTargets($targets);
    }

    public function getStatus(): MaintenanceModeStatus
    {
        try {
            $flag = $this->storage->read();
        } catch (Throwable $e) {
            // Fails open: the Setting is unreadable when the database is down, and then the site cannot work anyway.
            $this->logger->warning(
                sprintf('Unable to read the maintenance mode state, treating it as disabled: %s', $e->getMessage()),
                ['exception' => $e]
            );

            return new MaintenanceModeStatus(null, MaintenanceModeState::UNREADABLE, $e->getMessage());
        }

        if ($flag === null) {
            return new MaintenanceModeStatus(null, MaintenanceModeState::INACTIVE);
        }

        return new MaintenanceModeStatus($flag, $flag->getState($this->clock->now()));
    }

    public function findActiveFlag(SiteAccess $siteAccess): ?MaintenanceModeFlag
    {
        $status = $this->getStatus();
        $flag = $status->getFlag();
        if ($flag === null || !$status->isActive()) {
            return null;
        }

        return $this->targetResolver->matches($flag->getTargets(), $siteAccess) ? $flag : null;
    }

    /**
     * A value that cannot be read is removed too: it is read only for the event.
     */
    private function disableAll(): bool
    {
        $previous = $this->readIgnoringFailures();

        if (!$this->storage->delete()) {
            return false;
        }

        $this->dispatchChanged($previous, null, false);

        return true;
    }

    /**
     * @param string[] $targets
     */
    private function disableTargets(array $targets): bool
    {
        try {
            $flag = $this->storage->read();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Unable to read the stored maintenance state, so it cannot be narrowed to some targets. '
                . 'Disable it entirely (without targets) instead. ' . $e->getMessage(),
                0,
                $e
            );
        }

        if ($flag === null) {
            return false;
        }

        // Only the SiteAccesses of this repository: the flag is read by them alone.
        $covered = array_values(array_intersect(
            $this->targetResolver->expand($flag->getTargets()),
            $this->targetResolver->getSiteAccessNamesOfCurrentRepository()
        ));
        $remaining = array_values(array_diff($covered, $this->targetResolver->expand($targets)));

        if (count($remaining) === count($covered)) {
            return false;
        }

        if ($remaining === []) {
            $narrowed = null;
            $this->storage->delete();
        } else {
            $narrowed = $flag->withTargets($remaining);
            $this->storage->write($narrowed);
        }

        $this->dispatchChanged($flag, $narrowed, false);

        return true;
    }

    private function readIgnoringFailures(): ?MaintenanceModeFlag
    {
        try {
            return $this->storage->read();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function dispatchChanged(
        ?MaintenanceModeFlag $previous,
        ?MaintenanceModeFlag $current,
        bool $purge
    ): void {
        $this->eventDispatcher->dispatch(new MaintenanceModeChangedEvent(
            $previous !== null ? $previous->toWindow() : null,
            $current !== null ? $current->toWindow() : null,
            $purge
        ));
    }
}
