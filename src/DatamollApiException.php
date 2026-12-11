<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use RuntimeException;
use Throwable;

final class DatamollApiException extends RuntimeException
{
    /** @readonly */
    public int $statusCode;
    /** @readonly */
    public string $apiCode;
    /** @readonly */
    public ?string $requestId;
    /** @readonly */
    public ?string $retryAfter;
    /**
     * @var mixed
     * @readonly
     */
    public $responseBody;
    /**
     * @var mixed
     * @readonly
     */
    public $details;

    /**
     * @param mixed $responseBody
     * @param mixed $details
     */
    public function __construct(
        int $statusCode,
        string $apiCode,
        string $message,
        ?string $requestId,
        ?string $retryAfter = null,
        $responseBody = null,
        $details = null,
        ?Throwable $previous = null
    ) {
        $this->statusCode = $statusCode;
        $this->apiCode = $apiCode;
        $this->requestId = $requestId;
        $this->retryAfter = $retryAfter;
        $this->responseBody = $responseBody;
        $this->details = $details;
        parent::__construct($message, 0, $previous);
    }

    public function status(): int
    {
        return $this->statusCode;
    }

    public function isRetryable(): bool
    {
        return DatamollErrorHelper::isRetryable($this);
    }
}
