<?php

declare(strict_types=1);

use Datamoll\Provider\DatamollDisputeHelper;
use Datamoll\Provider\DatamollProviderClient;

require __DIR__ . "/../vendor/autoload.php";

// Cron job: applies Datamoll decisions to your tickets. $tracked stands in
// for your storage: Datamoll dispute id => the ticket lines forwarded into it.
$tracked = [
    501 => ["user1:pass1|mail1@example.com", "user2 pass2 | mail2@example.com"],
];

$datamoll = DatamollProviderClient::fromArray([
    "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
]);

$state = $datamoll->refreshDisputes(array_keys($tracked));
foreach ($state->final as $disputeId => $dispute) {
    foreach (DatamollDisputeHelper::lineOutcomes($dispute, $tracked[$disputeId]) as $index => $row) {
        // "refunded": Datamoll credited refund_amount to your balance, refund the buyer.
        // "rejected": tell the buyer; $dispute["admin_reason"] explains the decision.
        echo "dispute {$disputeId} line {$index}: {$row["status"]} {$row["refund_amount"]}" . PHP_EOL;
    }
}
echo "pending: " . count($state->pending) . ", missing: " . count($state->missing) . ", check later: " . count($state->unchecked) . PHP_EOL;

// Ledger: each refund arrives as a dispute_refund transaction.
$transactions = $datamoll->listTransactions(["type" => "dispute_refund", "limit" => 50]);
foreach ($transactions->data["items"] ?? [] as $transaction) {
    $disputeId = DatamollDisputeHelper::disputeIdFromTransaction($transaction);
    echo "transaction {$transaction["id"]}: dispute {$disputeId}, {$transaction["amount"]}" . PHP_EOL;
}
