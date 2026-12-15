<?php

declare(strict_types=1);

use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollDisputeEvidence;
use Datamoll\Provider\DatamollErrorHelper;
use Datamoll\Provider\DatamollProviderClient;

require __DIR__ . "/../vendor/autoload.php";

// Run when a buyer opens a dispute on your storefront. The ticket below stands
// in for your own ticket record and the sale it belongs to.
$ticket = [
    "id" => "4512",
    "datamoll_external_order_id" => getenv("DATAMOLL_EXTERNAL_ORDER_ID") ?: "partner-order-8c1f",
    "message" => "Two of the accounts ask for a phone number at login.",
    "lines" => [
        "user1:pass1|mail1@example.com",
        "user2 pass2 | mail2@example.com",
    ],
    // Up to 3 PNG, JPEG or WebP screenshots the buyer attached, 2 MiB each.
    "screenshots" => array_filter(explode(",", getenv("DATAMOLL_DISPUTE_SCREENSHOTS") ?: "")),
];

$datamoll = DatamollProviderClient::fromArray([
    "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
]);

$request = [
    "ticket_id" => "ticket-" . $ticket["id"],
    "external_order_id" => $ticket["datamoll_external_order_id"],
    "reason" => $ticket["message"],
    "lines" => $ticket["lines"],
    "evidence" => array_map(
        static fn (string $path): array => DatamollDisputeEvidence::fromBytes((string) file_get_contents($path)),
        array_values($ticket["screenshots"])
    ),
];

try {
    try {
        $result = $datamoll->forwardDispute($request);
    } catch (DatamollApiException $error) {
        if ($error->apiCode !== "evidence_unavailable") {
            throw $error;
        }
        // Datamoll does not take screenshots now: forward the lines without them.
        unset($request["evidence"]);
        $result = $datamoll->forwardDispute($request);
    }
} catch (DatamollApiException $error) {
    if (DatamollErrorHelper::isRetryable($error)) {
        // Network, rate limit or server error: keep the ticket in a retry
        // queue and forward it again later with the same arguments.
        fwrite(STDERR, "retry later, request " . DatamollErrorHelper::getRequestId($error) . PHP_EOL);
        exit(75);
    }
    throw $error;
}

// Store per line: $row["line"], $row["status"], $row["dispute_id"].
// Print statuses only: the lines themselves are credentials.
echo json_encode([
    "outcome" => $result->outcome,
    "dispute_ids" => $result->disputeIds(),
    "line_statuses" => array_column($result->lines, "status"),
    "deadline_at" => $result->deadlineAt,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
