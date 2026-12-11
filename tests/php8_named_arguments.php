<?php

declare(strict_types=1);

// Loaded by run.php on PHP 8 only: named arguments do not parse on PHP 7.4.
// These are the call styles from README and the 0.1.x releases.

use Datamoll\Provider\CreateOrderWithRecoveryOptions;
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\PollOptions;
use Datamoll\Provider\RequestOptions;
use Datamoll\Provider\Tests\MockTransport;
use Datamoll\Provider\Transport\TransportException;
use Datamoll\Provider\Transport\TransportRequest;
use Datamoll\Provider\Transport\TransportResponse;
use Datamoll\Provider\WaitForOrderOptions;

test("PHP 8 named arguments keep working for the client and every options object", function (): void {
    $transport = new MockTransport([
        new TransportException("socket closed", kind: TransportException::KIND_NETWORK),
        jsonResponse(orderPayload(21, "partner-order-named"), 200, ["x-request-id" => "req_named"]),
        jsonResponse(orderListPayload([orderSummary(1)], false, null), 200, ["x-request-id" => "req_named_page"]),
        jsonResponse(orderPayload(21, "partner-order-named"), 200, ["x-request-id" => "req_named_wait"]),
    ]);
    $client = new DatamollProviderClient(
        apiKey: "key",
        apiSecret: "secret",
        baseUrl: "https://example.test/api/v1/provider",
        defaultLanguage: "en",
        transport: $transport,
    );

    $order = $client->createOrderWithRecovery(
        ["product_id" => 5, "quantity" => 1, "external_order_id" => "partner-order-named"],
        new CreateOrderWithRecoveryOptions(maxAttempts: 1, sleep: fn (float $seconds) => null),
    );
    assertSame("req_named", $order->requestId);

    $items = [];
    $result = $client->pollOrders(
        ["limit" => 1],
        new PollOptions(
            respectRateLimit: true,
            maxRateLimitRetries: 3,
            onItem: function (array $item) use (&$items): void {
                $items[] = $item["order_id"];
            },
        ),
    );
    assertSame(1, $result->items);
    assertSame([1], $items);

    $waited = $client->waitForOrder(
        ["order_id" => 21],
        new WaitForOrderOptions(interval: 0.0, maxAttempts: 1),
    );
    assertSame("req_named_wait", $waited->requestId);

    $options = new RequestOptions(requestId: "named-request", timeout: 5.0);
    assertTrue($options == RequestOptions::fromArray(["requestId" => "named-request", "timeout" => 5.0]));

    $error = new DatamollApiException(
        statusCode: 429,
        apiCode: "rate_limited",
        message: "Too many requests",
        requestId: "req_named_error",
        retryAfter: "3",
    );
    assertSame(3.0, \Datamoll\Provider\DatamollErrorHelper::getRetryAfterSeconds($error));
    assertSame(
        ["POST", "GET", "GET", "GET"],
        array_map(fn (TransportRequest $request): string => $request->method, $transport->requests),
    );
});
