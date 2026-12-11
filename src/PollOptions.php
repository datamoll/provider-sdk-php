<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\ConstructorArguments;

final class PollOptions
{
    /** @readonly */
    public ?string $idempotencyKey;
    /** @readonly */
    public ?string $requestId;
    /** @readonly */
    public ?float $timeout;
    /**
     * @var array<string, string>|null
     * @readonly
     */
    public ?array $headers;
    /** @readonly */
    public int $maxCycles;
    /** @readonly */
    public int $maxPagesPerCycle;
    /** @readonly */
    public float $interval;
    /**
     * @var callable(float): void|null
     * @readonly
     */
    public $sleep;
    /**
     * @var callable(DatamollApiResponse): void|null
     * @readonly
     */
    public $onPage;
    /**
     * @var callable(mixed, DatamollApiResponse): void|null
     * @readonly
     */
    public $onItem;
    /** @readonly */
    public bool $respectRateLimit;
    /** @readonly */
    public int $maxRateLimitRetries;
    /** @readonly */
    public float $maxRateLimitSleep;
    /** @readonly */
    public int $rateLimitMinRemaining;
    /**
     * @var callable(DatamollPollResult, DatamollApiResponse): void|null
     * @readonly
     */
    public $onCheckpoint;
    /**
     * @var callable(array{reason:string,delay:float,attempt:int,request_id:string|null,rate_limit:DatamollRateLimitInfo|null,error:mixed}): void|null
     * @readonly
     */
    public $onRateLimit;

    /**
     * @param array<string, string>|null $headers
     * @param callable(float): void|null $sleep
     * @param callable(DatamollApiResponse): void|null $onPage
     * @param callable(mixed, DatamollApiResponse): void|null $onItem
     * @param callable(DatamollPollResult, DatamollApiResponse): void|null $onCheckpoint
     * @param callable(array{reason:string,delay:float,attempt:int,request_id:string|null,rate_limit:DatamollRateLimitInfo|null,error:mixed}): void|null $onRateLimit
     */
    public function __construct(
        ?string $idempotencyKey = null,
        ?string $requestId = null,
        ?float $timeout = null,
        ?array $headers = null,
        int $maxCycles = 1,
        int $maxPagesPerCycle = 1000,
        float $interval = 0.0,
        $sleep = null,
        $onPage = null,
        $onItem = null,
        bool $respectRateLimit = true,
        int $maxRateLimitRetries = 3,
        float $maxRateLimitSleep = 60.0,
        int $rateLimitMinRemaining = 0,
        $onCheckpoint = null,
        $onRateLimit = null
    ) {
        $this->idempotencyKey = $idempotencyKey;
        $this->requestId = $requestId;
        $this->timeout = $timeout;
        $this->headers = $headers;
        $this->maxCycles = $maxCycles;
        $this->maxPagesPerCycle = $maxPagesPerCycle;
        $this->interval = $interval;
        $this->sleep = $sleep;
        $this->onPage = $onPage;
        $this->onItem = $onItem;
        $this->respectRateLimit = $respectRateLimit;
        $this->maxRateLimitRetries = $maxRateLimitRetries;
        $this->maxRateLimitSleep = $maxRateLimitSleep;
        $this->rateLimitMinRemaining = $rateLimitMinRemaining;
        $this->onCheckpoint = $onCheckpoint;
        $this->onRateLimit = $onRateLimit;
    }

    /**
     * PHP 7.4-friendly alternative to named arguments: keys are the
     * constructor parameter names, omitted keys keep their defaults.
     *
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        return new self(...ConstructorArguments::fromArray(self::class, $options));
    }

    public function toRequestOptions(): RequestOptions
    {
        return new RequestOptions($this->idempotencyKey, $this->requestId, $this->timeout, $this->headers);
    }
}
