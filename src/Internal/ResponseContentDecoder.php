<?php

declare(strict_types=1);

namespace Datamoll\Provider\Internal;

use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\Transport\TransportResponse;

/** Decodes raw HTTP bodies from the two bundled transports exactly once. */
final class ResponseContentDecoder
{
    public static function decode(TransportResponse $response, ?string $requestId = null): TransportResponse
    {
        $encoding = strtolower(trim($response->header("content-encoding") ?? ""));
        if ($encoding === "" || $encoding === "identity" || $response->body === "") {
            return $response;
        }

        $body = $response->body;
        // Content codings are removed in the reverse order in which applied.
        foreach (array_reverse(explode(",", $encoding)) as $coding) {
            $coding = trim($coding);
            if ($coding === "identity") {
                continue;
            }

            $decoded = false;
            if (($coding === "gzip" || $coding === "x-gzip") && function_exists("gzdecode")) {
                $decoded = @gzdecode($body);
            } elseif ($coding === "deflate" && function_exists("gzuncompress")) {
                $decoded = @gzuncompress($body);
                // Some HTTP servers send raw DEFLATE rather than its zlib wrapper.
                if ($decoded === false) {
                    $decoded = @gzinflate($body);
                }
            }

            if ($decoded === false) {
                throw new DatamollApiException(
                    $response->statusCode,
                    "invalid_response",
                    "Datamoll API returned an unsupported or invalid compressed response",
                    $response->header("x-request-id") ?? $requestId,
                    $response->header("retry-after"),
                    null,
                    ["content_encoding" => $encoding]
                );
            }
            $body = $decoded;
        }

        $headers = [];
        foreach ($response->headers as $name => $value) {
            if (!in_array(strtolower($name), ["content-encoding", "content-length"], true)) {
                $headers[$name] = $value;
            }
        }
        $headers["Content-Length"] = (string) strlen($body);

        return new TransportResponse($response->statusCode, $headers, $body);
    }
}
