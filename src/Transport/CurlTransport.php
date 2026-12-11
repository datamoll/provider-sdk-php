<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

use Datamoll\Provider\Internal\ResponseContentDecoder;

final class CurlTransport implements TransportInterface
{
    public function send(TransportRequest $request): TransportResponse
    {
        if (!extension_loaded("curl")) {
            throw new TransportException("PHP curl extension is not loaded");
        }

        $handle = curl_init($request->url);
        if ($handle === false) {
            throw new TransportException("Failed to initialize curl");
        }

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            self::assertSafeHeader($name, $value);
            $headerLines[] = $name . ": " . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($request->timeout * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round(min($request->timeout, 10.0) * 1000)),
        ]);

        if ($request->body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }

        $raw = curl_exec($handle);
        if ($raw === false) {
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            self::close($handle);

            throw new TransportException(
                $error !== "" ? $error : "Datamoll curl request failed",
                $errno === 28 ? TransportException::KIND_TIMEOUT : TransportException::KIND_NETWORK,
            );
        }

        $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        self::close($handle);

        $rawHeaders = substr((string) $raw, 0, $headerSize);
        $body = substr((string) $raw, $headerSize);

        return ResponseContentDecoder::decode(
            new TransportResponse($statusCode, self::parseHeaders($rawHeaders), $body),
            $request->headers["X-Request-ID"] ?? null
        );
    }

    /**
     * @return array<string, string>
     */
    private static function parseHeaders(string $rawHeaders): array
    {
        $headers = [];
        foreach (preg_split("/\r?\n/", trim($rawHeaders)) ?: [] as $line) {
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

    /**
     * @param resource|\CurlHandle $handle
     */
    private static function close($handle): void
    {
        // curl handles are objects freed automatically since PHP 8.0, and
        // curl_close() is deprecated since PHP 8.5.
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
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
