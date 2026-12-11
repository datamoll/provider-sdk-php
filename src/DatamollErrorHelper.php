<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class DatamollErrorHelper
{
    /**
     * IMF-fixdate from RFC 7231. Spelled out because the DATE_RFC7231 constant
     * is deprecated since PHP 8.5.
     */
    private const HTTP_DATE_FORMAT = "D, d M Y H:i:s \\G\\M\\T";

    /**
     * Codes after which the order may still complete (or was never sent):
     * transport failures, rate limits, processing, manual review and a lookup
     * that could not read a finished order.
     */
    private const NOT_FINAL_CODES = [
        "timeout",
        "network_error",
        "rate_limited",
        "order_processing",
        "order_processing_pending",
        "order_manual_review",
        "order_result_unavailable",
        "invalid_response",
        "order_result_invalid",
        "wait_timeout",
    ];

    public static function isDatamollApiException(Throwable $error): bool
    {
        return $error instanceof DatamollApiException;
    }

    public static function isRetryable(Throwable $error): bool
    {
        if (!$error instanceof DatamollApiException) {
            return false;
        }

        // "Will not be charged later": this identifier is spent, so repeating it
        // can never succeed. A new purchase needs a new external_order_id.
        if ($error->apiCode === "order_timeout" && self::detail($error, "retry") === "new_idempotency_key") {
            return false;
        }

        // The order is not final yet and may still complete, so checking again
        // later with the same identifier is the only safe move.
        return in_array($error->apiCode, self::NOT_FINAL_CODES, true)
            || $error->statusCode === 429
            || $error->statusCode >= 500;
    }

    /**
     * An authoritative refusal/undeliverable result in an order workflow.
     * A false result means unresolved or technical attention, even when
     * isRetryable() is false (for example an authentication error on lookup).
     * This does not authorize a local buyer refund or a replacement purchase.
     */
    public static function isFinalOrderFailure(Throwable $error): bool
    {
        if (!$error instanceof DatamollApiException) {
            return false;
        }
        if ($error->apiCode === "order_timeout") {
            return $error->statusCode === 503 && self::detail($error, "retry") === "new_idempotency_key";
        }
        if ($error->apiCode === "order_not_delivered") {
            return $error->statusCode >= 200 && $error->statusCode < 300
                && (self::detail($error, "status") === "cancelled"
                    || self::detail($error, "payment_status") === "refunded");
        }

        $statuses = [
            "insufficient_balance" => [402],
            "out_of_stock" => [409],
            "product_unavailable" => [404, 409],
            "product_not_found" => [404],
            "order_rejected" => [409],
            "order_failed" => [409],
        ];

        return isset($statuses[$error->apiCode])
            && in_array($error->statusCode, $statuses[$error->apiCode], true);
    }

    /**
     * @return mixed
     */
    private static function detail(DatamollApiException $error, string $name)
    {
        return is_array($error->details) && array_key_exists($name, $error->details) ? $error->details[$name] : null;
    }

    public static function getRequestId(Throwable $error): ?string
    {
        return $error instanceof DatamollApiException ? $error->requestId : null;
    }

    public static function getRetryAfterSeconds(Throwable $error, float $fallback = 0.0): float
    {
        if (!$error instanceof DatamollApiException || $error->retryAfter === null) {
            return $fallback;
        }

        $retryAfter = trim($error->retryAfter);
        if ($retryAfter === "") {
            return $fallback;
        }

        if (is_numeric($retryAfter)) {
            $seconds = (float) $retryAfter;
            return $seconds >= 0.0 ? $seconds : $fallback;
        }

        // An HTTP-date is always GMT; without an explicit zone PHP would read it
        // in the server's default timezone (for example Asia/Shanghai).
        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $retryAfter, new DateTimeZone("UTC"));
        if ($date === false) {
            $timestamp = strtotime($retryAfter);
            if ($timestamp === false) {
                return $fallback;
            }

            return max(0.0, (float) $timestamp - time());
        }

        return max(0.0, (float) $date->getTimestamp() - time());
    }
}
