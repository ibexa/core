<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MaintenanceMode\Response;

use DateTimeImmutable;

/**
 * @internal
 */
final class ResponseParameters
{
    private int $statusCode;

    private int $retryAfter;

    private ?DateTimeImmutable $until;

    private string $siteAccessName;

    private string $template;

    public function __construct(
        int $statusCode,
        int $retryAfter,
        ?DateTimeImmutable $until,
        string $siteAccessName,
        string $template
    ) {
        $this->statusCode = $statusCode;
        $this->retryAfter = $retryAfter;
        $this->until = $until;
        $this->siteAccessName = $siteAccessName;
        $this->template = $template;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Seconds after which clients should retry.
     */
    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    public function getUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }

    public function getSiteAccessName(): string
    {
        return $this->siteAccessName;
    }

    public function getTemplate(): string
    {
        return $this->template;
    }
}
