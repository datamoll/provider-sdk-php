<?php

declare(strict_types=1);

// Loaded by run.php. Synthetic orders only; no supplier or financial I/O.
use Datamoll\Provider\CreateOrderWithRecoveryOptions;
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollErrorHelper;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\Tests\MockTransport;
use Datamoll\Provider\Transport\TransportException;
use Datamoll\Provider\Transport\TransportResponse;
use Datamoll\Provider\WaitForOrderOptions;

function safetyOptions(array $extra = []): CreateOrderWithRecoveryOptions
{
    return CreateOrderWithRecoveryOptions::fromArray($extra + [
        "maxAttempts" => 3, "processingMaxAttempts" => 3,
        "processingInterval" => 0.0, "sleep" => noSleep(),
    ]);
}

function safetyPurchase(): array
{
    return ["product_id" => 5, "quantity" => 2, "external_order_id" => "safety-order"];
}

function safetyDelivery(array $changes = []): array
{
    return array_replace(orderPayload(99, "safety-order"), ["quantity" => 2, "items" => ["opaque-a", "opaque-b"]], $changes);
}

foreach ([200, 201, 202] as $status) {
    test("unreadable successful POST" . $status . " recovers by GET even with lookup disabled", function () use ($status): void {
        $transport = new MockTransport([
            new TransportResponse($status, ["x-request-id" => "req-corrupt", "retry-after" => "0"], "{private-truncated"),
            jsonResponse(safetyDelivery()),
        ]);
        $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
        $result = $client->createOrderWithRecovery(safetyPurchase(), safetyOptions(["lookupAfterFailure" => false]));
        assertSame(["opaque-a", "opaque-b"], $result->data["items"]);
        assertSame(["POST", "GET"], methodsOf($transport));
        assertSame("safety-order", $transport->requests[0]->headers["Idempotency-Key"]);
        assertTrue(contains($transport->requests[1]->url, "/orders/by-external-id/safety-order"));
    });
}

test("malformed GET after acceptance stays in GET recovery and preserves identity", function (): void {
    $transport = new MockTransport([
        processingResponse(),
        new TransportResponse(200, [], "{private-truncated"),
        new TransportResponse(200, [], "null"),
        jsonResponse(safetyDelivery()),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
    assertSame(["POST", "GET", "GET", "GET"], methodsOf($transport));
    assertSame($transport->requests[1]->url, $transport->requests[3]->url);
});

test("invalid compressed create result follows GET recovery without another POST", function (): void {
    $transport = new MockTransport([
        new DatamollApiException(201, "invalid_response", "Invalid response content encoding", "req-compression"),
        jsonResponse(safetyDelivery()),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
    assertSame(["POST", "GET"], methodsOf($transport));
});

test("valid JSON scalar or empty create success is resolved by bounded GET", function (): void {
    foreach (["null", "true", "42", '"text"', ""] as $body) {
        $transport = new MockTransport([new TransportResponse(201, [], $body), jsonResponse(safetyDelivery())]);
        $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
        $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
        assertSame(["POST", "GET"], methodsOf($transport));
    }
});

test("unreadable result exhausts its wait window then resumes by same-id GET", function (): void {
    $transport = new MockTransport([
        new TransportResponse(201, [], "{private-truncated"),
        new TransportResponse(200, ["x-request-id" => "req-last"], "{private-truncated"),
        new TransportResponse(200, [], "null"),
        jsonResponse(safetyDelivery()),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $error = assertThrows(function () use ($client): void {
        $client->createOrderWithRecovery(safetyPurchase(), safetyOptions(["processingMaxAttempts" => 2]));
    }, DatamollApiException::class);
    assertSame("wait_timeout", $error->apiCode);
    assertSame("invalid_response", $error->details["last_error_code"]);
    assertSame(["external_order_id" => "safety-order"], $error->details["locator"]);
    assertTrue($error->isRetryable());
    assertTrue(!DatamollErrorHelper::isFinalOrderFailure($error));
    assertSame(null, $error->responseBody);
    assertSame(null, $error->getPrevious()->responseBody);
    $final = $client->waitForOrder(["external_order_id" => "safety-order"], WaitForOrderOptions::fromArray(["maxAttempts" => 1]));
    assertSame("fulfilled", $final->data["status"]);
    assertSame(["POST", "GET", "GET", "GET"], methodsOf($transport));
});

test("an unreadable ambiguous recovery lookup enters GET-only waiting", function (): void {
    $transport = new MockTransport([
        new TransportException("lost POST"), new TransportResponse(200, [], "{bad"), jsonResponse(safetyDelivery()),
    ]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
    assertSame(["POST", "GET", "GET"], methodsOf($transport));
});

test("401 and403 after acceptance require attention without implying final failure", function (): void {
    foreach ([401 => "invalid_credentials", 403 => "access_denied"] as $status => $code) {
        $transport = new MockTransport([
            processingResponse(), jsonResponse(["error" => ["code" => $code, "message" => "Access error"]], $status),
        ]);
        $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
        $error = assertThrows(function () use ($client): void {
            $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
        }, DatamollApiException::class);
        assertTrue(!$error->isRetryable());
        assertTrue(!DatamollErrorHelper::isFinalOrderFailure($error));
        assertSame(["POST", "GET"], methodsOf($transport));
    }
});

$unsafeDeliveries = [
    "partial" => ["items" => ["opaque-a"]],
    "empty" => ["items" => []],
    "null_items" => ["items" => null],
    "duplicate" => ["items" => ["opaque-a", "opaque-a"]],
    "blank" => ["items" => ["opaque-a", " \t\r\n"]],
    "unicode_blank" => ["items" => ["opaque-a", "\u{3000}\u{00a0}"]],
    "non_string" => ["items" => ["opaque-a", 123]],
    "nested" => ["items" => ["opaque-a", ["private" => "secret"]]],
    "associative" => ["items" => [1 => "opaque-a", 2 => "opaque-b"]],
    "extra" => ["items" => ["opaque-a", "opaque-b", "opaque-c"]],
    "unpaid" => ["payment_status" => "unpaid"],
    "null_payment" => ["payment_status" => null],
    "wrong_quantity" => ["quantity" => 1],
    "string_quantity" => ["quantity" => "2"],
    "wrong_product" => ["product_id" => 6],
    "string_product" => ["product_id" => "5"],
    "wrong_external_id" => ["external_order_id" => "other-order"],
    "padded_external_id" => ["external_order_id" => " safety-order"],
    "null_external_id" => ["external_order_id" => null],
    "invalid_order_id" => ["order_id" => 0],
    "unknown_status" => ["status" => "unknown-private-value"],
    "null_status" => ["status" => null],
    "refunded_wrong_order" => ["status" => "cancelled", "payment_status" => "refunded", "external_order_id" => "other-order"],
];
foreach ($unsafeDeliveries as $name => $changes) {
    test("delivery guard refuses " . $name . " on both immediate and recovered success", function () use ($changes): void {
        foreach ([false, true] as $accepted) {
            $responses = $accepted ? [processingResponse()] : [];
            $responses[] = jsonResponse(safetyDelivery($changes), $accepted ? 200 : 201, ["x-request-id" => "req-invalid-delivery"]);
            $transport = new MockTransport($responses);
            $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
            $error = assertThrows(function () use ($client): void {
                $client->createOrderWithRecovery(safetyPurchase(), safetyOptions());
            }, DatamollApiException::class);
            assertSame("order_result_invalid", $error->apiCode);
            assertTrue($error->isRetryable());
            assertTrue(!DatamollErrorHelper::isFinalOrderFailure($error));
            assertSame("req-invalid-delivery", $error->requestId);
            assertSame(null, $error->responseBody);
            assertSame("safety-order", $error->details["external_order_id"]);
            assertTrue(!contains(json_encode($error->details), "opaque"));
            assertTrue(!contains($error->getMessage(), "unknown-private-value"));
            assertSame($accepted ? ["POST", "GET"] : ["POST"], methodsOf($transport));
        }
    });
}

test("missing required delivery fields are unresolved and never issued", function (): void {
    foreach (["payment_status", "status", "order_id", "product_id", "quantity", "items", "external_order_id"] as $field) {
        $body = safetyDelivery();
        unset($body[$field]);
        $transport = new MockTransport([jsonResponse($body, 201)]);
        $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
        $error = assertThrows(function () use ($client): void { $client->createOrderWithRecovery(safetyPurchase()); }, DatamollApiException::class);
        assertSame("order_result_invalid", $error->apiCode);
        assertTrue(!DatamollErrorHelper::isFinalOrderFailure($error));
    }
});

test("delivery guard preserves opaque bytes, numeric lines, case aliases and large quantity", function (): void {
    $items = ["001", "1", " ü|秘密 ", "\0", str_repeat("x", 65536)];
    for ($i = 0; $i < 101; $i++) { $items[] = "opaque-" . $i; }
    $payload = safetyPurchase();
    $payload["quantity"] = count($items);
    $transport = new MockTransport([jsonResponse(safetyDelivery([
        "items" => $items, "quantity" => count($items), "external_order_id" => "SAFETY-ORDER",
    ]), 201)]);
    $client = DatamollProviderClient::fromArray(["providerKey" => "key:secret", "transport" => $transport]);
    $result = $client->createOrderWithRecovery($payload);
    assertSame($items, $result->data["items"]);
    assertSame(["POST"], methodsOf($transport));
});

test("terminal failure predicate is independent of retryability and conservative on unknown errors", function (): void {
    $cases = [
        [402, "insufficient_balance", null, true], [409, "out_of_stock", null, true],
        [409, "product_unavailable", null, true], [404, "product_not_found", null, true],
        [409, "order_rejected", null, true], [409, "order_failed", null, true],
        [503, "order_timeout", ["retry" => "new_idempotency_key"], true],
        [503, "order_timeout", ["retry" => "same_idempotency_key"], false],
        [503, "order_timeout", null, false], [500, "order_rejected", null, false],
        [401, "invalid_credentials", null, false], [403, "access_denied", null, false],
        [422, "idempotency_mismatch", null, false], [422, "validation_error", null, false],
        [404, "order_not_found", null, false], [409, "order_manual_review", null, false],
        [409, "order_result_unavailable", null, false], [409, "order_state_invalid", null, false],
        [201, "invalid_response", null, false], [200, "order_result_invalid", null, false],
        [200, "order_not_delivered", null, false],
        [200, "order_not_delivered", ["status" => "cancelled", "payment_status" => "refunded"], true],
    ];
    foreach ($cases as [$status, $code, $details, $final]) {
        $error = new DatamollApiException($status, $code, "error", null, null, null, $details);
        assertSame($final, DatamollErrorHelper::isFinalOrderFailure($error), "Finality: " . $code);
    }
    assertTrue(!DatamollErrorHelper::isFinalOrderFailure(new RuntimeException("local error")));
});
