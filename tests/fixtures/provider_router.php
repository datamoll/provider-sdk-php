<?php

declare(strict_types=1);

// Router for `php -S`, used by tests/transport_smoke.php. It imitates the few
// Provider API responses the transports must handle and echoes what it saw.

$path = (string) parse_url((string) ($_SERVER["REQUEST_URI"] ?? "/"), PHP_URL_PATH);
$method = (string) ($_SERVER["REQUEST_METHOD"] ?? "GET");
$requestId = (string) ($_SERVER["HTTP_X_REQUEST_ID"] ?? "");

$respond = static function (int $status, $payload, array $headers = []) use ($requestId): void {
    http_response_code($status);
    header("Content-Type: application/json");
    header("X-Request-ID: " . ($requestId !== "" ? "srv-" . $requestId : "srv-none"));
    foreach ($headers as $name => $value) {
        header($name . ": " . $value);
    }
    $body = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES);
    $encoding = (string) ($_SERVER["HTTP_ACCEPT_ENCODING"] ?? "");
    if (strpos($encoding, "gzip") !== false) {
        header("Content-Encoding: gzip");
        $body = gzencode($body);
    } elseif (strpos($encoding, "deflate") !== false) {
        header("Content-Encoding: deflate");
        $body = gzcompress($body);
    }
    header("Content-Length: " . strlen($body));
    echo $body;
};

$seen = [
    "method" => $method,
    "query" => (string) ($_SERVER["QUERY_STRING"] ?? ""),
    "provider_key" => (string) ($_SERVER["HTTP_X_PROVIDER_KEY"] ?? ""),
    "idempotency_key" => (string) ($_SERVER["HTTP_IDEMPOTENCY_KEY"] ?? ""),
    "content_type" => (string) ($_SERVER["CONTENT_TYPE"] ?? $_SERVER["HTTP_CONTENT_TYPE"] ?? ""),
    "user_agent" => (string) ($_SERVER["HTTP_USER_AGENT"] ?? ""),
    "accept_encoding" => (string) ($_SERVER["HTTP_ACCEPT_ENCODING"] ?? ""),
    "body" => (string) file_get_contents("php://input"),
];

$order = static function (string $externalOrderId, string $status) use ($seen): array {
    return [
        "order_id" => 77,
        "external_order_id" => $externalOrderId,
        "status" => $status,
        "payment_status" => "paid",
        "product_id" => 5,
        "quantity" => 1,
        "unit_price" => "1.00",
        "total_amount" => "1.00",
        "currency" => "USD",
        "items" => ["login:password"],
        "created_at" => "2026-09-29T00:00:00Z",
        "reused_existing" => false,
        "seen" => $seen,
    ];
};

switch (true) {
    case $method === "GET" && $path === "/api/v1/provider/balance":
        $respond(200, ["partner_id" => 7, "balance" => "100.00", "currency" => "USD", "seen" => $seen], [
            "RateLimit-Limit" => "120",
            "RateLimit-Remaining" => "119",
            "RateLimit-Reset" => "60",
        ]);
        return true;

    case $method === "POST" && $path === "/api/v1/provider/orders":
        $body = json_decode($seen["body"], true);
        $externalOrderId = is_array($body) ? (string) ($body["external_order_id"] ?? "") : "";
        if (in_array($externalOrderId, ["smoke-202", "smoke-gzip-202", "smoke-corrupt-get", "smoke-auth-get"], true)) {
            $respond(202, ["error" => ["code" => "order_processing", "message" => "Order was accepted"]], ["Retry-After" => "0"]);
            return true;
        }
        if ($externalOrderId === "smoke-malformed-post") {
            $respond(201, "{private-truncated");
            return true;
        }
        if ($externalOrderId === "smoke-bad-encoding-post") {
            http_response_code(201);
            header("Content-Encoding: gzip");
            header("X-Request-ID: srv-bad-encoding-post");
            echo "private-invalid-gzip";
            return true;
        }
        if ($externalOrderId === "smoke-invalid-delivery") {
            $respond(201, array_replace($order($externalOrderId, "fulfilled"), ["items" => []]));
            return true;
        }
        $respond(201, $order($externalOrderId, "fulfilled"));
        return true;

    case $method === "GET" && strpos($path, "/api/v1/provider/orders/by-external-id/") === 0:
        $externalOrderId = rawurldecode(substr($path, strlen("/api/v1/provider/orders/by-external-id/")));
        if ($externalOrderId === "smoke-corrupt-get") {
            $respond(200, "{private-truncated");
            return true;
        }
        if ($externalOrderId === "smoke-auth-get") {
            $respond(401, ["error" => ["code" => "invalid_credentials", "message" => "Invalid credentials"]]);
            return true;
        }
        $respond(200, $order($externalOrderId, "fulfilled"));
        return true;

    case $method === "GET" && $path === "/api/v1/provider/products/415":
        http_response_code(200);
        header("Content-Type: application/json");
        header("Content-Encoding: gzip");
        header("X-Request-ID: srv-corrupt");
        echo "not-a-gzip-body";
        return true;

    case $method === "GET" && $path === "/api/v1/provider/products/404":
        $respond(404, ["error" => ["code" => "product_not_found", "message" => "Product not found"]]);
        return true;

    case $method === "GET" && $path === "/api/v1/provider/products/502":
        http_response_code(502);
        header("Content-Type: text/html");
        echo "<html>Bad gateway</html>";
        return true;

    case $method === "GET" && $path === "/api/v1/provider/products/429":
        $respond(429, ["error" => ["code" => "rate_limited", "message" => "Too many requests"]], ["Retry-After" => "7"]);
        return true;

    case $method === "GET" && $path === "/api/v1/provider/products/1":
        usleep(2500000);
        $respond(200, ["product_id" => 1]);
        return true;
}

$respond(404, ["error" => ["code" => "not_found", "message" => "Unknown smoke route " . $method . " " . $path]]);
return true;
