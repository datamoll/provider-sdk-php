<?php

declare(strict_types=1);

namespace Datamoll\Provider;

/**
 * @template TData
 */
final class DatamollApiResponse
{
    /**
     * @var TData
     * @readonly
     */
    public $data;
    /** @readonly */
    public int $statusCode;
    /** @readonly */
    public ?string $requestId;
    /** @readonly */
    public DatamollRateLimitInfo $rateLimit;

    /**
     * @param TData $data
     */
    public function __construct(
        $data,
        int $statusCode,
        ?string $requestId,
        DatamollRateLimitInfo $rateLimit
    ) {
        $this->data = $data;
        $this->statusCode = $statusCode;
        $this->requestId = $requestId;
        $this->rateLimit = $rateLimit;
    }

    public function status(): int
    {
        return $this->statusCode;
    }
}
