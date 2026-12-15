<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

final class TransportRequest
{
    /** @readonly */
    public string $method;
    /** @readonly */
    public string $url;
    /**
     * @var array<string, string>
     * @readonly
     */
    public array $headers;
    /** @readonly */
    public ?string $body;
    /** @readonly */
    public float $timeout;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout
    ) {
        $this->method = $method;
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeout = $timeout;
    }
}
