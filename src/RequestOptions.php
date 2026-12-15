<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\ConstructorArguments;

final class RequestOptions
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

    /**
     * @param array<string, string>|null $headers
     */
    public function __construct(
        ?string $idempotencyKey = null,
        ?string $requestId = null,
        ?float $timeout = null,
        ?array $headers = null
    ) {
        $this->idempotencyKey = $idempotencyKey;
        $this->requestId = $requestId;
        $this->timeout = $timeout;
        $this->headers = $headers;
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
}
