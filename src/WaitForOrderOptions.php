<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\ConstructorArguments;

final class WaitForOrderOptions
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
    public float $totalTimeout;
    /** @readonly */
    public float $interval;
    /** @readonly */
    public ?int $maxAttempts;
    /**
     * @var callable(array<string, mixed>): bool|null
     * @readonly
     */
    public $isReady;
    /**
     * @var callable(float): void|null
     * @readonly
     */
    public $sleep;

    /**
     * @param array<string, string>|null $headers
     * @param callable(array<string, mixed>): bool|null $isReady
     * @param callable(float): void|null $sleep
     */
    public function __construct(
        ?string $idempotencyKey = null,
        ?string $requestId = null,
        ?float $timeout = null,
        ?array $headers = null,
        float $totalTimeout = 60.0,
        float $interval = 3.0,
        ?int $maxAttempts = null,
        $isReady = null,
        $sleep = null
    ) {
        $this->idempotencyKey = $idempotencyKey;
        $this->requestId = $requestId;
        $this->timeout = $timeout;
        $this->headers = $headers;
        $this->totalTimeout = $totalTimeout;
        $this->interval = $interval;
        $this->maxAttempts = $maxAttempts;
        $this->isReady = $isReady;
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

    public function toRequestOptions(): RequestOptions
    {
        return new RequestOptions($this->idempotencyKey, $this->requestId, $this->timeout, $this->headers);
    }
}
