<?php

declare(strict_types=1);

namespace Datamoll\Provider;

final class DatamollPollResult
{
    public string $startedAt = "";
    public ?string $finishedAt = null;
    public int $cycles = 0;
    public int $pages = 0;
    public int $items = 0;
    public ?string $lastRequestId = null;
    public ?int $nextAfterId = null;
    public ?string $stoppedReason = null;
    public int $rateLimitRetries = 0;
    public int $rateLimitSleeps = 0;
    public float $rateLimitSleep = 0.0;
}
