<?php

declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    exit(2);
}

// Read one existing order. Never creates a purchase or prints delivered accounts.
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\RequestOptions;

$composerAutoload = dirname(__DIR__, 3) . "/autoload.php";
require is_file($composerAutoload) ? $composerAutoload : __DIR__ . "/../autoload.php";

$options = getopt("", ["order-id:", "external-id:", "encoding:", "allow-local-http"]);
$orderId = $options["order-id"] ?? null;
$externalId = $options["external-id"] ?? null;
$encoding = $options["encoding"] ?? "gzip";
if (($orderId === null) === ($externalId === null)
    || ($orderId !== null && (!preg_match('/^[0-9]+$/D', (string) $orderId) || (int) $orderId < 1))
    || !in_array($encoding, ["gzip", "deflate", "identity"], true)) {
    fwrite(STDERR, "Usage: php diagnose_order.php --order-id=123 [--encoding=gzip|deflate|identity]\n       or --external-id=your-existing-id\n");
    exit(2);
}

$loadedFile = (new ReflectionClass(DatamollProviderClient::class))->getFileName();
$versionPath = dirname((string) $loadedFile, 2) . "/VERSION";
$report = [
    "sdk_version" => is_file($versionPath) ? trim((string) file_get_contents($versionPath)) : "unknown",
    "sdk_client_sha256" => is_file((string) $loadedFile) ? hash_file("sha256", (string) $loadedFile) : null,
    "php_version" => PHP_VERSION,
    "default_transport" => extension_loaded("curl") ? "curl" : "stream",
    "requested_encoding" => $encoding,
];

try {
    $client = DatamollProviderClient::fromArray([
        "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
        "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
        "baseUrl" => getenv("DATAMOLL_PROVIDER_BASE_URL") ?: "https://datamollcore.com/api/v1/provider",
        "timeout" => 10.0,
        "allowInsecureHttp" => isset($options["allow-local-http"]), // SDK restricts this to loopback hosts.
    ]);
    $request = RequestOptions::fromArray(["headers" => ["Accept-Encoding" => $encoding]]);
    $response = $orderId !== null
        ? $client->getOrder((int) $orderId, $request)
        : $client->getOrderByExternalId((string) $externalId, $request);
    $data = is_array($response->data) ? $response->data : [];
    $items = $data["items"] ?? null;
    $nonblank = is_array($items) && count($items) > 0;
    foreach (is_array($items) ? $items : [] as $item) {
        $nonblank = $nonblank && is_string($item) && trim($item) !== "";
    }
    $report += [
        "http_status" => $response->statusCode,
        "request_id" => $response->requestId,
        "order_id" => $data["order_id"] ?? null,
        "status" => $data["status"] ?? null,
        "payment_status" => $data["payment_status"] ?? null,
        "quantity" => $data["quantity"] ?? null,
        "received_count" => is_array($items) ? count($items) : null,
        "exact_quantity" => is_array($items) && count($items) === ($data["quantity"] ?? null),
        "all_items_nonblank" => $nonblank,
    ];
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(($report["status"] === "fulfilled" && $report["payment_status"] === "paid" && $report["exact_quantity"] && $nonblank) ? 0 : 1);
} catch (DatamollApiException $error) {
    $report += ["http_status" => $error->statusCode, "request_id" => $error->requestId, "code" => $error->apiCode];
} catch (Throwable $error) {
    // Do not print exception messages, headers, environment or response bodies.
    $report += ["code" => "local_configuration_error", "exception_class" => get_class($error)];
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
exit(1);
