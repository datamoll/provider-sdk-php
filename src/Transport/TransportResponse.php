<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

final class TransportResponse
{
    /** @readonly */
    public int $statusCode;
    /**
     * @var array<string, string>
     * @readonly
     */
    public array $headers;
    /** @readonly */
    public string $body;

    /**
     * @var array<string, string>
     */
    private array $normalizedHeaders;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        int $statusCode,
        array $headers,
        string $body
    ) {
        $this->statusCode = $statusCode;
        $this->headers = $headers;
        $this->body = $body;

        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }
        $this->normalizedHeaders = $normalized;
    }

    public function header(string $name): ?string
    {
        return $this->normalizedHeaders[strtolower($name)] ?? null;
    }
}
