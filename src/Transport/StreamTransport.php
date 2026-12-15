<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

use Datamoll\Provider\Internal\ResponseContentDecoder;

final class StreamTransport implements TransportInterface
{
    public function send(TransportRequest $request): TransportResponse
    {
        $headers = [];
        foreach ($request->headers as $name => $value) {
            self::assertSafeHeader($name, $value);
            $headers[] = $name . ": " . $value;
        }

        $context = stream_context_create([
            "http" => [
                "method" => $request->method,
                "header" => implode("\r\n", $headers),
                "content" => $request->body ?? "",
                "timeout" => $request->timeout,
                "ignore_errors" => true,
            ],
        ]);

        $http_response_header = [];
        $body = @file_get_contents($request->url, false, $context);
        $responseHeaders = isset($http_response_header) && is_array($http_response_header)
            ? $http_response_header
            : [];
        $statusCode = self::parseStatusCode($responseHeaders);

        if ($body === false && $statusCode === 0) {
            $error = error_get_last();
            $message = is_array($error) && isset($error["message"])
                ? (string) $error["message"]
                : "Datamoll stream request failed";

            throw new TransportException(
                $message,
                strpos(strtolower($message), "timed out") !== false ? TransportException::KIND_TIMEOUT : TransportException::KIND_NETWORK
            );
        }

        return ResponseContentDecoder::decode(
            new TransportResponse($statusCode, self::parseHeaders($responseHeaders), $body === false ? "" : $body),
            $request->headers["X-Request-ID"] ?? null
        );
    }

    /**
     * @param list<string> $headers
     */
    private static function parseStatusCode(array $headers): int
    {
        foreach ($headers as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    /**
     * @param list<string> $rawHeaders
     * @return array<string, string>
     */
    private static function parseHeaders(array $rawHeaders): array
    {
        $headers = [];
        foreach ($rawHeaders as $line) {
            if ($line === "" || strpos(strtolower($line), "http/") === 0) {
                continue;
            }

            $parts = explode(":", $line, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $headers[trim($parts[0])] = trim($parts[1]);
        }

        return $headers;
    }

    private static function assertSafeHeader(string $name, string $value): void
    {
        if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name)) {
            throw new TransportException("Invalid HTTP header name: " . $name);
        }

        if (strpos($value, "\r") !== false || strpos($value, "\n") !== false) {
            throw new TransportException("Invalid HTTP header value for " . $name);
        }
    }
}
