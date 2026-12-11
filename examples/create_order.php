<?php

declare(strict_types=1);

use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollErrorHelper;
use Datamoll\Provider\DatamollProviderClient;

$composerAutoload = dirname(__DIR__, 3) . "/autoload.php";
require is_file($composerAutoload) ? $composerAutoload : __DIR__ . "/../autoload.php";

// Persist this id in your local order BEFORE calling Datamoll. Re-running the
// example must recover that purchase, rather than generate another identity.
$externalOrderId = getenv("DATAMOLL_LOCAL_ORDER_ID");
if (!is_string($externalOrderId) || trim($externalOrderId) === "") {
    fwrite(STDERR, "Set DATAMOLL_LOCAL_ORDER_ID to the persisted local order identity before running this purchasing example.\n");
    exit(2);
}

$datamoll = DatamollProviderClient::fromArray([
    "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
    "defaultLanguage" => "en",
]);

try {
    $order = $datamoll->createOrderWithRecovery([
        "product_id" => 5,
        "quantity" => 1,
        "external_order_id" => $externalOrderId,
    ]);

    echo json_encode([
        "order_id" => $order->data["order_id"] ?? null,
        "status" => $order->data["status"] ?? null,
        "request_id" => $order->requestId,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (DatamollApiException $error) {
    fwrite(STDERR, json_encode([
        "code" => $error->apiCode,
        "request_id" => DatamollErrorHelper::getRequestId($error),
        "retryable" => DatamollErrorHelper::isRetryable($error),
        "final_order_failure" => DatamollErrorHelper::isFinalOrderFailure($error),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
    exit(1);
}
