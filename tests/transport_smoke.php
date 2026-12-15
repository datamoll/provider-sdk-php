<?php

declare(strict_types=1);

// Real-HTTP smoke test for both bundled transports against a local `php -S`
// server (tests/fixtures/provider_router.php). Keep this file PHP 7.4 compatible.
//
//   php tests/transport_smoke.php

use Datamoll\Provider\CreateOrderWithRecoveryOptions;
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollErrorHelper;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\RequestOptions;
use Datamoll\Provider\Transport\CurlTransport;
use Datamoll\Provider\Transport\StreamTransport;
use Datamoll\Provider\Transport\TransportInterface;
use Datamoll\Provider\Transport\TransportRequest;
use Datamoll\Provider\Transport\TransportResponse;

require __DIR__ . "/bootstrap.php";

function smokeAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function smokeExpectApiError(callable $fn): DatamollApiException
{
    try {
        $fn();
    } catch (DatamollApiException $error) {
        return $error;
    }

    throw new RuntimeException("Expected DatamollApiException");
}

function freePort(): int
{
    $socket = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
    if ($socket === false) {
        throw new RuntimeException("Cannot reserve a local port: " . $errstr);
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, (int) strrpos($name, ":") + 1);
}

$port = freePort();
$logFile = tempnam(sys_get_temp_dir(), "datamoll-smoke-");
$server = proc_open(
    [PHP_BINARY, "-S", "127.0.0.1:" . $port, __DIR__ . "/fixtures/provider_router.php"],
    [0 => ["pipe", "r"], 1 => ["file", $logFile, "a"], 2 => ["file", $logFile, "a"]],
    $pipes
);
if (!is_resource($server)) {
    throw new RuntimeException("Cannot start php -S");
}

$failures = 0;

try {
    $deadline = microtime(true) + 10.0;
    while (true) {
        $probe = @fsockopen("127.0.0.1", $port, $errno, $errstr, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            break;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException("php -S did not start: " . (string) file_get_contents($logFile));
        }
        usleep(100000);
    }

    $transports = ["stream" => new StreamTransport()];
    if (extension_loaded("curl")) {
        $transports = ["curl" => new CurlTransport()] + $transports;
    } else {
        echo "[SKIP] curl: extension not loaded" . PHP_EOL;
    }

    /** @var TransportInterface $transport */
    foreach ($transports as $name => $transport) {
        try {
            $tracked = new class($transport) implements TransportInterface {
                public array $requests = [];
                private TransportInterface $inner;
                public function __construct(TransportInterface $inner) { $this->inner = $inner; }
                public function send(TransportRequest $request): TransportResponse
                {
                    $this->requests[] = $request;
                    return $this->inner->send($request);
                }
            };
            $client = DatamollProviderClient::fromArray([
                "providerKey" => "key:secret",
                "baseUrl" => "http://127.0.0.1:" . $port . "/api/v1/provider",
                "allowInsecureHttp" => true,
                "timeout" => 5.0,
                "transport" => $tracked,
            ]);

            $balance = $client->getBalance(RequestOptions::fromArray(["requestId" => "smoke-balance"]));
            smokeAssert($balance->statusCode === 200, "balance status");
            smokeAssert($balance->requestId === "srv-smoke-balance", "balance request id: " . (string) $balance->requestId);
            smokeAssert($balance->data["seen"]["provider_key"] === "key:secret", "provider key header");
            smokeAssert(strpos($balance->data["seen"]["user_agent"], "datamoll-provider-sdk-php/") === 0, "user agent header");
            smokeAssert($balance->rateLimit->remaining === "119", "rate-limit headers");
            smokeAssert($balance->data["seen"]["accept_encoding"] === "", "default requests do not negotiate new compression");

            $order = $client->createOrder(["product_id" => 5, "quantity" => 1, "external_order_id" => "smoke-201"]);
            smokeAssert($order->statusCode === 201, "order status");
            smokeAssert($order->data["seen"]["idempotency_key"] === "smoke-201", "idempotency header");
            smokeAssert(strpos($order->data["seen"]["content_type"], "application/json") === 0, "content type header");
            smokeAssert(
                json_decode($order->data["seen"]["body"], true) === ["product_id" => 5, "quantity" => 1, "external_order_id" => "smoke-201"],
                "order body"
            );

            $accepted = $client->createOrderWithRecovery(
                ["product_id" => 5, "quantity" => 1, "external_order_id" => "smoke-202"],
                CreateOrderWithRecoveryOptions::fromArray(["processingInterval" => 0.0, "processingMaxAttempts" => 2])
            );
            smokeAssert($accepted->statusCode === 200 && $accepted->data["status"] === "fulfilled", "202 recovery");
            smokeAssert($accepted->data["seen"]["method"] === "GET", "202 recovery polls with GET");

            $start = count($tracked->requests);
            $gzip = $client->createOrderWithRecovery(
                ["product_id" => 5, "quantity" => 1, "external_order_id" => "smoke-gzip-202"],
                CreateOrderWithRecoveryOptions::fromArray([
                    "headers" => ["Accept-Encoding" => "gzip"],
                    "processingInterval" => 0.0, "processingMaxAttempts" => 2,
                ])
            );
            smokeAssert($gzip->statusCode === 200 && $gzip->data["status"] === "fulfilled" && $gzip->data["payment_status"] === "paid", "gzip202 -> fulfilled200 recovery");
            smokeAssert($gzip->data["external_order_id"] === "smoke-gzip-202" && $gzip->data["quantity"] === count($gzip->data["items"]), "gzip recovery preserves identity and exact delivery");
            $requests = array_slice($tracked->requests, $start);
            smokeAssert(array_map(static function (TransportRequest $r): string { return $r->method; }, $requests) === ["POST", "GET"], "gzip recovery never re-buys");
            smokeAssert($requests[0]->headers["Idempotency-Key"] === "smoke-gzip-202", "gzip stable purchase key");

            $direct = $client->createOrderWithRecovery(
                ["product_id" => 5, "quantity" => 1, "external_order_id" => "smoke-gzip-201"],
                CreateOrderWithRecoveryOptions::fromArray(["headers" => ["Accept-Encoding" => "gzip"]])
            );
            smokeAssert($direct->statusCode === 201 && $direct->data["status"] === "fulfilled", "gzip201 immediate delivery");
            foreach (["smoke-malformed-post", "smoke-bad-encoding-post"] as $externalId) {
                $start = count($tracked->requests);
                $recovered = $client->createOrderWithRecovery(
                    ["product_id" => 5, "quantity" => 1, "external_order_id" => $externalId],
                    CreateOrderWithRecoveryOptions::fromArray([
                        "headers" => ["Accept-Encoding" => "gzip"], "lookupAfterFailure" => false,
                        "processingInterval" => 0.0, "processingMaxAttempts" => 2,
                    ])
                );
                smokeAssert($recovered->data["external_order_id"] === $externalId, "unreadable success recovered original order");
                $requests = array_slice($tracked->requests, $start);
                smokeAssert(array_map(static function (TransportRequest $r): string { return $r->method; }, $requests) === ["POST", "GET"], "unreadable success never re-buys");
                smokeAssert($requests[0]->headers["Idempotency-Key"] === $externalId, "unreadable success stable key");
            }
            foreach (["smoke-corrupt-get" => "wait_timeout", "smoke-auth-get" => "invalid_credentials", "smoke-invalid-delivery" => "order_result_invalid"] as $externalId => $code) {
                $start = count($tracked->requests);
                $error = smokeExpectApiError(function () use ($client, $externalId): void {
                    $client->createOrderWithRecovery(
                        ["product_id" => 5, "quantity" => 1, "external_order_id" => $externalId],
                        CreateOrderWithRecoveryOptions::fromArray([
                            "headers" => ["Accept-Encoding" => "gzip"],
                            "processingInterval" => 0.0, "processingMaxAttempts" => 2,
                        ])
                    );
                });
                smokeAssert($error->apiCode === $code && !DatamollErrorHelper::isFinalOrderFailure($error), "technical/delivery error is unresolved");
                $requests = array_slice($tracked->requests, $start);
                $expected = $code === "wait_timeout" ? ["POST", "GET", "GET"] : ($code === "invalid_credentials" ? ["POST", "GET"] : ["POST"]);
                smokeAssert(array_map(static function (TransportRequest $r): string { return $r->method; }, $requests) === $expected, "bounded recovery without another POST");
                if ($code !== "invalid_credentials") {
                    smokeAssert($error->responseBody === null, "unreadable/incomplete goods stay out of error bodies");
                }
            }
            $deflate = $client->getOrderByExternalId("smoke-deflate", RequestOptions::fromArray(["headers" => ["Accept-Encoding" => "deflate"]]));
            smokeAssert($deflate->data["status"] === "fulfilled", "deflate getter");
            $gzipError = smokeExpectApiError(function () use ($client): void {
                $client->getProduct(404, [], RequestOptions::fromArray(["headers" => ["Accept-Encoding" => "gzip"]]));
            });
            smokeAssert($gzipError->apiCode === "product_not_found" && $gzipError->statusCode === 404, "compressed native error envelope preserved");
            $corrupt = smokeExpectApiError(function () use ($client): void { $client->getProduct(415); });
            smokeAssert($corrupt->apiCode === "invalid_response" && $corrupt->statusCode === 200 && $corrupt->requestId === "srv-corrupt", "corrupt compression yields safe correlated error");

            $notFound = smokeExpectApiError(function () use ($client): void {
                $client->getProduct(404);
            });
            smokeAssert($notFound->statusCode === 404 && $notFound->apiCode === "product_not_found", "404 error envelope");
            smokeAssert(!DatamollErrorHelper::isRetryable($notFound), "404 is terminal");

            $badGateway = smokeExpectApiError(function () use ($client): void {
                $client->getProduct(502);
            });
            smokeAssert($badGateway->statusCode === 502 && $badGateway->apiCode === "http_502", "non-JSON 502");
            smokeAssert(DatamollErrorHelper::isRetryable($badGateway), "502 is retryable");

            $limited = smokeExpectApiError(function () use ($client): void {
                $client->getProduct(429);
            });
            smokeAssert(DatamollErrorHelper::getRetryAfterSeconds($limited) === 7.0, "Retry-After from a real header");

            $startedAt = microtime(true);
            $timedOut = smokeExpectApiError(function () use ($client): void {
                $client->getProduct(1, [], RequestOptions::fromArray(["timeout" => 0.5]));
            });
            $elapsed = microtime(true) - $startedAt;
            smokeAssert(in_array($timedOut->apiCode, ["timeout", "network_error"], true), "timeout code: " . $timedOut->apiCode);
            smokeAssert(DatamollErrorHelper::isRetryable($timedOut), "timeout is retryable");
            smokeAssert($elapsed < 2.4, "client timeout must fire before the 2.5 s server delay, took " . round($elapsed, 2));

            echo "[PASS] " . $name . " transport (timeout reported as " . $timedOut->apiCode . ")" . PHP_EOL;
        } catch (Throwable $error) {
            $failures++;
            fwrite(STDERR, "[FAIL] " . $name . " transport: " . get_class($error) . " " . $error->getMessage() . PHP_EOL);
        }
    }
    $diagnostic = proc_open(
        [PHP_BINARY, __DIR__ . "/../examples/diagnose_order.php", "--external-id=smoke-diagnostic", "--encoding=gzip", "--allow-local-http"],
        [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
        $diagnosticPipes,
        null,
        array_merge(getenv(), [
            "DATAMOLL_PROVIDER_API_KEY" => "key", "DATAMOLL_PROVIDER_API_SECRET" => "secret",
            "DATAMOLL_PROVIDER_BASE_URL" => "http://127.0.0.1:" . $port . "/api/v1/provider",
        ])
    );
    if (!is_resource($diagnostic)) {
        throw new RuntimeException("Cannot launch diagnostic CLI");
    }
    fclose($diagnosticPipes[0]);
    $diagnosticOutput = stream_get_contents($diagnosticPipes[1]);
    $diagnosticError = stream_get_contents($diagnosticPipes[2]);
    fclose($diagnosticPipes[1]);
    fclose($diagnosticPipes[2]);
    $diagnosticExit = proc_close($diagnostic);
    $diagnosticReport = json_decode($diagnosticOutput, true);
    smokeAssert($diagnosticExit === 0 && $diagnosticError === "", "diagnostic CLI exit");
    smokeAssert($diagnosticReport["sdk_version"] === trim((string) file_get_contents(__DIR__ . "/../VERSION")), "diagnostic reports loaded SDK version");
    smokeAssert($diagnosticReport["status"] === "fulfilled" && $diagnosticReport["received_count"] === 1 && $diagnosticReport["exact_quantity"] && $diagnosticReport["all_items_nonblank"], "diagnostic receipt summary");
    smokeAssert(strpos($diagnosticOutput, "login:password") === false && strpos($diagnosticOutput, "key:secret") === false, "diagnostic never prints delivery or credentials");
    echo "[PASS] read-only diagnostic CLI" . PHP_EOL;
} finally {
    proc_terminate($server);
    proc_close($server);
    @unlink($logFile);
}

if ($failures > 0) {
    exit(1);
}

echo "PHP SDK transport smoke passed on PHP " . PHP_VERSION . PHP_EOL;
