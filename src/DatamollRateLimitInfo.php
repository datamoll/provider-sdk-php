<?php

declare(strict_types=1);

namespace Datamoll\Provider;

final class DatamollRateLimitInfo
{
    /** @readonly */
    public ?string $limit;
    /** @readonly */
    public ?string $remaining;
    /** @readonly */
    public ?string $reset;
    /** @readonly */
    public ?string $retryAfter;

    public function __construct(
        ?string $limit,
        ?string $remaining,
        ?string $reset,
        ?string $retryAfter
    ) {
        $this->limit = $limit;
        $this->remaining = $remaining;
        $this->reset = $reset;
        $this->retryAfter = $retryAfter;
    }
}
