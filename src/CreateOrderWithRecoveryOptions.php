<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\ConstructorArguments;

final class CreateOrderWithRecoveryOptions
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
    public int $maxAttempts;
    /** @readonly */
    public float $retryDelay;
    /** @readonly */
    public float $lookupDelay;
    /** @readonly */
    public bool $lookupAfterFailure;
    /** @readonly */
    public float $processingTimeout;
    /** @readonly */
    public float $processingInterval;
    /** @readonly */
    public ?int $processingMaxAttempts;
    /**
     * @var callable(float): void|null
     * @readonly
     */
    public $sleep;

    /**
     * @param array<string, string>|null $headers
     * @param callable(float): void|null $sleep
     */
    public function __construct(
        ?string $idempotencyKey = null,
        ?string $requestId = null,
        ?float $timeout = null,
        ?array $headers = null,
        int $maxAttempts = 2,
        float $retryDelay = 0.5,
        float $lookupDelay = 0.0,
        bool $lookupAfterFailure = true,
        float $processingTimeout = 60.0,
        float $processingInterval = 3.0,
        ?int $processingMaxAttempts = null,
        $sleep = null
    ) {
        $this->idempotencyKey = $idempotencyKey;
        $this->requestId = $requestId;
        $this->timeout = $timeout;
        $this->headers = $headers;
        $this->maxAttempts = $maxAttempts;
        $this->retryDelay = $retryDelay;
        $this->lookupDelay = $lookupDelay;
        $this->lookupAfterFailure = $lookupAfterFailure;
        $this->processingTimeout = $processingTimeout;
        $this->processingInterval = $processingInterval;
        $this->processingMaxAttempts = $processingMaxAttempts;
        $this->sleep = $sleep;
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

    public function toRequestOptions(?string $idempotencyKey = null): RequestOptions
    {
        return new RequestOptions(
            $idempotencyKey ?? $this->idempotencyKey,
            $this->requestId,
            $this->timeout,
            $this->headers
        );
    }
}
