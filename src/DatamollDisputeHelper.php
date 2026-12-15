<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\DisputeLines;

/**
 * Helpers for applying Datamoll dispute decisions on the partner side.
 */
final class DatamollDisputeHelper
{
    /**
     * True once Datamoll has decided the dispute: `resolved` (with refunded
     * and possibly some rejected items) or `rejected`.
     *
     * @param array<string, mixed> $dispute
     */
    public static function isFinal(array $dispute): bool
    {
        return in_array($dispute["status"] ?? null, ["resolved", "rejected"], true);
    }

    /**
     * What happened to each forwarded line in one dispute, matched through the
     * `submitted_preview` Datamoll keeps for every item.
     *
     * status: `refunded`, `rejected`, `pending`, or `unknown` when the line is
     * not in this dispute (or two items share its 140-character preview).
     * `refund_amount` is what Datamoll credited for the line, as a decimal string.
     *
     * @param array<string, mixed> $dispute
     * @param list<string> $lines
     * @return list<array{line:string,status:string,refund_amount:string,item_id:int|null}>
     */
    public static function lineOutcomes(array $dispute, array $lines): array
    {
        $items = [];
        foreach (is_array($dispute["items"] ?? null) ? $dispute["items"] : [] as $item) {
            if (is_array($item) && isset($item["submitted_preview"]) && is_string($item["submitted_preview"])) {
                $items[] = $item;
            }
        }

        $outcomes = [];
        foreach ($lines as $line) {
            $candidates = self::itemsForLine($items, $line);
            if (count($candidates) !== 1) {
                $outcomes[] = ["line" => $line, "status" => "unknown", "refund_amount" => "0.00", "item_id" => null];
                continue;
            }

            $item = $candidates[0];
            $status = is_string($item["status"] ?? null) ? $item["status"] : "unknown";
            $outcomes[] = [
                "line" => $line,
                "status" => $status,
                "refund_amount" => $status === "refunded" ? (string) ($item["partner_refund_amount"] ?? "0.00") : "0.00",
                "item_id" => isset($item["id"]) && is_int($item["id"]) ? $item["id"] : null,
            ];
        }

        return $outcomes;
    }

    /**
     * Items whose preview is this line: exactly, or after the same spacing and
     * separator tolerance forwardDispute() applies (the preview holds the
     * delivered text, the partner may hold the buyer's copy of it).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function itemsForLine(array $items, string $line): array
    {
        $preview = DisputeLines::preview($line);
        $exact = array_values(array_filter($items, static function (array $item) use ($preview): bool {
            return $item["submitted_preview"] === $preview;
        }));
        if ($exact !== []) {
            return $exact;
        }

        return array_values(array_filter($items, static function (array $item) use ($line): bool {
            return DisputeLines::previewMatches((string) $item["submitted_preview"], $line);
        }));
    }

    /**
     * The dispute behind a `dispute_refund` balance transaction, or null for
     * any other transaction.
     *
     * @param array<string, mixed> $transaction
     */
    public static function disputeIdFromTransaction(array $transaction): ?int
    {
        if (($transaction["type"] ?? null) !== "dispute_refund") {
            return null;
        }

        $reference = is_string($transaction["reference_id"] ?? null) ? $transaction["reference_id"] : "";
        if (preg_match('/^provider_dispute:(\d+):partner_refund$/', $reference, $matches) !== 1) {
            return null;
        }

        $id = (int) $matches[1];

        return $id > 0 ? $id : null;
    }
}
