<?php

declare(strict_types=1);

// Keep this file PHP 7.4 compatible. PHP 8 named-argument coverage lives in
// php8_named_arguments.php, which is loaded only on PHP 8.

use Datamoll\Provider\CreateOrderWithRecoveryOptions;
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollApiResponse;
use Datamoll\Provider\DatamollDisputeForwardResult;
use Datamoll\Provider\DatamollDisputeHelper;
use Datamoll\Provider\DatamollErrorHelper;
use Datamoll\Provider\DatamollPollResult;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\DatamollRateLimitInfo;
use Datamoll\Provider\Internal\ResponseContentDecoder;
use Datamoll\Provider\PollOptions;
use Datamoll\Provider\RequestOptions;
use Datamoll\Provider\Tests\MockTransport;
use Datamoll\Provider\Transport\TransportException;
use Datamoll\Provider\Transport\TransportRequest;
use Datamoll\Provider\Transport\TransportResponse;
use Datamoll\Provider\WaitForOrderOptions;

require __DIR__ . "/bootstrap.php";
require __DIR__ . "/MockTransport.php";

$tests = [];

function test(string $name, callable $fn): void
{
    global $tests;
    $tests[] = [$name, $fn];
}

/**
 * @param mixed $expected
 * @param mixed $actual
 */
function assertSame($expected, $actual, string $message = ""): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message !== "" ? $message : "Expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

function assertTrue(bool $value, string $message = "Expected true"): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function assertCountSame(int $expected, array $actual): void
{
    assertSame($expected, count($actual), "Unexpected item count");
}

function contains(string $haystack, string $needle): bool
{
    return strpos($haystack, $needle) !== false;
}

function assertThrows(callable $fn, string $class, ?string $messageContains = null): Throwable
{
    try {
        $fn();
    } catch (Throwable $error) {
        if (!$error instanceof $class) {
            throw new RuntimeException("Expected {$class}, got " . get_class($error) . ": " . $error->getMessage(), 0, $error);
        }

        if ($messageContains !== null && !contains($error->getMessage(), $messageContains)) {
            throw new RuntimeException("Expected message containing {$messageContains}, got " . $error->getMessage(), 0, $error);
        }

        return $error;
    }

    throw new RuntimeException("Expected exception {$class}");
}

function jsonResponse(array $payload, int $statusCode = 200, array $headers = []): TransportResponse
{
    return new TransportResponse(
        $statusCode,
        ["content-type" => "application/json"] + $headers,
        json_encode($payload, JSON_THROW_ON_ERROR)
    );
}

function noSleep(): callable
{
    return static function (float $seconds): void {
    };
}

function balancePayload(): array
{
    return [
        "partner_id" => 7,
        "balance" => "100.00",
        "total_balance" => "100.00",
        "held_balance" => "0.00",
        "active_holds_count" => 0,
        "credit_limit" => "0.00",
        "available_balance" => "100.00",
        "currency" => "USD",
    ];
}

function orderPayload(int $orderId = 1, ?string $externalOrderId = "partner-order-1", string $status = "fulfilled"): array
{
    return [
        "order_id" => $orderId,
        "external_order_id" => $externalOrderId,
        "status" => $status,
        "payment_status" => "paid",
        "product_id" => 5,
        "quantity" => 1,
        "unit_price" => "1.00",
        "total_amount" => "1.00",
        "currency" => "USD",
        "items" => ["login:password"],
        "created_at" => "2026-05-22T00:00:00Z",
        "reused_existing" => false,
    ];
}

function orderSummary(int $orderId): array
{
    return [
        "order_id" => $orderId,
        "external_order_id" => "partner-order-" . $orderId,
        "status" => "fulfilled",
        "payment_status" => "paid",
        "product_id" => 5,
        "quantity" => 1,
        "unit_price" => "1.00",
        "total_amount" => "1.00",
        "currency" => "USD",
        "created_at" => "2026-05-22T00:00:00Z",
    ];
}

/**
 * @param int|string|null $nextAfterId
 */
function orderListPayload(array $items, bool $hasMore = false, $nextAfterId = null): array
{
    return [
        "partner_id" => 7,
        "items" => $items,
        "limit" => 100,
        "has_more" => $hasMore,
        "next_after_id" => $nextAfterId,
        "after_id" => null,
        "status" => null,
        "product_id" => null,
        "external_order_id" => null,
        "created_from" => null,
        "created_to" => null,
    ];
}

function disputePayload(int $disputeId = 55, ?string $externalDisputeId = "ticket-555", string $status = "pending"): array
{
    return [
        "id" => $disputeId,
        "channel_id" => 7,
        "partner_name" => "Partner",
        "order_id" => 10,
        "external_order_id" => "partner-order-1",
        "external_dispute_id" => $externalDisputeId,
        "product_id" => 5,
        "product_name" => "Product",
        "status" => $status,
        "resolution" => null,
        "reason" => "Invalid credentials",
        "admin_reason" => null,
        "requested_count" => 1,
        "matched_count" => 1,
        "refund_amount" => "0.00",
        "created_at" => "2026-05-22T00:00:00Z",
        "resolved_at" => null,
        "reused_existing" => false,
        "items" => [
            [
                "id" => 100,
                "product_id" => 5,
                "status" => "pending",
                "resolution" => null,
                "partner_refund_amount" => "0.00",
                "submitted_preview" => "login:***",
                "created_at" => "2026-05-22T00:00:00Z",
                "resolved_at" => null,
            ],
        ],
    ];
}

/**
 * Parameter names, order and defaults ("<required>" when there is none).
 *
 * @return array<string, mixed>
 */
function signatureOf(string $class, string $method): array
{
    $signature = [];
    foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
        $signature[$parameter->getName()] = $parameter->isDefaultValueAvailable()
            ? $parameter->getDefaultValue()
            : "<required>";
    }

    return $signature;
}

/**
 * @return list<string>
 */
function publicPropertiesOf(string $class): array
{
    $names = [];
    foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $names[] = $property->getName();
    }
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function shippedPhpFiles(): array
{
    $root = realpath(__DIR__ . "/..");
    $files = [$root . "/autoload.php"];
    foreach (["src", "examples", "scripts", "tests"] as $dir) {
        // The public repository has no scripts/: the self-hosted release
        // tooling stays in the Datamoll source tree.
        if (!is_dir($root . "/" . $dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . "/" . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === "php") {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);

    return $files;
}

test("every shipped PHP file compiles on this PHP version", function (): void {
    $disabled = array_map("trim", explode(",", (string) ini_get("disable_functions")));
    if (!function_exists("exec") || in_array("exec", $disabled, true)) {
        echo "  (skipped: exec() is disabled)" . PHP_EOL;
        return;
    }

    $checked = 0;
    foreach (shippedPhpFiles() as $file) {
        if (PHP_VERSION_ID < 80000 && strpos(basename($file), "php8_") === 0) {
            continue;
        }

        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY) . " -l " . escapeshellarg($file) . " 2>&1", $output, $exitCode);
        assertSame(0, $exitCode, "PHP " . PHP_VERSION . " cannot parse " . $file . ": " . implode(" ", $output));
        $checked++;
    }

    assertTrue($checked >= 20, "Expected to lint the whole package, checked " . $checked . " files");
});

test("public constructors and methods keep the 0.1.x names, order and defaults", function (): void {
    $noOptions = ["idempotencyKey" => null, "requestId" => null, "timeout" => null, "headers" => null];

    assertSame(
        ["apiKey", "apiSecret", "providerKey", "baseUrl", "timeout", "userAgent", "defaultLanguage", "allowInsecureHttp", "transport"],
        array_keys(signatureOf(DatamollProviderClient::class, "__construct"))
    );
    $client = signatureOf(DatamollProviderClient::class, "__construct");
    assertSame("https://datamollcore.com/api/v1/provider", $client["baseUrl"]);
    assertSame(30.0, $client["timeout"]);
    assertSame(false, $client["allowInsecureHttp"]);

    assertSame($noOptions, signatureOf(RequestOptions::class, "__construct"));
    assertSame($noOptions + [
        "maxCycles" => 1,
        "maxPagesPerCycle" => 1000,
        "interval" => 0.0,
        "sleep" => null,
        "onPage" => null,
        "onItem" => null,
        "respectRateLimit" => true,
        "maxRateLimitRetries" => 3,
        "maxRateLimitSleep" => 60.0,
        "rateLimitMinRemaining" => 0,
        "onCheckpoint" => null,
        "onRateLimit" => null,
    ], signatureOf(PollOptions::class, "__construct"));
    assertSame($noOptions + [
        "maxAttempts" => 2,
        "retryDelay" => 0.5,
        "lookupDelay" => 0.0,
        "lookupAfterFailure" => true,
        "processingTimeout" => 60.0,
        "processingInterval" => 3.0,
        "processingMaxAttempts" => null,
        "sleep" => null,
    ], signatureOf(CreateOrderWithRecoveryOptions::class, "__construct"));
    assertSame($noOptions + [
        "totalTimeout" => 60.0,
        "interval" => 3.0,
        "maxAttempts" => null,
        "isReady" => null,
        "sleep" => null,
    ], signatureOf(WaitForOrderOptions::class, "__construct"));
    assertSame([
        "statusCode" => "<required>",
        "apiCode" => "<required>",
        "message" => "<required>",
        "requestId" => "<required>",
        "retryAfter" => null,
        "responseBody" => null,
        "details" => null,
        "previous" => null,
    ], signatureOf(DatamollApiException::class, "__construct"));
    assertSame(
        ["data" => "<required>", "statusCode" => "<required>", "requestId" => "<required>", "rateLimit" => "<required>"],
        signatureOf(DatamollApiResponse::class, "__construct")
    );
    assertSame(
        ["limit" => "<required>", "remaining" => "<required>", "reset" => "<required>", "retryAfter" => "<required>"],
        signatureOf(DatamollRateLimitInfo::class, "__construct")
    );
    assertSame(
        ["message" => "<required>", "kind" => "network", "previous" => null],
        signatureOf(TransportException::class, "__construct")
    );
    assertSame(
        ["method" => "<required>", "url" => "<required>", "headers" => "<required>", "body" => "<required>", "timeout" => "<required>"],
        signatureOf(TransportRequest::class, "__construct")
    );
    assertSame(
        ["statusCode" => "<required>", "headers" => "<required>", "body" => "<required>"],
        signatureOf(TransportResponse::class, "__construct")
    );
    assertSame(["error" => "<required>", "fallback" => 0.0], signatureOf(DatamollErrorHelper::class, "getRetryAfterSeconds"));

    $methods = [
        "getBalance" => ["options"],
        "listCategories" => ["params", "options"],
        "listCatalog" => ["params", "options"],
        "getProduct" => ["productId", "params", "options"],
        "listOrders" => ["params", "options"],
        "createOrder" => ["data", "options"],
        "createOrderWithRecovery" => ["data", "options"],
        "getOrder" => ["orderId", "options"],
        "getOrderByExternalId" => ["externalOrderId", "options"],
        "getOrderByIdempotency" => ["idempotencyKey", "options"],
        "listTransactions" => ["params", "options"],
        "createDispute" => ["data", "options"],
        "listDisputes" => ["params", "options"],
        "getDispute" => ["disputeId", "options"],
        "getDisputeEvidence" => ["disputeId", "position", "options"],
        "getDisputeReplyEvidence" => ["disputeId", "position", "options"],
        "waitForOrder" => ["locator", "options"],
        "pollCatalog" => ["params", "options"],
        "pollOrders" => ["params", "options"],
        "pollTransactions" => ["params", "options"],
    ];
    foreach ($methods as $method => $parameters) {
        assertSame($parameters, array_keys(signatureOf(DatamollProviderClient::class, $method)), "Signature changed: " . $method);
    }

    assertSame(["data", "rateLimit", "requestId", "statusCode"], publicPropertiesOf(DatamollApiResponse::class));
    assertSame(["apiCode", "details", "requestId", "responseBody", "retryAfter", "statusCode"], publicPropertiesOf(DatamollApiException::class));
    assertSame(["limit", "remaining", "reset", "retryAfter"], publicPropertiesOf(DatamollRateLimitInfo::class));
    assertSame(
        ["cycles", "finishedAt", "items", "lastRequestId", "nextAfterId", "pages", "rateLimitRetries", "rateLimitSleep", "rateLimitSleeps", "startedAt", "stoppedReason"],
        publicPropertiesOf(DatamollPollResult::class)
    );
    assertSame(["kind"], publicPropertiesOf(TransportException::class));
    assertSame(["body", "headers", "method", "timeout", "url"], publicPropertiesOf(TransportRequest::class));
    assertSame(["body", "headers", "statusCode"], publicPropertiesOf(TransportResponse::class));
    foreach ([RequestOptions::class, PollOptions::class, CreateOrderWithRecoveryOptions::class, WaitForOrderOptions::class] as $class) {
        $parameters = array_keys(signatureOf($class, "__construct"));
        sort($parameters);
        assertSame($parameters, publicPropertiesOf($class), "Public properties changed: " . $class);
    }
});

test("fromArray maps option names onto the constructor and keeps its defaults", function (): void {
    $callback = static function (): void {
    };
    $samples = [
        RequestOptions::class => [
            "idempotencyKey" => "idem-1",
            "requestId" => "req-1",
            "timeout" => 12.5,
            "headers" => ["X-Partner" => "1"],
        ],
        PollOptions::class => [
            "idempotencyKey" => "idem-2",
            "requestId" => "req-2",
            "timeout" => 8.0,
            "headers" => ["X-Partner" => "2"],
            "maxCycles" => 3,
            "maxPagesPerCycle" => 7,
            "interval" => 1.5,
            "sleep" => $callback,
            "onPage" => $callback,
            "onItem" => $callback,
            "respectRateLimit" => false,
            "maxRateLimitRetries" => 9,
            "maxRateLimitSleep" => 4.0,
            "rateLimitMinRemaining" => 2,
            "onCheckpoint" => $callback,
            "onRateLimit" => $callback,
        ],
        CreateOrderWithRecoveryOptions::class => [
            "idempotencyKey" => "idem-3",
            "requestId" => "req-3",
            "timeout" => 9.0,
            "headers" => ["X-Partner" => "3"],
            "maxAttempts" => 4,
            "retryDelay" => 0.25,
            "lookupDelay" => 0.75,
            "lookupAfterFailure" => false,
            "processingTimeout" => 30.0,
            "processingInterval" => 2.0,
            "processingMaxAttempts" => 6,
            "sleep" => $callback,
        ],
        WaitForOrderOptions::class => [
            "idempotencyKey" => "idem-4",
            "requestId" => "req-4",
            "timeout" => 11.0,
            "headers" => ["X-Partner" => "4"],
            "totalTimeout" => 15.0,
            "interval" => 0.5,
            "maxAttempts" => 5,
            "isReady" => $callback,
            "sleep" => $callback,
        ],
    ];

    foreach ($samples as $class => $values) {
        assertTrue($class::fromArray([]) == new $class(), $class . "::fromArray([]) must equal new " . $class . "()");
        assertSame(array_keys(signatureOf($class, "__construct")), array_keys($values), "Sample does not cover every option of " . $class);

        $options = $class::fromArray($values);
        foreach ($values as $name => $value) {
            assertSame($value, $options->{$name}, $class . "::fromArray() lost " . $name);
        }
    }

    $partial = PollOptions::fromArray(["onItem" => $callback, "maxRateLimitRetries" => 0]);
    assertSame($callback, $partial->onItem);
    assertSame(0, $partial->maxRateLimitRetries);
    assertSame(1000, $partial->maxPagesPerCycle);
    assertSame(true, $partial->respectRateLimit);
});

test("fromArray rejects unknown, positional and mistyped options", function (): void {
    assertThrows(
        function (): void {
            PollOptions::fromArray(["onitem" => static function (): void {
            }]);
        },
        InvalidArgumentException::class,
        'Unknown PollOptions option "onitem"'
    );
    assertThrows(
        function (): void {
            DatamollProviderClient::fromArray(["api_key" => "key", "apiSecret" => "secret"]);
        },
        InvalidArgumentException::class,
        'Unknown DatamollProviderClient option "api_key"'
    );
    assertThrows(
        function (): void {
            RequestOptions::fromArray(["req-1"]);
        },
        InvalidArgumentException::class,
        "Unknown RequestOptions option at index 0"
    );
    assertThrows(
        function (): void {
            RequestOptions::fromArray(["timeout" => "3"]);
        },
        TypeError::class
    );
});

test("client fromArray configures the same client as the constructor", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(["items" => [], "has_more" => false]);
    });
    $client = DatamollProviderClient::fromArray([
        "providerKey" => "key:secret",
        "baseUrl" => "https://example.test/api/v1/provider/",
        "userAgent" => "partner-shop/1.0",
        "defaultLanguage" => "zh",
        "transport" => $transport,
    ]);

    $client->listCatalog(["only_in_stock" => true]);

    $request = $transport->requests[0];
    assertSame("https://example.test/api/v1/provider/catalog?only_in_stock=true&language=zh", $request->url);
    assertSame("key:secret", $request->headers["X-Provider-Key"]);
    assertSame("partner-shop/1.0", $request->headers["User-Agent"]);

    $positional = new DatamollProviderClient("key", "secret", null, "https://example.test/api/v1/provider", 30.0, "partner-shop/1.0", "vi", false, $transport);
    $positional->listCategories();
    assertSame("https://example.test/api/v1/provider/categories?language=vi", $transport->requests[1]->url);
    assertSame("key:secret", $transport->requests[1]->headers["X-Provider-Key"]);
});

test("sends auth request id and idempotency headers", function (): void {
    $transport = new MockTransport(function (TransportRequest $request): TransportResponse {
        return jsonResponse(orderPayload(), 201, ["x-request-id" => "req_test"]);
    });
    $client = DatamollProviderClient::fromArray([
        "apiKey" => "key",
        "apiSecret" => "secret",
        "baseUrl" => "https://example.test/api/v1/provider/",
        "defaultLanguage" => "en",
        "transport" => $transport,
    ]);

    $result = $client->createOrder([
        "product_id" => 5,
        "quantity" => 1,
        "external_order_id" => "partner-order-1",
    ]);

    assertSame("req_test", $result->requestId);
    assertCountSame(1, $transport->requests);
    $request = $transport->requests[0];
    assertSame("https://example.test/api/v1/provider/orders", $request->url);
    assertSame("key:secret", $request->headers["X-Provider-Key"]);
    assertSame("partner-order-1", $request->headers["Idempotency-Key"]);
    assertSame("application/json", $request->headers["Content-Type"]);
});

test("rejects insecure non-local base urls and preserves protected headers", function (): void {
    assertThrows(
        function (): void {
            DatamollProviderClient::fromArray([
                "providerKey" => "key:secret",
                "baseUrl" => "http://evil.example/api/v1/provider",
                "transport" => new MockTransport([]),
            ]);
        },
        InvalidArgumentException::class,
        "baseUrl must use HTTPS"
    );

    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(balancePayload());
    });
    $client = DatamollProviderClient::fromArray([
        "providerKey" => "key:secret",
        "baseUrl" => "http://localhost:9000/api/v1/provider",
        "allowInsecureHttp" => true,
        "transport" => $transport,
    ]);
    $client->getBalance(RequestOptions::fromArray([
        "requestId" => "safe-request",
        "headers" => [
            "X-Provider-Key" => "attacker",
            "x-request-id" => "attacker-request",
            "User-Agent" => "attacker-agent",
            "Host" => "attacker.test",
        ],
    ]));

    $request = $transport->requests[0];
    assertSame("http://localhost:9000/api/v1/provider/balance", $request->url);
    assertSame("key:secret", $request->headers["X-Provider-Key"]);
    assertSame("safe-request", $request->headers["X-Request-ID"]);
    assertSame("datamoll-provider-sdk-php/" . trim((string) file_get_contents(__DIR__ . "/../VERSION")), $request->headers["User-Agent"]);
    assertTrue(!isset($request->headers["Host"]));
});

test("rejects invalid constructor and request values before http calls", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse([]);
    });

    assertThrows(function () use ($transport): void {
        DatamollProviderClient::fromArray(["providerKey" => " ", "transport" => $transport]);
    }, InvalidArgumentException::class, "providerKey");
    assertThrows(function () use ($transport): void {
        DatamollProviderClient::fromArray(["apiKey" => "key", "apiSecret" => "", "transport" => $transport]);
    }, InvalidArgumentException::class, "apiSecret");
    assertThrows(function () use ($transport): void {
        DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https:///api/v1/provider", "transport" => $transport]);
    }, InvalidArgumentException::class, "scheme and host");
    assertThrows(function () use ($transport): void {
        DatamollProviderClient::fromArray(["providerKey" => "key:secret", "timeout" => INF, "transport" => $transport]);
    }, InvalidArgumentException::class, "timeout");

    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    assertThrows(function () use ($client): void {
        $client->createOrder(["product_id" => "5", "quantity" => 1]);
    }, InvalidArgumentException::class, "product_id");
    assertThrows(function () use ($client): void {
        $client->createOrder(["product_id" => 0, "quantity" => 1]);
    }, InvalidArgumentException::class, "product_id");
    assertThrows(function () use ($client): void {
        $client->createDispute(["reason" => ""]);
    }, InvalidArgumentException::class, "reason");
    assertThrows(function () use ($client): void {
        $client->createDispute(["reason" => "Invalid credentials", "external_order_id" => "order-1", "items" => [1 => "login:password"]]);
    }, InvalidArgumentException::class, "items must be a list");
    // Datamoll strips these as blank: the item would be dropped and the
    // request would dispute the whole order; the reason would be missing.
    assertThrows(function () use ($client): void {
        $client->createDispute(["reason" => "Invalid credentials", "external_order_id" => "order-1", "items" => ["\u{3000}"]]);
    }, InvalidArgumentException::class, "non-empty string");
    assertThrows(function () use ($client): void {
        $client->createDispute(["reason" => "\u{3000}\x1c", "external_order_id" => "order-1", "items" => ["login:password"]]);
    }, InvalidArgumentException::class, "reason must not be blank");
    assertThrows(function () use ($client): void {
        $client->getDispute(0);
    }, InvalidArgumentException::class, "disputeId");
    assertThrows(function () use ($client): void {
        $client->getBalance(RequestOptions::fromArray(["requestId" => " "]));
    }, InvalidArgumentException::class, "requestId");
    assertThrows(function () use ($client): void {
        $client->getBalance(RequestOptions::fromArray(["timeout" => 0.0]));
    }, InvalidArgumentException::class, "timeout");
    assertThrows(function () use ($client): void {
        $client->getBalance(RequestOptions::fromArray(["headers" => ["X-Datamoll-Test" => "bad\nvalue"]]));
    }, InvalidArgumentException::class, "Invalid HTTP header value");
    assertCountSame(0, $transport->requests);
});

test("throws typed errors with request id and retry hints", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(
            ["error" => ["code" => "rate_limited", "message" => "Too many requests"]],
            429,
            ["x-request-id" => "req_rate", "retry-after" => "30"]
        );
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->getBalance();
    }, DatamollApiException::class);
    assertTrue(DatamollErrorHelper::isDatamollApiException($error));
    assertTrue(DatamollErrorHelper::isRetryable($error));
    assertSame("req_rate", DatamollErrorHelper::getRequestId($error));
    assertSame(30.0, DatamollErrorHelper::getRetryAfterSeconds($error));
    assertSame("rate_limited", $error->apiCode);
});

test("reads Retry-After seconds with surrounding whitespace on every PHP version", function (): void {
    $error = new DatamollApiException(429, "rate_limited", "Too many requests", "req_ws", " 30 ");

    assertSame(30.0, DatamollErrorHelper::getRetryAfterSeconds($error, 5.0));
    assertSame(5.0, DatamollErrorHelper::getRetryAfterSeconds(new DatamollApiException(429, "rate_limited", "x", null, "  "), 5.0));
});

test("reads an HTTP-date Retry-After as GMT in any server timezone", function (): void {
    $previousTimezone = date_default_timezone_get();

    try {
        foreach (["Asia/Shanghai", "America/New_York", "UTC"] as $timezone) {
            date_default_timezone_set($timezone);
            $retryAt = gmdate("D, d M Y H:i:s", time() + 120) . " GMT";
            $error = new DatamollApiException(503, "http_503", "Unavailable", "req_date", $retryAt);

            $seconds = DatamollErrorHelper::getRetryAfterSeconds($error, 5.0);
            assertTrue($seconds >= 115.0 && $seconds <= 120.0, "Expected about 120 seconds in " . $timezone . ", got " . $seconds);
        }
    } finally {
        date_default_timezone_set($previousTimezone);
    }
});

test("requires external order id for safe recovery", function (): void {
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => new MockTransport([])]);
    assertThrows(
        function () use ($client): void {
            $client->createOrderWithRecovery(["product_id" => 5, "quantity" => 1]);
        },
        InvalidArgumentException::class,
        "external_order_id"
    );
});

test("recovers order by external id after ambiguous network failure", function (): void {
    $transport = new MockTransport([
        new TransportException("socket closed"),
        jsonResponse(orderPayload(10, "partner order+1 ü"), 200, ["x-request-id" => "req_recovered"]),
    ]);
    $client = DatamollProviderClient::fromArray([
        "providerKey" => "key:secret",
        "baseUrl" => "https://example.test/api/v1/provider",
        "transport" => $transport,
    ]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner order+1 ü"],
        CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
    );

    assertSame(10, $order->data["order_id"]);
    assertSame([
        "POST https://example.test/api/v1/provider/orders",
        "GET https://example.test/api/v1/provider/orders/by-external-id/partner%20order%2B1%20%C3%BC",
    ], array_map(function (TransportRequest $request): string {
        return $request->method . " " . $request->url;
    }, $transport->requests));
});

test("polls the same external order after HTTP 202 processing", function (): void {
    $transport = new MockTransport([
        jsonResponse([
            "error" => [
                "code" => "order_processing",
                "message" => "Order was accepted and is still processing",
                "details" => [
                    "operation_id" => 41,
                    "status" => "accepted",
                    "external_order_id" => "partner-order-202",
                    "retry" => "same_idempotency_key",
                ],
            ],
        ], 202, ["retry-after" => "2", "x-request-id" => "req_accepted"]),
        jsonResponse([
            "error" => [
                "code" => "order_processing",
                "message" => "Order is processing",
                "details" => ["operation_id" => 41, "status" => "processing"],
            ],
        ], 202, ["retry-after" => "1", "x-request-id" => "req_processing"]),
        jsonResponse(orderPayload(41, "partner-order-202"), 200, ["x-request-id" => "req_fulfilled"]),
    ]);
    $sleeps = [];
    $client = DatamollProviderClient::fromArray([
        "providerKey" => "key:secret",
        "baseUrl" => "https://example.test/api/v1/provider",
        "transport" => $transport,
    ]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-202"],
        CreateOrderWithRecoveryOptions::fromArray([
            "processingInterval" => 0.0,
            "processingMaxAttempts" => 3,
            "sleep" => function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
        ])
    );

    assertSame(200, $order->statusCode);
    assertSame("req_fulfilled", $order->requestId);
    assertSame(41, $order->data["order_id"]);
    assertSame(["POST", "GET", "GET"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
    assertSame($transport->requests[1]->url, $transport->requests[2]->url);
    assertSame("partner-order-202", $transport->requests[0]->headers["Idempotency-Key"]);
    assertSame([2.0, 1.0], $sleeps);
});

test("raw create order exposes typed HTTP 202 processing", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(
            ["error" => ["code" => "order_processing", "message" => "Accepted"]],
            202,
            ["retry-after" => "3", "x-request-id" => "req_202"]
        );
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(
        function () use ($client): void {
            $client->createOrder([
                "product_id" => 5,
                "quantity" => 1,
                "external_order_id" => "partner-order-raw-202",
            ]);
        },
        DatamollApiException::class
    );

    assertSame(202, $error->statusCode);
    assertSame("order_processing", $error->apiCode);
    assertSame("req_202", $error->requestId);
    assertSame("3", $error->retryAfter);
    assertTrue($error->isRetryable());
});

test("retries original payload when recovery lookup returns missing", function (): void {
    $transport = new MockTransport([
        new TransportException("timeout", TransportException::KIND_TIMEOUT),
        jsonResponse(["error" => ["code" => "order_not_found", "message" => "Order not found"]], 404, ["x-request-id" => "req_missing"]),
        jsonResponse(orderPayload(11, "partner-order-2"), 201, ["x-request-id" => "req_created"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-2"],
        CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
    );

    assertSame("req_created", $order->requestId);
    assertSame(["POST", "GET", "POST"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
    assertSame($transport->requests[0]->body, $transport->requests[2]->body);
    assertSame("partner-order-2", $transport->requests[2]->headers["Idempotency-Key"]);
});

test("does not retry terminal business errors", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(
            ["error" => ["code" => "idempotency_mismatch", "message" => "Payload changed"]],
            422,
            ["x-request-id" => "req_bad"]
        );
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(
        function () use ($client): void {
            $client->createOrderWithRecovery(
                ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-3"],
                CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
            );
        },
        DatamollApiException::class
    );

    assertSame("idempotency_mismatch", $error->apiCode);
    assertTrue(!DatamollErrorHelper::isRetryable($error));
    assertCountSame(1, $transport->requests);
});

test("waits for an order until it exists and becomes ready", function (): void {
    $transport = new MockTransport([
        jsonResponse(["error" => ["code" => "order_not_found", "message" => "Order not found"]], 404, ["x-request-id" => "req_missing"]),
        jsonResponse(orderPayload(12, "partner-order-4", "processing"), 200, ["x-request-id" => "req_processing"]),
        jsonResponse(orderPayload(12, "partner-order-4", "fulfilled"), 200, ["x-request-id" => "req_done"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->waitForOrder(
        ["external_order_id" => "partner-order-4"],
        WaitForOrderOptions::fromArray(["interval" => 0.0, "maxAttempts" => 3])
    );

    assertSame("req_done", $order->requestId);
    assertSame("fulfilled", $order->data["status"]);
});

test("creates and reads disputes with idempotency and request correlation", function (): void {
    $transport = new MockTransport(function (TransportRequest $request, MockTransport $transport): TransportResponse {
        $count = count($transport->requests);
        if ($count === 1) {
            return jsonResponse(disputePayload(), 201, ["x-request-id" => "req_dispute_create"]);
        }

        if ($count === 2) {
            return jsonResponse(["items" => [disputePayload()], "total" => 1, "page" => 1, "size" => 20], 200, ["x-request-id" => "req_dispute_list"]);
        }

        return jsonResponse(disputePayload(55), 200, ["x-request-id" => "req_dispute_get"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);

    $created = $client->createDispute([
        "external_order_id" => "partner-order-1",
        "external_dispute_id" => "ticket-555",
        "reason" => "Invalid credentials",
        "items" => ["login:password"],
    ]);
    $listed = $client->listDisputes(["status" => "pending", "page" => 1, "size" => 20]);
    $fetched = $client->getDispute(55);

    assertSame("req_dispute_create", $created->requestId);
    assertSame("req_dispute_list", $listed->requestId);
    assertSame("req_dispute_get", $fetched->requestId);
    assertCountSame(3, $transport->requests);
    assertSame("https://example.test/api/v1/provider/disputes", $transport->requests[0]->url);
    assertSame("ticket-555", $transport->requests[0]->headers["Idempotency-Key"]);
    assertSame([
        "external_order_id" => "partner-order-1",
        "external_dispute_id" => "ticket-555",
        "reason" => "Invalid credentials",
        "items" => ["login:password"],
    ], json_decode($transport->requests[0]->body ?? "", true, 512, JSON_THROW_ON_ERROR));
    assertTrue(contains($transport->requests[1]->url, "/disputes?status=pending&page=1&size=20"));
    assertSame("https://example.test/api/v1/provider/disputes/55", $transport->requests[2]->url);
});

test("surfaces dispute business errors as non-retryable typed errors", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(
            ["error" => ["code" => "duplicate_dispute_account", "message" => "Account already disputed"]],
            409,
            ["x-request-id" => "req_duplicate_dispute"]
        );
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(
        function () use ($client): void {
            $client->createDispute([
                "external_order_id" => "partner-order-1",
                "external_dispute_id" => "ticket-duplicate",
                "reason" => "Invalid credentials",
                "items" => ["login:password"],
            ]);
        },
        DatamollApiException::class
    );

    assertSame("duplicate_dispute_account", $error->apiCode);
    assertSame("req_duplicate_dispute", $error->requestId);
    assertTrue(!DatamollErrorHelper::isRetryable($error));
});

test("polls paginated orders and forwards every item", function (): void {
    $seenItems = [];
    $transport = new MockTransport(function (TransportRequest $request): TransportResponse {
        if (!contains($request->url, "after_id=1")) {
            return jsonResponse(orderListPayload([orderSummary(1)], true, 1), 200, ["x-request-id" => "req_page_1"]);
        }

        return jsonResponse(orderListPayload([orderSummary(2)], false, null), 200, ["x-request-id" => "req_page_2"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);

    $result = $client->pollOrders(
        ["created_from" => "2026-05-22T00:00:00Z", "limit" => 1],
        PollOptions::fromArray(["onItem" => function ($item) use (&$seenItems): void {
            $seenItems[] = $item;
        }])
    );

    assertSame(1, $result->cycles);
    assertSame(2, $result->pages);
    assertSame(2, $result->items);
    assertSame("req_page_2", $result->lastRequestId);
    assertSame([orderSummary(1), orderSummary(2)], $seenItems);
    assertTrue(contains($transport->requests[1]->url, "after_id=1"));
});

test("retries rate-limited polling pages and sleeps before exhausted next page", function (): void {
    $sleeps = [];
    $rateEvents = [];
    $checkpoints = [];
    $transport = new MockTransport([
        jsonResponse(["error" => ["code" => "rate_limited", "message" => "Too many requests"]], 429, [
            "x-request-id" => "req_rate",
            "retry-after" => "2",
        ]),
        jsonResponse(orderListPayload([orderSummary(1)], true, 1), 200, [
            "x-request-id" => "req_page_1",
            "ratelimit-remaining" => "0",
            "ratelimit-reset" => "3",
        ]),
        jsonResponse(orderListPayload([orderSummary(2)], false, null), 200, [
            "x-request-id" => "req_page_2",
            "ratelimit-remaining" => "10",
            "ratelimit-reset" => "0",
        ]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);

    $result = $client->pollOrders(["limit" => 1], PollOptions::fromArray([
        "sleep" => function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        },
        "onCheckpoint" => function (DatamollPollResult $checkpoint) use (&$checkpoints): void {
            $checkpoints[] = [
                "pages" => $checkpoint->pages,
                "nextAfterId" => $checkpoint->nextAfterId,
            ];
        },
        "onRateLimit" => function (array $event) use (&$rateEvents): void {
            $rateEvents[] = [
                "reason" => $event["reason"],
                "delay" => $event["delay"],
                "attempt" => $event["attempt"],
                "request_id" => $event["request_id"],
            ];
        },
    ]));

    assertSame(1, $result->cycles);
    assertSame(2, $result->pages);
    assertSame(2, $result->items);
    assertSame(1, $result->rateLimitRetries);
    assertSame(2, $result->rateLimitSleeps);
    assertSame(5.0, $result->rateLimitSleep);
    assertSame("completed", $result->stoppedReason);
    assertTrue($result->startedAt !== "");
    assertTrue($result->finishedAt !== null);
    assertSame([2.0, 3.0], $sleeps);
    assertSame([
        ["reason" => "retry-after", "delay" => 2.0, "attempt" => 1, "request_id" => "req_rate"],
        ["reason" => "reset", "delay" => 3.0, "attempt" => 2, "request_id" => "req_page_1"],
    ], $rateEvents);
    assertSame([
        ["pages" => 1, "nextAfterId" => 1],
        ["pages" => 2, "nextAfterId" => null],
    ], $checkpoints);
    assertSame($transport->requests[0]->url, $transport->requests[1]->url);
    assertTrue(contains($transport->requests[2]->url, "after_id=1"));
});

test("does not hide rate-limit failures when polling retry budget is exhausted", function (): void {
    $transport = new MockTransport([
        jsonResponse(["error" => ["code" => "rate_limited", "message" => "Too many requests"]], 429, [
            "x-request-id" => "req_rate",
            "retry-after" => "1",
        ]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(
        function () use ($client): void {
            $client->pollOrders([], PollOptions::fromArray([
                "maxRateLimitRetries" => 0,
                "sleep" => function (float $seconds): void {
                    throw new RuntimeException("sleep should not be called");
                },
            ]));
        },
        DatamollApiException::class
    );

    assertSame("rate_limited", $error->apiCode);
    assertSame("req_rate", $error->requestId);
    assertCountSame(1, $transport->requests);
});

test("uses conservative fallback when rate-limited polling lacks retry-after", function (): void {
    $sleeps = [];
    $transport = new MockTransport([
        jsonResponse(["error" => ["code" => "rate_limited", "message" => "Too many requests"]], 429, [
            "x-request-id" => "req_rate",
        ]),
        jsonResponse(orderListPayload([], false, null), 200, ["x-request-id" => "req_page"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $result = $client->pollOrders([], PollOptions::fromArray([
        "sleep" => function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        },
    ]));

    assertSame(1, $result->rateLimitRetries);
    assertSame(1, $result->rateLimitSleeps);
    assertSame(60.0, $result->rateLimitSleep);
    assertSame([60.0], $sleeps);
});

test("fails fast when required rate-limit sleep exceeds polling cap", function (): void {
    $transport = new MockTransport([
        jsonResponse(orderListPayload([orderSummary(1)], true, 1), 200, [
            "x-request-id" => "req_page_1",
            "ratelimit-remaining" => "0",
            "ratelimit-reset" => "10",
        ]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(
        function () use ($client): void {
            $client->pollOrders([], PollOptions::fromArray(["maxRateLimitSleep" => 1.0, "sleep" => noSleep()]));
        },
        DatamollApiException::class
    );

    assertSame("rate_limit_sleep_exceeded", $error->apiCode);
    assertSame("req_page_1", $error->requestId);
});

test("polls with string next_after_id from lenient json serializers", function (): void {
    $transport = new MockTransport(function (TransportRequest $request): TransportResponse {
        if (!contains($request->url, "after_id=1")) {
            return jsonResponse(orderListPayload([orderSummary(1)], true, "1"), 200, ["x-request-id" => "req_page_1"]);
        }

        return jsonResponse(orderListPayload([], false, null), 200, ["x-request-id" => "req_page_2"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);

    $result = $client->pollOrders();
    assertSame(2, $result->pages);
    assertSame(null, $result->nextAfterId);
    assertTrue(contains($transport->requests[1]->url, "after_id=1"));
});

test("stops malformed pagination loops at max pages per cycle", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(orderListPayload([orderSummary(1)], true, 1), 200, ["x-request-id" => "req_loop"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->pollOrders([], PollOptions::fromArray(["maxPagesPerCycle" => 2]));
    }, DatamollApiException::class);
    assertSame("pagination_limit_exceeded", $error->apiCode);
    assertSame("req_loop", $error->requestId);
});

test("turns malformed paginated responses into typed errors", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(
            ["items" => [], "has_more" => true, "next_after_id" => null],
            200,
            ["x-request-id" => "req_invalid"]
        );
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->pollOrders();
    }, DatamollApiException::class, "requires next_after_id");
    assertSame("invalid_response", $error->apiCode);
    assertSame("req_invalid", $error->requestId);

    $notList = new MockTransport(function (): TransportResponse {
        return jsonResponse(["items" => ["1" => orderSummary(1)], "has_more" => false], 200, ["x-request-id" => "req_not_list"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $notList]);
    $error = assertThrows(function () use ($client): void {
        $client->pollOrders();
    }, DatamollApiException::class, "items must be a list");
    assertSame("req_not_list", $error->requestId);
});

test("rejects ambiguous waitForOrder locators before http calls", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse([]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    assertThrows(
        function () use ($client): void {
            $client->waitForOrder(["order_id" => 1, "external_order_id" => "partner-order-5"]);
        },
        InvalidArgumentException::class,
        "Provide exactly one order locator"
    );
    assertCountSame(0, $transport->requests);
});

function processingResponse(array $details = [], string $retryAfter = "2"): TransportResponse
{
    return jsonResponse(
        ["error" => ["code" => "order_processing", "message" => "Order is processing", "details" => $details]],
        202,
        ["retry-after" => $retryAfter, "x-request-id" => "req_processing"]
    );
}

/**
 * @param list<float> $sleeps
 */
function recordingSleep(array &$sleeps): callable
{
    return function (float $seconds) use (&$sleeps): void {
        $sleeps[] = $seconds;
    };
}

test("waits out an order that the recovery lookup finds still processing", function (): void {
    $transport = new MockTransport([
        new TransportException("connection reset"),
        jsonResponse(orderPayload(30, "partner-order-30", "processing"), 200, ["x-request-id" => "req_lookup"]),
        jsonResponse(orderPayload(30, "partner-order-30", "fulfilled"), 200, ["x-request-id" => "req_final"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-30"],
        CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
    );

    assertSame("fulfilled", $order->data["status"]);
    assertSame("req_final", $order->requestId);
    assertSame(["POST", "GET", "GET"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
});

test("a recovery lookup answering 202 switches to waiting even on the last attempt", function (): void {
    $transport = new MockTransport([
        new TransportException("timed out", TransportException::KIND_TIMEOUT),
        processingResponse(["status" => "processing"]),
        jsonResponse(orderPayload(31, "partner-order-31", "fulfilled"), 200, ["x-request-id" => "req_final"]),
    ]);
    $sleeps = [];
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-31"],
        CreateOrderWithRecoveryOptions::fromArray(["maxAttempts" => 1, "sleep" => recordingSleep($sleeps)])
    );

    assertSame(31, $order->data["order_id"]);
    assertSame(["POST", "GET", "GET"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
    assertSame([2.0], $sleeps);
});

test("processing that outlives the wait ends in a retryable wait_timeout with the last observation", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return processingResponse(["status" => "processing", "requested_quantity" => 100, "delivered_quantity" => 47]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(
            ["product_id" => 5, "quantity" => 100, "external_order_id" => "partner-order-32"],
            CreateOrderWithRecoveryOptions::fromArray(["processingMaxAttempts" => 2, "sleep" => noSleep()])
        );
    }, DatamollApiException::class, "may still complete");

    assertSame("wait_timeout", $error->apiCode);
    assertTrue(DatamollErrorHelper::isRetryable($error), "wait_timeout must be retryable");
    assertSame("req_processing", $error->requestId);
    assertSame(2.0, DatamollErrorHelper::getRetryAfterSeconds($error));
    assertSame([
        "locator" => ["external_order_id" => "partner-order-32"],
        "attempts" => 2,
        "last_status_code" => 202,
        "last_error_code" => "order_processing",
        "last_order_status" => null,
        "requested_quantity" => 100,
        "delivered_quantity" => 47,
    ], $error->details);
    assertTrue($error->getPrevious() instanceof DatamollApiException);
    assertSame(["POST", "GET", "GET"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
});

test("waitForOrder reports a still-processing order in wait_timeout details", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(orderPayload(33, "partner-order-33", "processing"), 200, ["x-request-id" => "req_still"]);
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->waitForOrder(["external_order_id" => "partner-order-33"], WaitForOrderOptions::fromArray([
            "interval" => 0.0,
            "maxAttempts" => 2,
        ]));
    }, DatamollApiException::class);

    assertSame("wait_timeout", $error->apiCode);
    assertSame(200, $error->details["last_status_code"]);
    assertSame("processing", $error->details["last_order_status"]);
    assertSame(null, $error->details["last_error_code"]);
    assertSame("req_still", $error->requestId);
    assertTrue($error->getPrevious() === null);
});

test("caps every pause, including a long Retry-After, by the time left", function (): void {
    $sleeps = [];
    $transport = new MockTransport([
        processingResponse([], "120"),
        jsonResponse(orderPayload(34, "partner-order-34", "fulfilled"), 200),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-34"],
        CreateOrderWithRecoveryOptions::fromArray([
            "processingTimeout" => 5.0,
            "processingMaxAttempts" => 1,
            "sleep" => recordingSleep($sleeps),
        ])
    );

    assertSame("fulfilled", $order->data["status"]);
    assertCountSame(1, $sleeps);
    assertTrue($sleeps[0] > 4.0 && $sleeps[0] <= 5.0, "Expected a pause capped at 5 s, got " . $sleeps[0]);
});

test("a rate-limited POST is retried after Retry-After without an order lookup", function (): void {
    $sleeps = [];
    $transport = new MockTransport([
        jsonResponse(["error" => ["code" => "429", "message" => "Too many requests"]], 429, ["retry-after" => "3"]),
        jsonResponse(orderPayload(35, "partner-order-35"), 201, ["x-request-id" => "req_created"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-35"],
        CreateOrderWithRecoveryOptions::fromArray(["sleep" => recordingSleep($sleeps)])
    );

    assertSame("req_created", $order->requestId);
    assertSame(["POST", "POST"], array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests));
    assertSame([3.0], $sleeps);
    assertSame($transport->requests[0]->body, $transport->requests[1]->body);
    assertSame("partner-order-35", $transport->requests[1]->headers["Idempotency-Key"]);
});

/**
 * The 409 body Core returns for an operation that ended without an order
 * (datamoll_external.py, _operation_terminal_response).
 */
function terminalOperationResponse(string $code, string $errorCode, string $status = "rejected"): TransportResponse
{
    return jsonResponse([
        "error" => [
            "code" => $code,
            "message" => "Order did not complete",
            "details" => [
                "operation_id" => 77,
                "status" => $status,
                "error_code" => $errorCode,
                "external_order_id" => "partner-order-40",
                "retry" => "contact_support",
            ],
        ],
    ], 409, ["x-request-id" => "req_" . $code]);
}

function methodsOf(MockTransport $transport): array
{
    return array_map(function (TransportRequest $request): string {
        return $request->method;
    }, $transport->requests);
}

test("classifies Core purchase outcomes into retry-later and final", function (): void {
    $cases = [
        // [status, code, details, retryable]
        [0, "timeout", null, true],
        [0, "network_error", null, true],
        [0, "wait_timeout", null, true],
        [202, "order_processing", ["status" => "processing"], true],
        [503, "order_processing_pending", ["status" => "processing", "retry" => "same_idempotency_key"], true],
        [503, "order_timeout", ["retry" => "same_idempotency_key"], true],
        [503, "order_timeout", ["retry" => "new_idempotency_key"], false],
        [503, "provider_busy", null, true],
        [409, "order_manual_review", ["retry" => "contact_support"], true],
        [409, "order_result_unavailable", null, true],
        [409, "order_rejected", ["error_code" => "product_unavailable"], false],
        [409, "order_failed", ["error_code" => "provider_busy"], false],
        [409, "out_of_stock", null, false],
        [409, "product_unavailable", null, false],
        [402, "insufficient_balance", null, false],
        [422, "idempotency_mismatch", null, false],
        [404, "order_not_found", null, false],
        [429, "429", null, true],
        [429, "rate_limited", null, true],
        [500, "INTERNAL_SERVER_ERROR", null, true],
        [200, "order_not_delivered", null, false],
    ];

    foreach ($cases as [$status, $code, $details, $retryable]) {
        $error = new DatamollApiException($status, $code, "message", "req", null, null, $details);
        assertSame($retryable, DatamollErrorHelper::isRetryable($error), "isRetryable(" . $status . " " . $code . ")");
    }
});

test("a manual-review answer to POST is reported at once as retry-later", function (): void {
    $transport = new MockTransport([terminalOperationResponse("order_manual_review", "external_supplier_manual_review", "manual_review")]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(
            ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-40"],
            CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
        );
    }, DatamollApiException::class);

    assertSame("order_manual_review", $error->apiCode);
    assertTrue(DatamollErrorHelper::isRetryable($error), "manual review is not final");
    assertSame("external_supplier_manual_review", $error->details["error_code"]);
    assertSame(["POST"], methodsOf($transport));
});

test("manual review met while waiting stops the wait at once", function (): void {
    $transport = new MockTransport([
        processingResponse(["status" => "accepted"]),
        terminalOperationResponse("order_manual_review", "provider_purchase_retry_exhausted", "manual_review"),
        jsonResponse(orderPayload(40, "partner-order-40", "fulfilled"), 200),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(
            ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-40"],
            CreateOrderWithRecoveryOptions::fromArray(["processingMaxAttempts" => 5, "sleep" => noSleep()])
        );
    }, DatamollApiException::class);

    assertSame("order_manual_review", $error->apiCode);
    assertSame(["POST", "GET"], methodsOf($transport));
});

test("a rejection after acceptance ends the wait as a final error", function (): void {
    $transport = new MockTransport([
        processingResponse(["status" => "processing"]),
        terminalOperationResponse("order_rejected", "external_supplier_rejected"),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(
            ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-40"],
            CreateOrderWithRecoveryOptions::fromArray(["processingMaxAttempts" => 5, "sleep" => noSleep()])
        );
    }, DatamollApiException::class);

    assertSame("order_rejected", $error->apiCode);
    assertSame(409, $error->statusCode);
    assertTrue(!DatamollErrorHelper::isRetryable($error), "order_rejected is final");
    assertSame("external_supplier_rejected", $error->details["error_code"]);
    assertSame(["POST", "GET"], methodsOf($transport));
});

test("order_timeout that spent the id is final and not repeated", function (): void {
    $transport = new MockTransport([
        jsonResponse([
            "error" => [
                "code" => "order_timeout",
                "message" => "Order was not completed within the synchronous deadline and will not be charged later.",
                "details" => ["retry" => "new_idempotency_key"],
            ],
        ], 503, ["x-request-id" => "req_spent"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(
            ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-41"],
            CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
        );
    }, DatamollApiException::class);

    assertSame("order_timeout", $error->apiCode);
    assertTrue(!DatamollErrorHelper::isRetryable($error), "a spent id must not be retried");
    assertSame(["POST"], methodsOf($transport));
});

test("order_timeout with an unknown result is looked up and retried with the same id", function (): void {
    $transport = new MockTransport([
        jsonResponse([
            "error" => [
                "code" => "order_timeout",
                "message" => "Order processing exceeded the time limit; final status is unknown.",
                "details" => ["retry" => "same_idempotency_key"],
            ],
        ], 503, ["retry-after" => "2"]),
        jsonResponse(["error" => ["code" => "order_not_found", "message" => "Order not found", "details" => null]], 404),
        jsonResponse(orderPayload(42, "partner-order-42"), 201, ["x-request-id" => "req_created"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-42"],
        CreateOrderWithRecoveryOptions::fromArray(["sleep" => noSleep()])
    );

    assertSame("req_created", $order->requestId);
    assertSame(["POST", "GET", "POST"], methodsOf($transport));
    assertSame("partner-order-42", $transport->requests[2]->headers["Idempotency-Key"]);
});

test("order_processing_pending is waited out like order_processing", function (): void {
    $transport = new MockTransport([
        jsonResponse([
            "error" => [
                "code" => "order_processing_pending",
                "message" => "Order is still processing",
                "details" => ["status" => "processing", "external_order_id" => "partner-order-43", "retry" => "same_idempotency_key"],
            ],
        ], 503, ["retry-after" => "2"]),
        processingResponse(["status" => "processing"]),
        jsonResponse(orderPayload(43, "partner-order-43"), 200, ["x-request-id" => "req_final"]),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-43"],
        CreateOrderWithRecoveryOptions::fromArray(["maxAttempts" => 1, "lookupAfterFailure" => false, "sleep" => noSleep()])
    );

    assertSame("req_final", $order->requestId);
    assertSame(["POST", "GET", "GET"], methodsOf($transport));
});

test("a cancelled or refunded order is never returned as delivered", function (): void {
    $cancelled = orderPayload(44, "partner-order-44", "cancelled");
    $cancelled["payment_status"] = "refunded";
    $cancelled["items"] = [];

    $transport = new MockTransport([jsonResponse($cancelled, 201, ["x-request-id" => "req_cancelled"])]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-44"]);
    }, DatamollApiException::class, "nothing to deliver");

    assertSame("order_not_delivered", $error->apiCode);
    assertTrue(!DatamollErrorHelper::isRetryable($error));
    assertSame(["order_id" => 44, "status" => "cancelled", "payment_status" => "refunded"], $error->details);
    assertTrue(!array_key_exists("items", $error->responseBody), "credentials must not travel in the error");
    assertSame("req_cancelled", $error->requestId);

    $lookup = new MockTransport([jsonResponse($cancelled, 200)]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $lookup]);
    $order = $client->waitForOrder(["external_order_id" => "partner-order-44"], WaitForOrderOptions::fromArray(["maxAttempts" => 1]));
    assertSame("cancelled", $order->data["status"], "waitForOrder still returns the final order as is");
});

test("rejects order ids that Datamoll could not look up again", function (): void {
    $transport = new MockTransport(function (): TransportResponse {
        return jsonResponse(orderPayload());
    });
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);

    assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(["product_id" => 5, "quantity" => 1, "external_order_id" => "shop/10001"]);
    }, InvalidArgumentException::class, "must not contain");
    assertThrows(function () use ($client): void {
        $client->getOrderByExternalId("shop/10001");
    }, InvalidArgumentException::class, "must not contain");
    assertThrows(function () use ($client): void {
        $client->createOrder(["product_id" => 5, "quantity" => 1, "external_order_id" => " order-1"]);
    }, InvalidArgumentException::class, "whitespace");
    assertThrows(function () use ($client): void {
        $client->createDispute(["reason" => "Invalid", "external_order_id" => "order-1"], RequestOptions::fromArray(["idempotencyKey" => str_repeat("k", 256)]));
    }, InvalidArgumentException::class, "at most 255");
    assertCountSame(0, $transport->requests);
});

/**
 * A delivered Datamoll order as GET /orders/by-external-id returns it.
 *
 * @param list<string> $items
 */
function deliveredOrder(array $items, string $createdAt = "-1 minute"): array
{
    return [
        "order_id" => 70,
        "external_order_id" => "shop-70",
        "status" => "fulfilled",
        "payment_status" => "paid",
        "product_id" => 5,
        "quantity" => count($items),
        "unit_price" => "1.00",
        "total_amount" => number_format(count($items), 2, ".", ""),
        "currency" => "USD",
        "items" => $items,
        "created_at" => gmdate("Y-m-d\TH:i:s\Z", strtotime($createdAt)),
        "reused_existing" => false,
    ];
}

/**
 * A dispute as Datamoll returns it, one item per line. Like Datamoll, its
 * timestamps carry no zone.
 *
 * @param list<string> $lines
 * @param list<string>|null $itemStatuses
 */
function disputeFor(int $id, array $lines, string $status = "pending", ?string $externalId = null, ?array $itemStatuses = null, string $createdAt = "now"): array
{
    $items = [];
    foreach ($lines as $index => $line) {
        $items[] = [
            "id" => $id * 100 + $index,
            "product_id" => 5,
            "status" => $itemStatuses[$index] ?? $status,
            "resolution" => null,
            "partner_refund_amount" => "1.00",
            "submitted_preview" => \Datamoll\Provider\Internal\DisputeLines::preview($line),
            "created_at" => gmdate("Y-m-d\TH:i:s", strtotime($createdAt)),
            "resolved_at" => null,
        ];
    }

    return array_merge(disputePayload($id, $externalId, $status), [
        "order_id" => 70,
        "external_order_id" => "shop-70",
        "requested_count" => count($lines),
        "matched_count" => count($lines),
        "created_at" => gmdate("Y-m-d\TH:i:s", strtotime($createdAt)),
        "items" => $items,
    ]);
}

/**
 * @param list<array<string, mixed>> $disputes
 */
function disputeList(array $disputes, ?int $total = null): TransportResponse
{
    return jsonResponse(["items" => $disputes, "total" => $total ?? count($disputes), "page" => 1, "size" => 100]);
}

function disputeError(string $code, int $status = 409, ?array $details = null): TransportResponse
{
    return jsonResponse(["error" => ["code" => $code, "message" => $code, "details" => $details]], $status, ["x-request-id" => "req_" . $code]);
}

/**
 * @return list<list<string>>
 */
function sentDisputeItems(MockTransport $transport): array
{
    $sent = [];
    foreach ($transport->requests as $request) {
        if ($request->method === "POST") {
            $sent[] = json_decode($request->body ?? "", true, 512, JSON_THROW_ON_ERROR)["items"];
        }
    }

    return $sent;
}

function ownDisputeId(string $ticketId, array $lines): string
{
    return \Datamoll\Provider\Internal\DisputeLines::disputeId($ticketId, $lines);
}

function forwardClient(MockTransport $transport): DatamollProviderClient
{
    return DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);
}

const LINE_A = "alpha_user:Pass-A|a@example.test";
const LINE_B = "bravo_user:Pass-B|b@example.test";
const LINE_C = "charlie_user:Pass-C|c@example.test";

test("dispute line keys survive storefront reformatting but not a changed value", function (): void {
    $key = [\Datamoll\Provider\Internal\DisputeLines::class, "key"];
    assertSame($key("user:Pass|mail@x.test"), $key(" user | Pass ; mail@x.test\n"));
    assertSame($key("user:Pass|mail@x.test"), $key("user----Pass----mail@x.test"));
    assertSame($key("user:Pass|mail@x.test"), $key("user\tPass,mail@x.test"));
    assertTrue($key("user:Pass") !== $key("user:pass"), "passwords are case sensitive");
    assertTrue($key("user:Pass-1") !== $key("user:Pass1"), "a single dash is part of the value");
    assertSame("\xff:\xfe", $key("\xff:\xfe"), "text that is not UTF-8 only equals itself");

    $match = \Datamoll\Provider\Internal\DisputeLines::match(
        ["a:b|c", "a b c", "x:y", "\xff", "q:w|e"],
        ["a:b|c", "q:w;e", "q|w:e"]
    );
    assertSame(["matched", "duplicate_line", "not_in_order", "not_in_order", "ambiguous"], array_column($match, "status"));

    $id = [\Datamoll\Provider\Internal\DisputeLines::class, "disputeId"];
    assertSame($id("t-1", [LINE_A, LINE_B]), $id("t-1", [LINE_B, LINE_A]));
    assertTrue($id("t-1", [LINE_A]) !== $id("t-1", [LINE_A, LINE_B]));
    assertTrue($id("t-1", [LINE_A]) !== $id("t-2", [LINE_A]));

    $size = [\Datamoll\Provider\Internal\DisputeLines::class, "encodedSize"];
    assertSame(
        [29, 31, 157, 41, 24, 21],
        array_map($size, ["user:pass|mail@example.com", "a/b\"c\\d\ne\tf\x01g\x7f", "Пароль:секрет|почта@пример.рф", "用户:密码|邮箱", "emoji😀:x|y", "\u{2028}\u{FEFF}\u{3000}"]),
        "the same request sizes as the Node and Python SDKs"
    );
    $blank = [\Datamoll\Provider\Internal\DisputeLines::class, "isBlank"];
    assertSame([true, true, true, false, false], array_map($blank, ["", "\u{3000}", "\x1c \t\u{A0}", "\0", "\u{FEFF}"]));

    $preview = [\Datamoll\Provider\Internal\DisputeLines::class, "preview"];
    assertSame("a b c", $preview("  a \n b\tc  "));
    // Exactly Python's str.split(), which Datamoll uses for the preview.
    assertSame("a b c d", $preview("a\x1fb\u{85}c\u{3000}d"));
    assertSame("a\u{FEFF}b\u{200B}c", $preview("a\u{FEFF}b\u{200B}c"));
    $cyrillic = str_repeat("ж", 150);
    assertSame(str_repeat("ж", 139) . "...", $preview($cyrillic), "cut by characters, not bytes");
    assertSame(str_repeat("ж", 140), $preview(str_repeat("ж", 140)));
});

test("a stored preview points back to its order line", function (): void {
    $long = "https://example.test/files/" . str_repeat("k", 130) . "|+10000000000|https://example.test/code";
    $longSibling = "https://example.test/files/" . str_repeat("k", 130) . "|+19999999999|https://example.test/code";
    $index = \Datamoll\Provider\Internal\DisputeLines::index([LINE_A, LINE_B, $long]);
    $for = [\Datamoll\Provider\Internal\DisputeLines::class, "linesForPreview"];

    assertSame([LINE_A], $for(\Datamoll\Provider\Internal\DisputeLines::preview(LINE_A), $index));
    assertSame([LINE_B], $for("bravo_user----Pass-B----b@example.test", $index), "a preview of the ---- form");
    assertSame([$long], $for(\Datamoll\Provider\Internal\DisputeLines::preview($long), $index));
    assertSame([$long], $for(\Datamoll\Provider\Internal\DisputeLines::preview(str_replace("|", " | ", $long)), $index), "cut preview of a spaced copy");
    assertSame([], $for("something:else", $index));

    // Separators near the start: the buyer's spacing changes the cut preview itself.
    $cookie = "login:password|" . str_repeat("c", 200);
    $spaced = \Datamoll\Provider\Internal\DisputeLines::preview("login : password | " . str_repeat("c", 200));
    assertTrue($spaced !== \Datamoll\Provider\Internal\DisputeLines::preview($cookie));
    assertSame([$cookie], $for($spaced, \Datamoll\Provider\Internal\DisputeLines::index([$cookie, LINE_A])));
    assertSame([], $for("...", $index));

    $sameKey = \Datamoll\Provider\Internal\DisputeLines::index(["a:b|c", "a|b:c"]);
    assertSame(["a:b|c"], $for("a:b|c", $sameKey), "the exact preview decides between lines with one key");
    assertCountSame(2, $for("a b c", $sameKey));

    $both = \Datamoll\Provider\Internal\DisputeLines::index([$long, $longSibling]);
    assertCountSame(2, $for(\Datamoll\Provider\Internal\DisputeLines::preview($long), $both), "a cut preview both lines share stays ambiguous");
});

test("forwardDispute sends the exact order lines under a derived, repeatable id", function (): void {
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C]), 200, ["x-request-id" => "req_order"]),
        jsonResponse(disputeFor(501, [LINE_A, LINE_B]), 201, ["x-request-id" => "req_opened"]),
    ]);
    $client = forwardClient($transport);

    $result = $client->forwardDispute([
        "ticket_id" => "ticket-9",
        "external_order_id" => "shop-70",
        "reason" => " \u{3000} Buyer cannot log in  ",
        "lines" => [
            "bravo_user Pass-B | b@example.test",
            LINE_A,
            "someone:else",
            "   ",
            LINE_A,
        ],
    ]);

    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([501], $result->disputeIds());
    assertSame(
        [
            DatamollDisputeForwardResult::LINE_FORWARDED,
            DatamollDisputeForwardResult::LINE_FORWARDED,
            DatamollDisputeForwardResult::LINE_NOT_IN_ORDER,
            DatamollDisputeForwardResult::LINE_DUPLICATE,
        ],
        array_column($result->lines, "status"),
        "blank lines are dropped, the rest keep their order"
    );
    assertSame([501, 501, null, null], array_column($result->lines, "dispute_id"));
    assertSame(["req_order", "req_opened"], $result->requestIds);
    assertSame(70, $result->order["order_id"]);

    [$lookup, $create] = $transport->requests;
    assertSame("GET https://example.test/api/v1/provider/orders/by-external-id/shop-70", $lookup->method . " " . $lookup->url);
    $body = json_decode($create->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    $expectedId = "ticket-9:" . substr(hash("sha256", LINE_A . "\n" . LINE_B), 0, 16);
    assertSame([
        "order_id" => 70,
        "external_dispute_id" => $expectedId,
        "reason" => "Buyer cannot log in",
        "items" => [LINE_A, LINE_B],
    ], $body, "the order is named by the id just read, and Unicode spaces are trimmed like Datamoll trims them");
    assertSame($expectedId, $create->headers["Idempotency-Key"]);
});

test("forwardDispute validates its input before any request", function (): void {
    $transport = new MockTransport([jsonResponse(deliveredOrder([LINE_A]))]);
    $client = forwardClient($transport);

    $result = $client->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => ["not:ours"]]);
    assertSame(DatamollDisputeForwardResult::NO_MATCHING_LINES, $result->outcome);
    assertSame(["GET"], methodsOf($transport), "foreign lines are never sent");

    foreach ([[], ["  ", "\n"]] as $lines) {
        assertThrows(function () use ($client, $lines): void {
            $client->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => $lines]);
        }, InvalidArgumentException::class, "pass null to dispute the whole order");
    }
    $request = function (array $overrides, array $drop = []): array {
        $base = ["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]];
        return array_diff_key(array_merge($base, $overrides), array_flip($drop));
    };
    foreach ([
        "missing ticket" => [$request([], ["ticket_id"]), "ticket_id"],
        "both order refs" => [$request(["order_id" => 70]), "exactly one"],
        "no order ref" => [$request([], ["external_order_id"]), "exactly one"],
        "long ticket" => [$request(["ticket_id" => str_repeat("t", 201)]), "ticket_id"],
        "non-ASCII ticket" => [$request(["ticket_id" => "工单-1"]), "ticket_id"],
        "ticket with a line break" => [$request(["ticket_id" => "t\r\nX-Injected: 1"]), "ticket_id"],
        "ticket with edge spaces" => [$request(["ticket_id" => " t"]), "ticket_id"],
        "blank reason" => [$request(["reason" => " \u{3000} "]), "reason"],
        "reason not UTF-8" => [$request(["reason" => "\xff"]), "UTF-8"],
        "slash id" => [$request(["external_order_id" => "shop/70"]), "\"/\""],
        "blank external id" => [$request(["external_order_id" => " \u{3000} "]), "exactly one"],
        "long external id" => [$request(["external_order_id" => str_repeat("й", 256)]), "255 characters"],
        "line not a string" => [$request(["lines" => [1]]), "must be a string"],
        "too many lines" => [$request(["lines" => array_fill(0, 10001, "a")]), "10000"],
        "only blank lines" => [$request(["lines" => ["  ", "\n", "\u{3000}", "\x1c"]]), "pass null to dispute the whole order"],
        "lines missing" => [$request([], ["lines"]), "lines is required"],
        "typo in lines" => [$request(["line" => [LINE_A]], ["lines"]), "Unknown forwardDispute keys: line"],
        "unknown key" => [$request(["items" => [LINE_A]]), "Unknown forwardDispute keys: items"],
    ] as $label => [$bad, $message]) {
        $error = assertThrows(function () use ($client, $bad): void {
            $client->forwardDispute($bad);
        }, InvalidArgumentException::class, $message);
    }
    assertCountSame(1, $transport->requests);

    $long = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(disputeFor(502, [LINE_A]), 201)]);
    forwardClient($long)->forwardDispute(["ticket_id" => "Ticket 7", "external_order_id" => "shop-70", "reason" => str_repeat("我", 5003), "lines" => [LINE_A]]);
    $sentReason = json_decode($long->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR)["reason"];
    assertSame(str_repeat("我", 5000), $sentReason, "a long complaint is cut to 5000 characters, not refused");
});

test("forwardDispute drops the padding Datamoll drops from an order id", function (): void {
    $transport = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(disputeFor(503, [LINE_A]), 201)]);
    $result = forwardClient($transport)->forwardDispute([
        "ticket_id" => "t",
        "external_order_id" => "\u{3000} shop-70 \t",
        "reason" => "x",
        "lines" => [LINE_A, "\u{3000}"],
    ]);
    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([LINE_A], array_column($result->lines, "line"), "a line of ideographic spaces is blank, as for Datamoll");
    assertSame("https://example.test/api/v1/provider/orders/by-external-id/shop-70", $transport->requests[0]->url);
    assertSame(70, json_decode($transport->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR)["order_id"]);

    // A blank external id names no order, so order_id decides, as in Datamoll.
    $blank = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(disputeFor(504, [LINE_A]), 201)]);
    forwardClient($blank)->forwardDispute(["ticket_id" => "t", "external_order_id" => " \u{3000}", "order_id" => 70, "reason" => "x", "lines" => [LINE_A]]);
    assertSame("https://example.test/api/v1/provider/orders/70", $blank->requests[0]->url);
    $body = json_decode($blank->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertSame(70, $body["order_id"]);
    assertTrue(!array_key_exists("external_order_id", $body));

    // "\0" is not whitespace for Datamoll, so such a reason is kept as it is.
    $nul = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(disputeFor(505, [LINE_A]), 201)]);
    forwardClient($nul)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "\0", "lines" => [LINE_A]]);
    assertSame("\0", json_decode($nul->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR)["reason"]);
});

test("forwardDispute names the order by the id it read, so an order bought with only an Idempotency-Key can be disputed", function (): void {
    // Datamoll finds such an order by its key at /orders/by-external-id, but
    // POST /disputes matches external_order_id alone and would answer 404.
    $keyOnly = array_merge(deliveredOrder([LINE_A]), ["order_id" => 95, "external_order_id" => null]);
    $transport = new MockTransport([jsonResponse($keyOnly), jsonResponse(disputeFor(507, [LINE_A]), 201)]);
    $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "key-only-1", "reason" => "x", "lines" => [LINE_A]]);
    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame("https://example.test/api/v1/provider/orders/by-external-id/key-only-1", $transport->requests[0]->url);
    $body = json_decode($transport->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertSame(95, $body["order_id"]);
    assertTrue(!array_key_exists("external_order_id", $body));

    // An answer without a usable order id falls back to the caller's reference.
    $noId = array_merge(deliveredOrder([LINE_A]), ["order_id" => "95"]);
    $fallback = new MockTransport([jsonResponse($noId), jsonResponse(disputeFor(508, [LINE_A]), 201)]);
    forwardClient($fallback)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    $body = json_decode($fallback->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertSame("shop-70", $body["external_order_id"]);
    assertTrue(!array_key_exists("order_id", $body));
});

test("forwardDispute names the other dispute that already holds a line", function (): void {
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C])),
        disputeError("duplicate_dispute_account", 409, ["count" => 1]),
        disputeList([disputeFor(900, [LINE_A], "pending", "bot-dispute-1")]),
        jsonResponse(disputeFor(601, [LINE_B, LINE_C]), 201),
    ]);

    $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_C, LINE_B, LINE_A]]);

    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([601], $result->disputeIds(), "another ticket's dispute is not this ticket's");
    assertSame([
        [LINE_C, DatamollDisputeForwardResult::LINE_FORWARDED, 601],
        [LINE_B, DatamollDisputeForwardResult::LINE_FORWARDED, 601],
        [LINE_A, DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED, 900],
    ], array_map(function (array $row): array {
        return [$row["line"], $row["status"], $row["dispute_id"]];
    }, $result->lines));
    assertSame(["GET", "POST", "GET", "POST"], methodsOf($transport));
    assertSame("https://example.test/api/v1/provider/disputes?page=1&size=100", $transport->requests[2]->url);
    assertSame([[LINE_A, LINE_B, LINE_C], [LINE_B, LINE_C]], sentDisputeItems($transport));
});

test("forwarding the same ticket again finds its earlier disputes", function (): void {
    $earlier = disputeFor(501, [LINE_A, LINE_B], "pending", ownDisputeId("t-5", [LINE_A, LINE_B]));

    $superset = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C])),
        disputeError("duplicate_dispute_account", 409, ["count" => 2]),
        disputeList([$earlier]),
        jsonResponse(disputeFor(502, [LINE_C]), 201),
    ]);
    $result = forwardClient($superset)->forwardDispute(["ticket_id" => "t-5", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A, LINE_B, LINE_C]]);
    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([501, 502], $result->disputeIds());
    assertSame([501, 501, 502], array_column($result->lines, "dispute_id"));
    assertSame(array_fill(0, 3, DatamollDisputeForwardResult::LINE_FORWARDED), array_column($result->lines, "status"));

    $subset = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C])),
        disputeError("duplicate_dispute_account", 409, ["count" => 1]),
        disputeList([$earlier]),
    ]);
    $result = forwardClient($subset)->forwardDispute(["ticket_id" => "t-5", "external_order_id" => "shop-70", "reason" => "x", "lines" => ["alpha_user Pass-A | a@example.test"]]);
    assertSame(DatamollDisputeForwardResult::ALREADY_OPEN, $result->outcome);
    assertSame([501], $result->disputeIds());
    assertTrue($result->isForwarded());

    // Other tickets, even when one ticket id starts with another.
    foreach ([
        ["t", $earlier],
        ["t-5x", $earlier],
        ["t-5", disputeFor(501, [LINE_A], "pending", ownDisputeId("t-5:9", [LINE_A]))],
        ["t-5", disputeFor(501, [LINE_A], "pending", "t-5:manual")],
    ] as [$other, $held]) {
        $foreign = new MockTransport([
            jsonResponse(deliveredOrder([LINE_A, LINE_B])),
            disputeError("duplicate_dispute_account", 409, ["count" => 1]),
            disputeList([$held]),
        ]);
        $result = forwardClient($foreign)->forwardDispute(["ticket_id" => $other, "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
        assertSame(DatamollDisputeForwardResult::NOT_FORWARDED, $result->outcome, $other . " / " . $held["external_dispute_id"]);
        assertSame([[LINE_A, DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED, 501]], array_map(function (array $row): array {
            return [$row["line"], $row["status"], $row["dispute_id"]];
        }, $result->lines));
    }

    $replay = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(disputeFor(701, [LINE_A]) + ["reused_existing" => true], 200)]);
    $result = forwardClient($replay)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    assertSame(DatamollDisputeForwardResult::ALREADY_OPEN, $result->outcome);
    assertSame(["GET", "POST"], methodsOf($replay), "a replay needs no dispute list");
});

test("forwardDispute splits a refused set only when the list cannot tell", function (): void {
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C])),
        disputeError("duplicate_dispute_account", 409, ["count" => 1]),
        disputeList([]),
        disputeError("duplicate_dispute_account", 409, ["count" => 1]),
        disputeError("duplicate_dispute_account", 409, ["count" => 1]),
        jsonResponse(disputeFor(601, [LINE_B]), 201),
        jsonResponse(disputeFor(602, [LINE_C]), 201),
    ]);

    $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_C, LINE_B, LINE_A]]);

    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([602, 601, null], array_column($result->lines, "dispute_id"));
    assertSame(
        [DatamollDisputeForwardResult::LINE_FORWARDED, DatamollDisputeForwardResult::LINE_FORWARDED, DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED],
        array_column($result->lines, "status")
    );
    assertSame([[LINE_A, LINE_B, LINE_C], [LINE_A, LINE_B], [LINE_A], [LINE_B], [LINE_C]], sentDisputeItems($transport), "sorted halves, never the refused set again");

    $all = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B, LINE_C])),
        disputeError("account_already_refunded", 409, ["count" => 3]),
        disputeList([]),
    ]);
    $result = forwardClient($all)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(DatamollDisputeForwardResult::NOT_FORWARDED, $result->outcome);
    assertSame(array_fill(0, 3, DatamollDisputeForwardResult::LINE_ALREADY_REFUNDED), array_column($result->lines, "status"));
    assertSame(["GET", "POST", "GET"], methodsOf($all), "a refusal covering every line is not split");

    $foreign = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B])),
        disputeError("account_not_found", 422, ["requested_count" => 2, "matched_count" => 0, "unmatched_count" => 2]),
        disputeList([]),
    ]);
    $result = forwardClient($foreign)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(["not_accepted", "not_accepted"], array_column($result->lines, "status"));
    assertSame(["GET", "POST", "GET"], methodsOf($foreign), "no line matched: nothing to split");

    $mixed = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B])),
        disputeError("account_already_refunded", 409, ["count" => 1]),
        disputeList([disputeFor(801, [LINE_A], "resolved", "bot-2", ["refunded"])]),
        disputeError("account_not_found", 422, ["requested_count" => 1, "matched_count" => 0, "unmatched_count" => 1]),
    ]);
    $result = forwardClient($mixed)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(DatamollDisputeForwardResult::NOT_FORWARDED, $result->outcome);
    assertSame([[LINE_A, "already_refunded", 801], [LINE_B, "not_accepted", null]], array_map(function (array $row): array {
        return [$row["line"], $row["status"], $row["dispute_id"]];
    }, $result->lines));
    assertTrue(!$result->isForwarded());
});

test("forwardDispute keeps each request under Datamoll's limits", function (): void {
    $lines = [];
    for ($i = 0; $i < 1001; $i++) {
        $lines[] = sprintf("user%04d:pass|m%04d@example.test", $i, $i);
    }
    $sorted = $lines;
    sort($sorted, SORT_STRING);
    $transport = new MockTransport([
        jsonResponse(deliveredOrder($lines)),
        jsonResponse(disputeFor(901, array_slice($sorted, 0, 1000)), 201),
        jsonResponse(disputeFor(902, array_slice($sorted, 1000)), 201),
    ]);
    $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    assertSame([901, 902], $result->disputeIds());
    assertSame([1000, 1], array_map("count", sentDisputeItems($transport)));

    $cookie = function (int $i): string {
        return "user{$i}:pass|" . str_repeat(chr(97 + $i), 60000);
    };
    $big = array_map($cookie, range(0, 4));
    $transport = new MockTransport([
        jsonResponse(deliveredOrder($big)),
        jsonResponse(disputeFor(911, array_slice($big, 0, 3)), 201),
        jsonResponse(disputeFor(912, array_slice($big, 3)), 201),
    ]);
    forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => str_repeat("我", 5000), "lines" => null]);
    assertSame([3, 2], array_map("count", sentDisputeItems($transport)));
    foreach ($transport->requests as $request) {
        assertTrue(strlen($request->body ?? "") < 256 * 1024, "every body fits nginx's 256 KiB limit");
    }
});

test("forwardDispute respects the 24-hour window without losing earlier forwards", function (): void {
    $late = new MockTransport([jsonResponse(deliveredOrder([LINE_A], "-2 days")), disputeList([])]);
    $result = forwardClient($late)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    assertSame(DatamollDisputeForwardResult::WINDOW_EXPIRED, $result->outcome);
    assertSame([DatamollDisputeForwardResult::LINE_WINDOW_EXPIRED], array_column($result->lines, "status"));
    assertSame(gmdate("Y-m-d\TH:i:s\Z", strtotime("-1 day")), $result->deadlineAt);
    assertSame(["GET", "GET"], methodsOf($late), "nothing is sent after the window");

    // A retry after the window still finds what this ticket forwarded in time.
    $done = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B], "-2 days")),
        disputeList([disputeFor(501, [LINE_A], "resolved", ownDisputeId("t", [LINE_A]), ["refunded"], "-47 hours")]),
    ]);
    $result = forwardClient($done)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(DatamollDisputeForwardResult::ALREADY_OPEN, $result->outcome);
    assertSame([[LINE_A, "forwarded", 501], [LINE_B, "window_expired", null]], array_map(function (array $row): array {
        return [$row["line"], $row["status"], $row["dispute_id"]];
    }, $result->lines));

    $server = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A], "-24 hours -2 minutes")),
        disputeError("dispute_window_expired", 409, ["deadline_at" => "2026-09-29T10:00:00+00:00"]),
        disputeList([]),
    ]);
    $result = forwardClient($server)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    assertSame(DatamollDisputeForwardResult::WINDOW_EXPIRED, $result->outcome);
    assertSame("2026-09-29T10:00:00+00:00", $result->deadlineAt, "Datamoll's deadline wins");
    assertSame(["GET", "POST", "GET"], methodsOf($server), "inside the clock-skew margin Datamoll decides");
});

test("dispute times are UTC whatever the server's timezone", function (): void {
    $zone = date_default_timezone_get();
    date_default_timezone_set("Asia/Shanghai");
    try {
        // Order 20 hours old: inside the window in UTC, "past" it if read as Shanghai time.
        $recent = new MockTransport([jsonResponse(deliveredOrder([LINE_A], "-20 hours")), jsonResponse(disputeFor(1, [LINE_A]), 201)]);
        $result = forwardClient($recent)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
        assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);

        // Disputes listed without a zone: the page of disputes opened after
        // the order must not look older than the order.
        $newer = [];
        for ($id = 400; $id > 300; $id--) {
            $newer[] = disputeFor($id, ["other:line{$id}"], "pending", "x", null, "-1 hour");
        }
        $paged = new MockTransport([
            jsonResponse(deliveredOrder([LINE_A, LINE_B], "-3 hours")),
            disputeError("duplicate_dispute_account", 409, ["count" => 1]),
            disputeList($newer, 150),
            disputeList([disputeFor(300, [LINE_A], "pending", "bot-3", null, "-2 hours")], 150),
            jsonResponse(disputeFor(401, [LINE_B]), 201),
        ]);
        $result = forwardClient($paged)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
        assertSame([[LINE_A, "already_disputed", 300], [LINE_B, "forwarded", 401]], array_map(function (array $row): array {
            return [$row["line"], $row["status"], $row["dispute_id"]];
        }, $result->lines));
        assertSame(["GET", "POST", "GET", "GET", "POST"], methodsOf($paged));
    } finally {
        date_default_timezone_set($zone);
    }
});

test("the dispute list is read only back to the order", function (): void {
    $older = [];
    for ($id = 200; $id > 100; $id--) {
        $older[] = disputeFor($id, ["other:line{$id}"], "pending", "x", null, "-5 hours");
    }
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B], "-1 hour")),
        disputeError("account_already_refunded", 409, ["count" => 1]),
        disputeList($older, 5000),
        disputeError("account_already_refunded", 409, ["count" => 1]),
        jsonResponse(disputeFor(201, [LINE_B]), 201),
    ]);
    $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => null]);
    assertSame(["already_refunded", "forwarded"], array_column($result->lines, "status"));
    assertSame(["GET", "POST", "GET", "POST", "POST"], methodsOf($transport), "one page of older disputes ends the search");
});

test("forwardDispute handles orders that cannot be disputed", function (): void {
    $cases = [
        "unknown" => [jsonResponse(["error" => ["code" => "order_not_found", "message" => "Order not found", "details" => null]], 404), DatamollDisputeForwardResult::ORDER_NOT_FOUND],
        "processing" => [processingResponse(["status" => "processing"]), DatamollDisputeForwardResult::ORDER_NOT_DELIVERED],
        "rejected" => [terminalOperationResponse("order_rejected", "product_unavailable"), DatamollDisputeForwardResult::ORDER_NOT_DELIVERED],
        "cancelled" => [jsonResponse(["status" => "cancelled", "payment_status" => "refunded", "items" => []] + deliveredOrder([])), DatamollDisputeForwardResult::ORDER_NOT_DELIVERED],
        "refunded" => [jsonResponse(["payment_status" => "refunded"] + deliveredOrder([LINE_A])), DatamollDisputeForwardResult::ORDER_NOT_DELIVERED],
        "not fulfilled" => [jsonResponse(["status" => "pending"] + deliveredOrder([LINE_A])), DatamollDisputeForwardResult::ORDER_NOT_DELIVERED],
    ];
    foreach ($cases as $label => [$response, $outcome]) {
        $transport = new MockTransport([$response]);
        $result = forwardClient($transport)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
        assertSame($outcome, $result->outcome, $label);
        assertCountSame(1, $transport->requests);
        assertTrue(!$result->isForwarded(), $label);
    }

    $limited = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), jsonResponse(["error" => ["code" => "429", "message" => "Too many requests"]], 429, ["retry-after" => "5"])]);
    $error = assertThrows(function () use ($limited): void {
        forwardClient($limited)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    }, DatamollApiException::class);
    assertTrue(DatamollErrorHelper::isRetryable($error), "a rate-limited forward is retried later with the same arguments");
    assertSame(5.0, DatamollErrorHelper::getRetryAfterSeconds($error));

    $invalid = new MockTransport([jsonResponse(deliveredOrder([LINE_A])), disputeError("validation_error", 422)]);
    assertThrows(function () use ($invalid): void {
        forwardClient($invalid)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A]]);
    }, DatamollApiException::class, "validation_error");
});

test("refreshDisputes pages newest first and stops at the oldest tracked id", function (): void {
    $page = function (array $ids, int $total): TransportResponse {
        $items = [];
        foreach ($ids as $id => $status) {
            $items[] = ["id" => $id, "status" => $status, "items" => []];
        }
        return jsonResponse(["items" => $items, "total" => $total, "page" => 1, "size" => 100]);
    };
    $first = [];
    for ($id = 300; $id > 200; $id--) {
        $first[$id] = $id === 250 ? "resolved" : "pending";
    }
    $second = [];
    for ($id = 200; $id > 100; $id--) {
        $second[$id] = $id === 150 ? "rejected" : "pending";
    }
    $transport = new MockTransport([$page($first, 400), $page($second, 400)]);
    $client = forwardClient($transport);

    $result = $client->refreshDisputes([250, 150, 299, 150]);

    assertSame([250, 150], array_keys($result->final));
    assertSame([299], array_keys($result->pending));
    assertSame([], $result->missing);
    assertSame(["https://example.test/api/v1/provider/disputes?page=1&size=100", "https://example.test/api/v1/provider/disputes?page=2&size=100"], array_map(function (TransportRequest $request): string {
        return $request->url;
    }, $transport->requests));

    // 251 never existed: page 1 still reaches past it (ids can be out of
    // order within a second), page 2 is entirely older, so the scan ends.
    $odd = [];
    for ($id = 300; $id > 100; $id -= 2) {
        $odd[$id] = "pending";
    }
    $older = [];
    for ($id = 100; $id > 0; $id--) {
        $older[$id] = "pending";
    }
    $gone = new MockTransport([$page($odd, 1000), $page($older, 1000)]);
    $result = forwardClient($gone)->refreshDisputes([251], null, 5);
    assertSame([251], $result->missing);
    assertCountSame(2, $gone->requests);

    // Ids out of order at a page boundary: 250 is found on page 2 even
    // though page 1 already showed an older id.
    $boundary = $first;
    unset($boundary[250]);
    $boundary[200] = "pending";
    $next = [250 => "resolved"] + $second;
    unset($next[200]);
    assertCountSame(100, $boundary);
    assertCountSame(100, $next);
    $skew = new MockTransport([$page($boundary, 1000), $page($next, 1000)]);
    $result = forwardClient($skew)->refreshDisputes([250], null, 5);
    assertSame([250], array_keys($result->final));

    $short = new MockTransport([$page([90 => "pending"], 1000)]);
    assertSame([95], forwardClient($short)->refreshDisputes([95], null, 5)->missing, "a short page is the end of the list");

    $capped = new MockTransport([$page($first, 400)]);
    $result = forwardClient($capped)->refreshDisputes([150], null, 1);
    assertSame([150], $result->unchecked, "stopped by maxPages, check again later");
    assertSame([], $result->missing);

    $empty = new MockTransport([]);
    assertSame([], forwardClient($empty)->refreshDisputes([])->final);
    assertThrows(function () use ($empty): void {
        forwardClient($empty)->refreshDisputes([0]);
    }, InvalidArgumentException::class);
});

test("lineOutcomes maps decisions back to the partner's lines", function (): void {
    $long = "https://example.test/files/" . str_repeat("x", 150) . "|+10000000000|https://example.test/code";
    $dispute = disputeFor(801, [LINE_A, LINE_B, $long], "resolved", null, ["refunded", "rejected", "refunded"]);

    $outcomes = DatamollDisputeHelper::lineOutcomes($dispute, [
        "alpha_user Pass-A | a@example.test",
        LINE_B,
        str_replace("|", " | ", $long),
        "unknown:line",
    ]);

    assertSame(["refunded", "rejected", "refunded", "unknown"], array_column($outcomes, "status"));
    assertSame(["1.00", "0.00", "1.00", "0.00"], array_column($outcomes, "refund_amount"));
    assertSame(80100, $outcomes[0]["item_id"]);
    assertSame(142, strlen($dispute["items"][2]["submitted_preview"]), "Datamoll keeps 139 characters and an ellipsis");

    assertTrue(DatamollDisputeHelper::isFinal($dispute));
    assertTrue(!DatamollDisputeHelper::isFinal(["status" => "pending"]));
    assertSame(501, DatamollDisputeHelper::disputeIdFromTransaction(["type" => "dispute_refund", "reference_id" => "provider_dispute:501:partner_refund"]));
    assertSame(null, DatamollDisputeHelper::disputeIdFromTransaction(["type" => "purchase", "reference_id" => "provider_purchase:7"]));
    assertSame(null, DatamollDisputeHelper::disputeIdFromTransaction(["type" => "dispute_refund", "reference_id" => "provider_dispute:x"]));
});

test("bundled response decoder handles negotiated gzip and preserves correlation", function (): void {
    $body = json_encode(orderPayload(), JSON_THROW_ON_ERROR);
    foreach (["gzip", "x-gzip", " GZIP "] as $encoding) {
        $response = ResponseContentDecoder::decode(new TransportResponse(200, [
            "cOnTeNt-EnCoDiNg" => $encoding,
            "CONTENT-LENGTH" => "1",
            "X-Request-ID" => "server-gzip-id",
            "Retry-After" => "3",
        ], gzencode($body)));
        assertSame($body, $response->body);
        assertSame("server-gzip-id", $response->header("x-request-id"));
        assertSame("3", $response->header("retry-after"));
        assertSame(null, $response->header("content-encoding"));
        assertSame((string) strlen($body), $response->header("content-length"));
        assertTrue(ResponseContentDecoder::decode($response) === $response, "decoded response is not decoded twice");
    }
});

test("bundled response decoder handles wrapped raw and stacked deflate", function (): void {
    $body = json_encode(orderPayload(), JSON_THROW_ON_ERROR);
    foreach ([gzcompress($body), gzdeflate($body)] as $compressed) {
        $response = ResponseContentDecoder::decode(new TransportResponse(200, ["Content-Encoding" => "deflate"], $compressed));
        assertSame($body, $response->body);
    }
    $stacked = ResponseContentDecoder::decode(new TransportResponse(200, ["Content-Encoding" => "gzip, deflate"], gzcompress(gzencode($body))));
    assertSame($body, $stacked->body);
});

test("bundled response decoder leaves ordinary and empty responses unchanged", function (): void {
    foreach ([[], ["Content-Encoding" => "identity"]] as $headers) {
        $response = jsonResponse(orderPayload(), 200, $headers);
        assertTrue(ResponseContentDecoder::decode($response) === $response);
    }
    $empty = new TransportResponse(204, ["Content-Encoding" => "gzip"], "");
    assertTrue(ResponseContentDecoder::decode($empty) === $empty);
});

test("invalid content coding fails without exposing raw delivery", function (): void {
    foreach (["gzip", "deflate", "br", "gzip, unknown"] as $encoding) {
        $error = assertThrows(function () use ($encoding): void {
            ResponseContentDecoder::decode(new TransportResponse(200, [
                "Content-Encoding" => $encoding,
                "X-Request-ID" => "server-corrupt-id",
            ], "private-invalid-content"), "client-fallback-id");
        }, DatamollApiException::class);
        assertSame("invalid_response", $error->apiCode);
        assertSame(200, $error->statusCode);
        assertSame("server-corrupt-id", $error->requestId);
        assertSame(null, $error->responseBody);
    }
    $error = assertThrows(function (): void {
        ResponseContentDecoder::decode(new TransportResponse(200, ["Content-Encoding" => "gzip"], "bad"), "client-fallback-id");
    }, DatamollApiException::class);
    assertSame("client-fallback-id", $error->requestId);
});

test("already decoded custom transport responses are not rewritten", function (): void {
    $transport = new MockTransport([jsonResponse(orderPayload(), 200, ["Content-Encoding" => "gzip"])]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $response = $client->getOrder(1);
    assertSame("fulfilled", $response->data["status"]);
    assertSame(["login:password"], $response->data["items"]);
});

require __DIR__ . "/order_result_safety.php";
require __DIR__ . "/dispute_evidence.php";

if (PHP_VERSION_ID >= 80000) {
    require __DIR__ . "/php8_named_arguments.php";
}

$failures = 0;
foreach ($tests as [$name, $fn]) {
    try {
        $fn();
        echo "[PASS] {$name}" . PHP_EOL;
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, "[FAIL] {$name}: " . get_class($error) . " " . $error->getMessage() . PHP_EOL);
    }
}

if ($failures > 0) {
    exit(1);
}

echo count($tests) . " PHP SDK tests passed on PHP " . PHP_VERSION . PHP_EOL;
