<?php

declare(strict_types=1);

use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\PollOptions;

require __DIR__ . "/../vendor/autoload.php";

$datamoll = DatamollProviderClient::fromArray([
    "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
    "defaultLanguage" => "en",
]);

$result = $datamoll->pollCatalog(
    [
        "updated_since" => getenv("DATAMOLL_CATALOG_UPDATED_SINCE") ?: null,
        "limit" => 100,
        "language" => "en",
    ],
    PollOptions::fromArray([
        "onItem" => static function (array $product): void {
            echo json_encode([
                "product_id" => $product["product_id"] ?? null,
                "name" => $product["name"] ?? null,
                "stock" => $product["stock"] ?? null,
            ], JSON_THROW_ON_ERROR) . PHP_EOL;
        },
    ])
);

echo json_encode([
    "pages" => $result->pages,
    "items" => $result->items,
    "last_request_id" => $result->lastRequestId,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
