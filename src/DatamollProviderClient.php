<?php

declare(strict_types=1);

namespace Datamoll\Provider;

use Datamoll\Provider\Internal\ConstructorArguments;
use Datamoll\Provider\Internal\DisputeLines;
use Datamoll\Provider\Internal\Evidence;
use Datamoll\Provider\Transport\CurlTransport;
use Datamoll\Provider\Transport\StreamTransport;
use Datamoll\Provider\Transport\TransportException;
use Datamoll\Provider\Transport\TransportInterface;
use Datamoll\Provider\Transport\TransportRequest;
use Datamoll\Provider\Transport\TransportResponse;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

final class DatamollProviderClient
{
    private const DEFAULT_BASE_URL = "https://datamollcore.com/api/v1/provider";
    private const DEFAULT_TIMEOUT = 30.0;
    private const DEFAULT_USER_AGENT = "datamoll-provider-sdk-php/0.4.1";
    private const DEFAULT_MAX_PAGES_PER_CYCLE = 1000;
    private const DEFAULT_RATE_LIMIT_RETRY_DELAY = 60.0;
    /** Datamoll accepts disputes for 24 hours after delivery. */
    private const DISPUTE_WINDOW_SECONDS = 86400;
    /** Clock skew allowance: only an order older than this is refused locally. */
    private const DISPUTE_WINDOW_GRACE_SECONDS = 300;
    private const DISPUTE_PAGE_SIZE = 100;
    /** Pages of the dispute list read to find the disputes of one order. */
    private const DISPUTE_LIST_MAX_PAGES = 10;
    /** Lines Datamoll accepts in one dispute. */
    private const DISPUTE_MAX_ITEMS = 1000;
    /** Encoded lines per request, under the API's 256 KiB request body limit. */
    private const DISPUTE_MAX_ITEM_BYTES = 196608;
    /** Lines one forwardDispute() call takes. */
    private const FORWARD_MAX_LINES = 10000;
    /** Longest credential line Datamoll accepts, in UTF-8 bytes. */
    private const DISPUTE_LINE_MAX_BYTES = 65536;
    private const DISPUTE_REASON_MAX_CHARACTERS = 5000;
    private const DISPUTE_TICKET_MAX_BYTES = 200;
    private const LANGUAGES = ["ru", "en", "vi", "zh"];
    private const PROTECTED_HEADERS = [
        "accept",
        "content-type",
        "host",
        "idempotency-key",
        "user-agent",
        "x-provider-key",
        "x-request-id",
    ];

    private string $baseUrl;
    private string $providerKey;
    private float $timeout;
    private string $userAgent;
    private ?string $defaultLanguage;
    private TransportInterface $transport;

    public function __construct(
        ?string $apiKey = null,
        ?string $apiSecret = null,
        ?string $providerKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        float $timeout = self::DEFAULT_TIMEOUT,
        string $userAgent = self::DEFAULT_USER_AGENT,
        ?string $defaultLanguage = null,
        bool $allowInsecureHttp = false,
        ?TransportInterface $transport = null
    ) {
        $this->baseUrl = self::normalizeBaseUrl($baseUrl, $allowInsecureHttp);
        $this->providerKey = self::resolveProviderKey($apiKey, $apiSecret, $providerKey);
        $this->timeout = self::positiveFiniteNumber($timeout, "timeout");
        $this->userAgent = self::requireNonEmptyString($userAgent, "userAgent");
        $this->defaultLanguage = self::normalizeLanguage($defaultLanguage);
        $this->transport = $transport ?? self::defaultTransport();
    }

    /**
     * PHP 7.4-friendly alternative to named arguments: keys are the
     * constructor parameter names, omitted keys keep their defaults.
     *
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        return new self(...ConstructorArguments::fromArray(self::class, $options));
    }

    public function getBalance(?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/balance", [], $options);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listCategories(array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/categories", $this->withDefaultLanguage($params), $options);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listCatalog(array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/catalog", $this->withDefaultLanguage($params), $options);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function getProduct(int $productId, array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        self::positiveInt($productId, "productId");

        return $this->get("/products/" . rawurlencode((string) $productId), $this->withDefaultLanguage($params), $options);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listOrders(array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/orders", $params, $options);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createOrder(array $data, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::validateOrderPayload($data);
        $idempotencyKey = ($options !== null ? $options->idempotencyKey : null) ?? ($data["external_order_id"] ?? null);

        return $this->post(
            "/orders",
            $data,
            self::replaceIdempotencyKey($options, is_string($idempotencyKey) ? $idempotencyKey : null)
        );
    }

    /**
     * Creates an order and returns it only once it is delivered.
     *
     * HTTP 202 `order_processing`, and a lookup that finds the order still
     * processing, are waited out for up to `processingTimeout` seconds.
     *
     * `DatamollErrorHelper::isFinalOrderFailure()` identifies authoritative
     * refusal/undeliverable results. Other errors keep the original order
     * unresolved, even when isRetryable() is false (auth/access/configuration
     * failures need attention before another lookup). Never refund or replace
     * the purchase identity from a technical read failure.
     *
     * An order Datamoll cancelled or refunded is thrown as
     * `order_not_delivered` rather than returned.
     *
     * @param array<string, mixed> $data
     */
    public function createOrderWithRecovery(array $data, ?CreateOrderWithRecoveryOptions $options = null): DatamollApiResponse
    {
        self::validateOrderPayload($data);
        $options ??= new CreateOrderWithRecoveryOptions();
        $externalOrderId = self::requireNonEmptyString($data["external_order_id"] ?? null, "external_order_id");
        self::assertExternalOrderIdAddressable($externalOrderId);
        $maxAttempts = self::positiveInt($options->maxAttempts, "maxAttempts");
        $retryDelay = self::nonNegativeNumber($options->retryDelay, "retryDelay");
        $lookupDelay = self::nonNegativeNumber($options->lookupDelay, "lookupDelay");
        $processingOptions = new WaitForOrderOptions(
            null,
            $options->requestId,
            $options->timeout,
            $options->headers,
            self::nonNegativeNumber($options->processingTimeout, "processingTimeout"),
            self::nonNegativeNumber($options->processingInterval, "processingInterval"),
            $options->processingMaxAttempts === null
                ? null
                : self::positiveInt($options->processingMaxAttempts, "processingMaxAttempts"),
            null,
            $options->sleep
        );
        $locator = ["external_order_id" => $externalOrderId];
        $payload = $data;
        $payload["external_order_id"] = $externalOrderId;
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $response = null;
            $processing = null;
            try {
                $response = $this->createOrder(
                    $payload,
                    $options->toRequestOptions($options->idempotencyKey ?? $externalOrderId)
                );
            } catch (DatamollApiException $error) {
                if (self::isOrderProcessingError($error) || self::isUnreadableSuccess($error)) {
                    $processing = $error;
                } elseif (self::isOrderStalledError($error) || !DatamollErrorHelper::isRetryable($error)) {
                    throw $error;
                } else {
                    $lastError = $error;
                }
            }

            if ($processing !== null) {
                return self::requireDelivered($this->waitUntilOrderReady($locator, $processingOptions, $processing), $payload);
            }
            if ($response !== null) {
                return self::requireDelivered($this->finalOrderOrWait($locator, $processingOptions, $response), $payload);
            }

            // A rate-limited POST never reached the purchase, so a lookup would
            // only spend quota.
            if ($options->lookupAfterFailure && $lastError->statusCode !== 429) {
                $this->sleep($lookupDelay, $options->sleep);

                $processing = null;
                try {
                    $recovered = $this->getOrderByExternalId($externalOrderId, $options->toRequestOptions());
                } catch (DatamollApiException $error) {
                    $recovered = null;
                    if (self::isOrderProcessingError($error) || self::isUnreadableSuccess($error)) {
                        $processing = $error;
                    } elseif (
                        self::isOrderStalledError($error)
                        || (!self::isOrderNotFoundError($error) && !DatamollErrorHelper::isRetryable($error))
                    ) {
                        throw $error;
                    }
                }

                if ($processing !== null) {
                    return self::requireDelivered($this->waitUntilOrderReady($locator, $processingOptions, $processing), $payload);
                }
                if ($recovered !== null) {
                    return self::requireDelivered($this->finalOrderOrWait($locator, $processingOptions, $recovered), $payload);
                }
            }

            if ($attempt < $maxAttempts) {
                $this->sleep(DatamollErrorHelper::getRetryAfterSeconds($lastError, $retryDelay), $options->sleep);
            }
        }

        if ($lastError instanceof DatamollApiException) {
            throw $lastError;
        }

        throw new DatamollApiException(0, "recovery_failed", "Datamoll order recovery failed without an API error", null);
    }

    public function getOrder(int $orderId, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::positiveInt($orderId, "orderId");

        return $this->get("/orders/" . rawurlencode((string) $orderId), [], $options);
    }

    public function getOrderByExternalId(string $externalOrderId, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::requireNonEmptyString($externalOrderId, "externalOrderId");
        self::assertExternalOrderIdAddressable($externalOrderId);

        return $this->get("/orders/by-external-id/" . rawurlencode($externalOrderId), [], $options);
    }

    public function getOrderByIdempotency(string $idempotencyKey, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::requireNonEmptyString($idempotencyKey, "idempotencyKey");

        return $this->get("/orders/by-idempotency", ["idempotency_key" => $idempotencyKey], $options);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listTransactions(array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/transactions", $params, $options);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createDispute(array $data, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::validateDisputePayload($data);
        $idempotencyKey = ($options !== null ? $options->idempotencyKey : null) ?? ($data["external_dispute_id"] ?? null);
        if (is_string($idempotencyKey) && strlen($idempotencyKey) > 255) {
            throw new InvalidArgumentException("Datamoll dispute idempotency key must be at most 255 bytes.");
        }

        return $this->post(
            "/disputes",
            $data,
            self::replaceIdempotencyKey($options, is_string($idempotencyKey) ? $idempotencyKey : null)
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listDisputes(array $params = [], ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->get("/disputes", $params, $options);
    }

    public function getDispute(int $disputeId, ?RequestOptions $options = null): DatamollApiResponse
    {
        self::positiveInt($disputeId, "disputeId");

        return $this->get("/disputes/" . rawurlencode((string) $disputeId), [], $options);
    }

    /**
     * One of your screenshots of a dispute (`1..evidence_count`). Show it to
     * buyers only as a picture, never as HTML.
     *
     * @return DatamollApiResponse<DatamollDisputeEvidenceFile>
     */
    public function getDisputeEvidence(int $disputeId, int $position, ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->readEvidence("evidence", $disputeId, $position, $options);
    }

    /**
     * One of the operator's screenshots of the decision
     * (`1..reply_evidence_count`), available while the decision's reason is
     * shown to you (`admin_reason` is not null). Show it to buyers only as a
     * picture, never as HTML.
     *
     * @return DatamollApiResponse<DatamollDisputeEvidenceFile>
     */
    public function getDisputeReplyEvidence(int $disputeId, int $position, ?RequestOptions $options = null): DatamollApiResponse
    {
        return $this->readEvidence("reply-evidence", $disputeId, $position, $options);
    }

    /**
     * Forwards a buyer's complaint about Datamoll goods to Datamoll as one or
     * more disputes, so a partner storefront can hand its disputes over from a
     * single call.
     *
     * $request keys:
     * - `ticket_id` (required): the partner's own dispute or ticket id, up to
     *   200 visible ASCII characters. Forwarding the same ticket again is
     *   safe: lines already forwarded under it come back as forwarded, with
     *   their dispute, and nothing is opened twice.
     * - `external_order_id` or `order_id` (exactly one): the Datamoll order the
     *   goods came from. Surrounding whitespace is dropped, as Datamoll does.
     * - `reason` (required): the buyer's complaint; text beyond 5000
     *   characters is cut off.
     * - `lines` (required): the disputed credential lines as the buyer or the
     *   storefront has them, at most 10000. Spacing and field separators may
     *   differ from the delivered text; lines from other orders or suppliers
     *   are skipped. Pass null to dispute every line of the order.
     * - `evidence` (optional): up to 3 screenshots, each built with
     *   DatamollDisputeEvidence::fromBytes(). Every Datamoll dispute this call
     *   opens carries them; each request with them counts toward Datamoll's
     *   60 disputes with screenshots an hour. A dispute Datamoll already has
     *   keeps its pictures: forwarding again never adds or replaces them.
     *
     * Unknown keys are rejected, so a typo cannot open a whole-order dispute.
     *
     * Lines that already have a Datamoll dispute or refund are reported instead
     * of blocking the rest. Retryable errors (network, 429, 5xx) are thrown;
     * calling again with the same arguments continues where the previous call
     * stopped.
     *
     * @param array<string, mixed> $request
     */
    public function forwardDispute(array $request, ?RequestOptions $options = null): DatamollDisputeForwardResult
    {
        // A typo such as "line" must never turn into a whole-order dispute.
        $unknown = array_diff(array_keys($request), ["ticket_id", "external_order_id", "order_id", "reason", "lines", "evidence"]);
        if ($unknown !== []) {
            throw new InvalidArgumentException("Unknown forwardDispute keys: " . implode(", ", $unknown) . ".");
        }
        if (!array_key_exists("lines", $request)) {
            throw new InvalidArgumentException("lines is required: pass a list of lines, or null to dispute the whole order.");
        }
        $ticketId = self::requireNonEmptyString($request["ticket_id"] ?? null, "ticket_id");
        if (
            strlen($ticketId) > self::DISPUTE_TICKET_MAX_BYTES
            || preg_match('/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/D', $ticketId) !== 1
        ) {
            throw new InvalidArgumentException(
                "ticket_id must be at most 200 visible ASCII characters without leading or trailing spaces."
            );
        }
        $reason = self::disputeReason($request["reason"] ?? null);
        $orderReference = self::disputeOrderReference($request);
        $lines = self::forwardDisputeLines($request);
        $evidence = Evidence::check($request["evidence"] ?? null);
        $readOptions = new RequestOptions(
            null,
            null,
            $options !== null ? $options->timeout : null,
            $options !== null ? $options->headers : null
        );

        try {
            $orderResponse = isset($orderReference["order_id"])
                ? $this->getOrder($orderReference["order_id"], $readOptions)
                : $this->getOrderByExternalId($orderReference["external_order_id"], $readOptions);
        } catch (DatamollApiException $error) {
            if (self::isOrderNotFoundError($error)) {
                return self::forwardResult(DatamollDisputeForwardResult::ORDER_NOT_FOUND, $lines ?? [], DatamollDisputeForwardResult::LINE_NOT_IN_ORDER, null, null, [$error->requestId]);
            }
            if (
                self::isOrderProcessingError($error)
                || self::isOrderStalledError($error)
                || in_array($error->apiCode, ["order_rejected", "order_failed"], true)
            ) {
                return self::forwardResult(DatamollDisputeForwardResult::ORDER_NOT_DELIVERED, $lines ?? [], DatamollDisputeForwardResult::LINE_NOT_IN_ORDER, null, null, [$error->requestId]);
            }
            throw $error;
        }

        if (!is_array($orderResponse->data)) {
            throw $this->invalidResponse("Datamoll order response must be a JSON object", $orderResponse);
        }
        $order = $orderResponse->data;
        $orderSummary = [
            "order_id" => isset($order["order_id"]) && is_int($order["order_id"]) ? $order["order_id"] : null,
            "external_order_id" => isset($order["external_order_id"]) && is_string($order["external_order_id"]) ? $order["external_order_id"] : null,
            "created_at" => isset($order["created_at"]) && is_string($order["created_at"]) ? $order["created_at"] : null,
        ];
        // Name the order by the id Datamoll just returned: the lookup by
        // external_order_id also finds an order created with only an
        // Idempotency-Key, while POST /disputes matches external_order_id alone.
        if ($orderSummary["order_id"] !== null) {
            $orderReference = ["order_id" => $orderSummary["order_id"]];
        }
        $orderLines = [];
        foreach (is_array($order["items"] ?? null) ? $order["items"] : [] as $item) {
            if (is_string($item) && !DisputeLines::isBlank($item)) {
                $orderLines[] = $item;
            }
        }
        $orderLines = array_values(array_unique($orderLines));
        $delivered = ($order["status"] ?? null) === "fulfilled"
            && in_array($order["payment_status"] ?? "paid", ["paid", null], true)
            && $orderLines !== [];
        if (!$delivered) {
            return self::forwardResult(DatamollDisputeForwardResult::ORDER_NOT_DELIVERED, $lines ?? [], DatamollDisputeForwardResult::LINE_NOT_IN_ORDER, $orderSummary, null, [$orderResponse->requestId]);
        }

        $orderCreatedAt = self::utcTimestamp($orderSummary["created_at"]);
        $deadlineAt = $orderCreatedAt !== null ? gmdate("Y-m-d\TH:i:s\Z", $orderCreatedAt + self::DISPUTE_WINDOW_SECONDS) : null;

        if ($lines === null) {
            $report = [];
            foreach ($orderLines as $orderLine) {
                $report[] = ["line" => $orderLine, "status" => "matched", "matched" => $orderLine];
            }
        } else {
            $report = DisputeLines::match($lines, $orderLines);
        }
        $candidates = [];
        foreach ($report as $row) {
            if ($row["matched"] !== null) {
                $candidates[] = $row["matched"];
            }
        }
        if ($candidates === []) {
            $rows = [];
            foreach ($report as $row) {
                $rows[] = ["line" => $row["line"], "status" => $row["status"], "dispute_id" => null];
            }

            return new DatamollDisputeForwardResult(DatamollDisputeForwardResult::NO_MATCHING_LINES, [], $rows, $orderSummary, $deadlineAt, self::requestIdList([$orderResponse->requestId]));
        }

        sort($candidates, SORT_STRING);
        $state = [
            "disputes" => [],
            "created" => false,
            "line_status" => [],
            "line_dispute" => [],
            // Past the window (with a margin for clock skew) nothing is sent.
            "window_expired" => $orderCreatedAt !== null
                && time() > $orderCreatedAt + self::DISPUTE_WINDOW_SECONDS + self::DISPUTE_WINDOW_GRACE_SECONDS,
            "deadline_at" => $deadlineAt,
            "request_ids" => [$orderResponse->requestId],
            "evidence" => $evidence !== null && $evidence !== [] ? $evidence : null,
        ];

        // The usual case costs one request per 1000 lines.
        $conflicts = [];
        foreach (self::disputeChunks($candidates) as $chunk) {
            if ($state["window_expired"]) {
                break;
            }
            $conflict = $this->sendDisputeSet($orderReference, $ticketId, $reason, $chunk, $options, $state);
            if ($conflict !== null && $conflict["code"] !== "dispute_window_expired") {
                $conflicts[] = [$chunk, $conflict];
            }
        }

        // Datamoll refused some lines, or the window is over: only now is it
        // worth reading which lines it already holds, and under which dispute.
        if (self::unresolvedLines($candidates, $state) !== []) {
            $known = $orderSummary["order_id"] !== null
                ? self::disputedLines(
                    $this->orderDisputes($orderSummary["order_id"], $orderCreatedAt, $readOptions, $state["request_ids"]),
                    $orderLines,
                    $ticketId
                )
                : [];
            foreach (self::unresolvedLines($candidates, $state) as $line) {
                if (!isset($known[$line])) {
                    continue;
                }
                $dispute = $known[$line]["dispute"];
                $state["line_dispute"][$line] = $dispute["id"];
                if ($known[$line]["own"]) {
                    $state["line_status"][$line] = DatamollDisputeForwardResult::LINE_FORWARDED;
                    $state["disputes"][$dispute["id"]] = $dispute;
                } else {
                    $state["line_status"][$line] = $known[$line]["refunded"]
                        ? DatamollDisputeForwardResult::LINE_ALREADY_REFUNDED
                        : DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED;
                }
            }
            foreach ($conflicts as [$chunk, $conflict]) {
                $rest = self::unresolvedLines($chunk, $state);
                if ($rest !== []) {
                    // Nothing learned about this set: split it without sending it again.
                    $this->forwardDisputeSet($orderReference, $ticketId, $reason, $rest, $options, $state, $rest === $chunk ? $conflict : null);
                }
            }
            foreach (self::unresolvedLines($candidates, $state) as $line) {
                $state["line_status"][$line] = $state["window_expired"]
                    ? DatamollDisputeForwardResult::LINE_WINDOW_EXPIRED
                    : DatamollDisputeForwardResult::LINE_NOT_ACCEPTED;
            }
        }

        $rows = [];
        foreach ($report as $row) {
            $matched = $row["matched"];
            $rows[] = [
                "line" => $row["line"],
                "status" => $matched === null ? $row["status"] : $state["line_status"][$matched],
                "dispute_id" => $matched === null ? null : ($state["line_dispute"][$matched] ?? null),
            ];
        }

        if ($state["created"]) {
            $outcome = DatamollDisputeForwardResult::OPENED;
        } elseif ($state["disputes"] !== []) {
            $outcome = DatamollDisputeForwardResult::ALREADY_OPEN;
        } elseif ($state["window_expired"]) {
            $outcome = DatamollDisputeForwardResult::WINDOW_EXPIRED;
        } else {
            $outcome = DatamollDisputeForwardResult::NOT_FORWARDED;
        }

        return new DatamollDisputeForwardResult(
            $outcome,
            array_values($state["disputes"]),
            $rows,
            $orderSummary,
            $state["deadline_at"],
            self::requestIdList($state["request_ids"])
        );
    }

    /**
     * Current state of disputes the partner tracks, for a cron job. Lists
     * disputes newest first and stops once every tracked id is found or a
     * whole page is older than the oldest tracked id, so it costs about one
     * request per 100 disputes opened since then.
     *
     * @param list<int> $disputeIds
     */
    public function refreshDisputes(array $disputeIds, ?RequestOptions $options = null, int $maxPages = 20): DatamollDisputeRefreshResult
    {
        self::positiveInt($maxPages, "maxPages");
        $wanted = [];
        foreach ($disputeIds as $disputeId) {
            if (!is_int($disputeId) || $disputeId < 1) {
                throw new InvalidArgumentException("disputeIds must be positive integers.");
            }
            $wanted[$disputeId] = true;
        }
        if ($wanted === []) {
            return new DatamollDisputeRefreshResult([], [], [], [], []);
        }

        $oldestWanted = min(array_keys($wanted));
        $found = [];
        $requestIds = [];
        $scanComplete = false;
        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->listDisputes(["page" => $page, "size" => self::DISPUTE_PAGE_SIZE], $options);
            $requestIds[] = $response->requestId;
            $items = is_array($response->data) ? ($response->data["items"] ?? null) : null;
            if (!is_array($items) || !self::isList($items)) {
                throw $this->invalidResponse("Datamoll dispute list must contain an items list", $response);
            }

            // Datamoll lists by creation time, so ids of disputes opened in the
            // same second may come out of order: only a page that is entirely
            // older than the oldest tracked id proves it is not further down.
            $newestOnPage = null;
            foreach ($items as $dispute) {
                if (!is_array($dispute) || !isset($dispute["id"]) || !is_int($dispute["id"])) {
                    continue;
                }
                $newestOnPage = $newestOnPage === null ? $dispute["id"] : max($newestOnPage, $dispute["id"]);
                if (isset($wanted[$dispute["id"]])) {
                    $found[$dispute["id"]] = $dispute;
                }
            }

            $total = is_int($response->data["total"] ?? null) ? $response->data["total"] : null;
            if (
                count($found) === count($wanted)
                || ($newestOnPage !== null && $newestOnPage < $oldestWanted)
                || count($items) < self::DISPUTE_PAGE_SIZE
                || ($total !== null && $page * self::DISPUTE_PAGE_SIZE >= $total)
            ) {
                $scanComplete = true;
                break;
            }
        }

        $final = [];
        $pending = [];
        $missing = [];
        $unchecked = [];
        foreach (array_keys($wanted) as $disputeId) {
            if (!isset($found[$disputeId])) {
                if ($scanComplete) {
                    $missing[] = $disputeId;
                } else {
                    $unchecked[] = $disputeId;
                }
                continue;
            }
            if (DatamollDisputeHelper::isFinal($found[$disputeId])) {
                $final[$disputeId] = $found[$disputeId];
            } else {
                $pending[$disputeId] = $found[$disputeId];
            }
        }

        return new DatamollDisputeRefreshResult(
            $final,
            $pending,
            $missing,
            $unchecked,
            array_values(array_filter($requestIds, "is_string"))
        );
    }

    /**
     * Polls one order until it is final. Throws a retryable `wait_timeout`
     * error when the order is still not final after `totalTimeout` seconds or
     * `maxAttempts` lookups; its `details` describe the last observation.
     *
     * @param array<string, mixed> $locator
     */
    public function waitForOrder(array $locator, ?WaitForOrderOptions $options = null): DatamollApiResponse
    {
        return $this->waitUntilOrderReady($locator, $options ?? new WaitForOrderOptions(), null);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function pollCatalog(array $params = [], ?PollOptions $options = null): DatamollPollResult
    {
        return $this->pollPaginated($params, $options ?? new PollOptions(), fn (array $query, RequestOptions $requestOptions) => $this->listCatalog($query, $requestOptions));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function pollOrders(array $params = [], ?PollOptions $options = null): DatamollPollResult
    {
        return $this->pollPaginated($params, $options ?? new PollOptions(), fn (array $query, RequestOptions $requestOptions) => $this->listOrders($query, $requestOptions));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function pollTransactions(array $params = [], ?PollOptions $options = null): DatamollPollResult
    {
        return $this->pollPaginated($params, $options ?? new PollOptions(), fn (array $query, RequestOptions $requestOptions) => $this->listTransactions($query, $requestOptions));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get(string $path, array $query, ?RequestOptions $options): DatamollApiResponse
    {
        return $this->request("GET", $path, $query, null, $options);
    }

    private function readEvidence(string $kind, int $disputeId, int $position, ?RequestOptions $options): DatamollApiResponse
    {
        self::positiveInt($disputeId, "disputeId");
        self::positiveInt($position, "position");
        if ($position > Evidence::MAX_EVIDENCE) {
            throw new InvalidArgumentException("position must be 1, 2 or 3.");
        }

        return $this->request(
            "GET",
            "/disputes/" . rawurlencode((string) $disputeId) . "/" . $kind . "/" . $position,
            [],
            null,
            $options,
            true
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $body, ?RequestOptions $options): DatamollApiResponse
    {
        return $this->request("POST", $path, [], $body, $options);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body JSON body; null sends no body
     * @param bool $picture the answer is a dispute screenshot, not JSON
     */
    private function request(
        string $method,
        string $path,
        array $query,
        ?array $body,
        ?RequestOptions $options,
        bool $picture = false
    ): DatamollApiResponse {
        $options ??= new RequestOptions();
        $requestId = self::optionalNonEmptyString($options->requestId, "requestId") ?? self::createRequestId();
        $timeout = self::positiveFiniteNumber($options->timeout ?? $this->timeout, "timeout");
        $idempotencyKey = self::optionalNonEmptyString($options->idempotencyKey, "idempotencyKey");
        $hasBody = $body !== null;
        $encodedBody = null;

        if ($hasBody) {
            $encodedBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        $request = new TransportRequest(
            $method,
            $this->buildUrl($path, $query),
            $this->buildHeaders(
                $requestId,
                $idempotencyKey,
                $hasBody,
                $options->headers,
                $picture ? implode(", ", Evidence::IMAGE_TYPES) . ", application/json" : "application/json"
            ),
            $encodedBody,
            $timeout
        );

        try {
            $response = $this->transport->send($request);
        } catch (TransportException $error) {
            $code = $error->kind === TransportException::KIND_TIMEOUT ? "timeout" : "network_error";
            $message = $code === "timeout"
                ? "Datamoll request timed out after {$timeout}s"
                : "Datamoll network request failed";

            throw new DatamollApiException(0, $code, $message, $requestId, null, null, null, $error);
        }

        $responseRequestId = $response->header("x-request-id") ?? $requestId;
        if ($picture && $response->statusCode >= 200 && $response->statusCode < 400) {
            return self::evidenceResponse($response, $responseRequestId);
        }
        $payload = $this->readJson($response, $responseRequestId);

        if (
            $response->statusCode >= 400
            || $response->statusCode === 0
            || self::isOrderProcessingResponse($response->statusCode, $payload)
        ) {
            throw $this->buildApiException($response, $responseRequestId, $payload);
        }

        return new DatamollApiResponse(
            $payload,
            $response->statusCode,
            $responseRequestId,
            new DatamollRateLimitInfo(
                $response->header("ratelimit-limit"),
                $response->header("ratelimit-remaining"),
                $response->header("ratelimit-reset"),
                $response->header("retry-after")
            )
        );
    }

    /**
     * @param array<string, mixed> $locator
     */
    private function getOrderByLocator(array $locator, RequestOptions $options): DatamollApiResponse
    {
        if (array_key_exists("order_id", $locator) && $locator["order_id"] !== null && $locator["order_id"] !== "") {
            return $this->getOrder((int) $locator["order_id"], $options);
        }

        if (array_key_exists("external_order_id", $locator) && $locator["external_order_id"] !== null && $locator["external_order_id"] !== "") {
            return $this->getOrderByExternalId((string) $locator["external_order_id"], $options);
        }

        return $this->getOrderByIdempotency((string) $locator["idempotency_key"], $options);
    }

    /**
     * One dispute request for one set of lines. Returns null when Datamoll
     * opened the dispute or returned the one it already had for this set;
     * otherwise why it refused the set, with how many of its lines caused
     * that when Datamoll says so.
     *
     * @param array{external_order_id?:string,order_id?:int} $orderReference
     * @param list<string> $set sorted exact order lines
     * @param array<string, mixed> $state
     * @return array{code:string,count:int|null}|null
     */
    private function sendDisputeSet(
        array $orderReference,
        string $ticketId,
        string $reason,
        array $set,
        ?RequestOptions $options,
        array &$state
    ): ?array {
        $disputeKey = DisputeLines::disputeId($ticketId, $set);
        try {
            $response = $this->createDispute(
                $orderReference
                    + ["external_dispute_id" => $disputeKey, "reason" => $reason, "items" => $set]
                    + ($state["evidence"] !== null ? ["evidence" => $state["evidence"]] : []),
                new RequestOptions(
                    $disputeKey,
                    null,
                    $options !== null ? $options->timeout : null,
                    $options !== null ? $options->headers : null
                )
            );
        } catch (DatamollApiException $error) {
            $state["request_ids"][] = $error->requestId;
            $details = is_array($error->details) ? $error->details : [];
            switch ($error->apiCode) {
                case "dispute_window_expired":
                    $state["window_expired"] = true;
                    if (is_string($details["deadline_at"] ?? null)) {
                        $state["deadline_at"] = $details["deadline_at"];
                    }

                    return ["code" => $error->apiCode, "count" => null];
                case "duplicate_dispute_account":
                case "duplicate_pending_dispute":
                case "account_already_refunded":
                    return ["code" => $error->apiCode, "count" => is_int($details["count"] ?? null) ? $details["count"] : null];
                case "account_not_found":
                    return ["code" => $error->apiCode, "count" => is_int($details["unmatched_count"] ?? null) ? $details["unmatched_count"] : null];
            }
            throw $error;
        }

        $state["request_ids"][] = $response->requestId;
        if (!is_array($response->data) || !isset($response->data["id"]) || !is_int($response->data["id"])) {
            throw $this->invalidResponse("Datamoll dispute response must contain an id", $response);
        }
        $dispute = $response->data;
        $state["disputes"][$dispute["id"]] = $dispute;
        if ($response->statusCode === 201 && ($dispute["reused_existing"] ?? false) !== true) {
            $state["created"] = true;
        }
        foreach ($set as $line) {
            $state["line_status"][$line] = DatamollDisputeForwardResult::LINE_FORWARDED;
            $state["line_dispute"][$line] = $dispute["id"];
        }

        return null;
    }

    /**
     * Sends a set of lines Datamoll may partly refuse. A refusal only says how
     * many lines caused it, so the set is split in halves until they are
     * isolated and the other lines still reach Datamoll. The split is
     * deterministic, which keeps repeated forwards idempotent.
     *
     * @param array{external_order_id?:string,order_id?:int} $orderReference
     * @param list<string> $set sorted exact order lines
     * @param array<string, mixed> $state
     * @param array{code:string,count:int|null}|null $knownConflict the refusal
     *   this exact set already got, so it is not sent again
     */
    private function forwardDisputeSet(
        array $orderReference,
        string $ticketId,
        string $reason,
        array $set,
        ?RequestOptions $options,
        array &$state,
        ?array $knownConflict = null
    ): void {
        $conflict = $state["window_expired"]
            ? ["code" => "dispute_window_expired", "count" => null]
            : ($knownConflict ?? $this->sendDisputeSet($orderReference, $ticketId, $reason, $set, $options, $state));
        if ($conflict === null) {
            return;
        }

        $lineStatus = [
            "dispute_window_expired" => DatamollDisputeForwardResult::LINE_WINDOW_EXPIRED,
            "duplicate_dispute_account" => DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED,
            "duplicate_pending_dispute" => DatamollDisputeForwardResult::LINE_ALREADY_DISPUTED,
            "account_already_refunded" => DatamollDisputeForwardResult::LINE_ALREADY_REFUNDED,
            "account_not_found" => DatamollDisputeForwardResult::LINE_NOT_ACCEPTED,
        ][$conflict["code"]];
        if (
            count($set) === 1
            || $conflict["code"] === "dispute_window_expired"
            || $conflict["count"] === count($set)
        ) {
            foreach ($set as $line) {
                $state["line_status"][$line] = $lineStatus;
            }
            return;
        }

        $half = (int) ceil(count($set) / 2);
        $this->forwardDisputeSet($orderReference, $ticketId, $reason, array_slice($set, 0, $half), $options, $state);
        $this->forwardDisputeSet($orderReference, $ticketId, $reason, array_slice($set, $half), $options, $state);
    }

    /**
     * The partner's Datamoll disputes on one order. A dispute can only follow
     * its order, so the list (newest first) is read back to the order's
     * creation, at most DISPUTE_LIST_MAX_PAGES pages.
     *
     * @param list<string|null> $requestIds
     * @return list<array<string, mixed>>
     */
    private function orderDisputes(int $orderId, ?int $orderCreatedAt, RequestOptions $options, array &$requestIds): array
    {
        $found = [];
        for ($page = 1; $page <= self::DISPUTE_LIST_MAX_PAGES; $page++) {
            $response = $this->listDisputes(["page" => $page, "size" => self::DISPUTE_PAGE_SIZE], $options);
            $requestIds[] = $response->requestId;
            $items = is_array($response->data) ? ($response->data["items"] ?? null) : null;
            if (!is_array($items) || !self::isList($items)) {
                throw $this->invalidResponse("Datamoll dispute list must contain an items list", $response);
            }

            $reachesOrder = false;
            foreach ($items as $dispute) {
                if (!is_array($dispute)) {
                    continue;
                }
                if (($dispute["order_id"] ?? null) === $orderId) {
                    $found[] = $dispute;
                }
                $createdAt = self::utcTimestamp($dispute["created_at"] ?? null);
                // Timestamps are whole seconds: allow for rounding.
                if ($orderCreatedAt === null || $createdAt === null || $createdAt >= $orderCreatedAt - 2) {
                    $reachesOrder = true;
                }
            }

            $total = is_array($response->data) && is_int($response->data["total"] ?? null) ? $response->data["total"] : null;
            if (
                !$reachesOrder
                || count($items) < self::DISPUTE_PAGE_SIZE
                || ($total !== null && $page * self::DISPUTE_PAGE_SIZE >= $total)
            ) {
                break;
            }
        }

        return $found;
    }

    /**
     * Order lines that already sit in one of these disputes, found through the
     * `submitted_preview` Datamoll keeps for each item. An item counts only
     * when it points to exactly one order line; a dispute of this ticket wins
     * over another one.
     *
     * @param list<array<string, mixed>> $disputes
     * @param list<string> $orderLines
     * @return array<string, array{dispute:array<string, mixed>,own:bool,refunded:bool}>
     */
    private static function disputedLines(array $disputes, array $orderLines, string $ticketId): array
    {
        $index = DisputeLines::index($orderLines);
        $known = [];
        foreach ($disputes as $dispute) {
            if (!isset($dispute["id"]) || !is_int($dispute["id"]) || !is_array($dispute["items"] ?? null)) {
                continue;
            }
            $externalId = $dispute["external_dispute_id"] ?? null;
            $own = is_string($externalId)
                && preg_match('/^' . preg_quote($ticketId, "/") . ':[0-9a-f]{16}$/D', $externalId) === 1;
            foreach ($dispute["items"] as $item) {
                if (!is_array($item) || !is_string($item["submitted_preview"] ?? null)) {
                    continue;
                }
                $lines = DisputeLines::linesForPreview($item["submitted_preview"], $index);
                if (count($lines) !== 1 || (isset($known[$lines[0]]) && ($known[$lines[0]]["own"] || !$own))) {
                    continue;
                }
                $known[$lines[0]] = [
                    "dispute" => $dispute,
                    "own" => $own,
                    "refunded" => ($item["status"] ?? null) === "refunded",
                ];
            }
        }

        return $known;
    }

    /**
     * Lines of $lines that have no outcome yet.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $state
     * @return list<string>
     */
    private static function unresolvedLines(array $lines, array $state): array
    {
        $unresolved = [];
        foreach ($lines as $line) {
            if (!isset($state["line_status"][$line])) {
                $unresolved[] = $line;
            }
        }

        return $unresolved;
    }

    /**
     * Splits sorted lines into request-sized sets: at most DISPUTE_MAX_ITEMS
     * lines and DISPUTE_MAX_ITEM_BYTES of encoded JSON each.
     *
     * @param list<string> $lines
     * @return list<list<string>>
     */
    private static function disputeChunks(array $lines): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;
        foreach ($lines as $line) {
            $size = DisputeLines::encodedSize($line);
            if ($chunk !== [] && (count($chunk) >= self::DISPUTE_MAX_ITEMS || $bytes + $size > self::DISPUTE_MAX_ITEM_BYTES)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $line;
            $bytes += $size;
        }
        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * Unix time of a Datamoll timestamp. Dispute timestamps come without a
     * zone and are UTC, so they are never read in the server's default zone.
     *
     * @param mixed $value
     */
    private static function utcTimestamp($value): ?int
    {
        if (!is_string($value) || trim($value) === "") {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone("UTC")))->getTimestamp();
        } catch (Exception $error) {
            return null;
        }
    }

    /**
     * @param mixed $value
     */
    private static function disputeReason($value): string
    {
        if (!is_string($value) || DisputeLines::isBlank($value)) {
            throw new InvalidArgumentException("reason must be a non-empty string.");
        }
        $reason = $value;
        if (self::characterCount($reason) === null) {
            throw new InvalidArgumentException("reason must be valid UTF-8 text.");
        }
        // Datamoll trims Unicode whitespace too (a bare ideographic space is no reason).
        $reason = DisputeLines::strip($reason);
        if ($reason === "") {
            throw new InvalidArgumentException("reason must be a non-empty string.");
        }
        if (self::characterCount($reason) > self::DISPUTE_REASON_MAX_CHARACTERS) {
            preg_match_all('/./us', $reason, $characters);
            $reason = (string) preg_replace('/' . DisputeLines::WHITESPACE . '+$/u', "", implode("", array_slice($characters[0], 0, self::DISPUTE_REASON_MAX_CHARACTERS)));
        }

        return $reason;
    }

    /** Characters in UTF-8 text, or null when it is not UTF-8. */
    private static function characterCount(string $text): ?int
    {
        $count = preg_match_all('/./us', $text);

        return $count === false ? null : $count;
    }

    /**
     * @param list<string|null> $requestIds
     * @return list<string>
     */
    private static function requestIdList(array $requestIds): array
    {
        return array_values(array_filter($requestIds, "is_string"));
    }

    /**
     * @param array<string, mixed> $request
     * @return array{external_order_id?:string,order_id?:int}
     */
    private static function disputeOrderReference(array $request): array
    {
        $externalOrderId = $request["external_order_id"] ?? null;
        if (is_string($externalOrderId)) {
            // Datamoll trims the id both when it looks the order up and when it
            // stores the dispute, so a padded copy of the id is the same order.
            $externalOrderId = DisputeLines::strip($externalOrderId);
        }
        $hasExternal = $externalOrderId !== null && $externalOrderId !== "";
        $hasOrderId = isset($request["order_id"]);
        if ($hasExternal === $hasOrderId) {
            throw new InvalidArgumentException("Provide exactly one of external_order_id or order_id.");
        }
        if ($hasOrderId) {
            if (!is_int($request["order_id"]) || $request["order_id"] < 1) {
                throw new InvalidArgumentException("order_id must be a positive integer.");
            }

            return ["order_id" => $request["order_id"]];
        }

        if (!is_string($externalOrderId)) {
            throw new InvalidArgumentException("external_order_id must be a non-empty string.");
        }
        self::assertExternalOrderIdAddressable($externalOrderId);
        if (self::characterCount($externalOrderId) === null || self::characterCount($externalOrderId) > 255) {
            throw new InvalidArgumentException("external_order_id must be UTF-8 text of at most 255 characters.");
        }

        return ["external_order_id" => $externalOrderId];
    }

    /**
     * @param array<string, mixed> $request
     * @return list<string>|null null disputes the whole order
     */
    private static function forwardDisputeLines(array $request): ?array
    {
        if (!array_key_exists("lines", $request) || $request["lines"] === null) {
            return null;
        }

        $lines = $request["lines"];
        if (!is_array($lines) || !self::isList($lines) || count($lines) > self::FORWARD_MAX_LINES) {
            throw new InvalidArgumentException("lines must be a list with at most 10000 entries, or null for the whole order.");
        }

        $clean = [];
        foreach ($lines as $line) {
            if (!is_string($line)) {
                throw new InvalidArgumentException("Each dispute line must be a string.");
            }
            if (!DisputeLines::isBlank($line)) {
                $clean[] = $line;
            }
        }
        // An empty list would make Datamoll dispute the whole order.
        if ($clean === []) {
            throw new InvalidArgumentException("lines must contain at least one non-empty line; pass null to dispute the whole order.");
        }

        return $clean;
    }

    /**
     * @param list<string> $lines
     * @param array{order_id:int|null,external_order_id:string|null,created_at:string|null}|null $order
     * @param list<string|null> $requestIds
     */
    private static function forwardResult(
        string $outcome,
        array $lines,
        string $lineStatus,
        ?array $order,
        ?string $deadlineAt,
        array $requestIds
    ): DatamollDisputeForwardResult {
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = ["line" => $line, "status" => $lineStatus, "dispute_id" => null];
        }

        return new DatamollDisputeForwardResult(
            $outcome,
            [],
            $rows,
            $order,
            $deadlineAt,
            array_values(array_filter($requestIds, "is_string"))
        );
    }

    /**
     * Returns a final order as is; waits out an order that is still processing.
     *
     * @param array<string, mixed> $locator
     */
    private function finalOrderOrWait(array $locator, WaitForOrderOptions $options, DatamollApiResponse $response): DatamollApiResponse
    {
        if (!is_array($response->data)) {
            return $this->waitUntilOrderReady(
                $locator,
                $options,
                $this->invalidResponse("Datamoll order response must be a JSON object", $response)
            );
        }
        if (self::isOrderReady($response->data)) {
            return $response;
        }

        return $this->waitUntilOrderReady($locator, $options, null, $response);
    }

    /**
     * The one polling loop behind waitForOrder() and the processing phase of
     * createOrderWithRecovery(). Every pause, including a long Retry-After, is
     * capped by the time left, so the whole wait stays within totalTimeout
     * plus one lookup.
     *
     * @param array<string, mixed> $locator
     */
    private function waitUntilOrderReady(
        array $locator,
        WaitForOrderOptions $options,
        ?DatamollApiException $processing,
        ?DatamollApiResponse $notReady = null
    ): DatamollApiResponse {
        self::assertSingleOrderLocator($locator);
        $totalTimeout = self::nonNegativeNumber($options->totalTimeout, "totalTimeout");
        $interval = self::nonNegativeNumber($options->interval, "interval");
        $maxAttempts = $options->maxAttempts === null ? PHP_INT_MAX : self::positiveInt($options->maxAttempts, "maxAttempts");
        $isReady = is_callable($options->isReady) ? $options->isReady : [self::class, "isOrderReady"];
        $deadline = microtime(true) + $totalTimeout;
        $lastError = $processing;
        $lastResponse = $notReady;
        $nextDelay = $processing !== null
            ? DatamollErrorHelper::getRetryAfterSeconds($processing, $interval)
            : ($notReady !== null ? $interval : 0.0);
        $attempts = 0;

        while (true) {
            $delay = min($nextDelay, max(0.0, $deadline - microtime(true)));
            if ($delay > 0.0) {
                $this->sleep($delay, $options->sleep);
            }

            $attempts++;
            try {
                $response = $this->getOrderByLocator($locator, $options->toRequestOptions());
                if (!is_array($response->data)) {
                    throw $this->invalidResponse("Datamoll order response must be a JSON object", $response);
                }
                if ($isReady($response->data)) {
                    return $response;
                }

                $lastResponse = $response;
                $lastError = null;
                $nextDelay = $interval;
            } catch (DatamollApiException $error) {
                // Manual review is not final, but it will not resolve within a
                // polling window either, so report it at once.
                if (
                    self::isOrderStalledError($error)
                    || (!self::isOrderNotFoundError($error) && !DatamollErrorHelper::isRetryable($error))
                ) {
                    throw $error;
                }

                $lastError = $error;
                $nextDelay = DatamollErrorHelper::getRetryAfterSeconds($error, $interval);
            }

            if ($attempts >= $maxAttempts || microtime(true) >= $deadline) {
                break;
            }
        }

        throw self::waitTimeout($locator, $attempts, $lastError, $lastResponse);
    }

    /**
     * @param array<string, mixed> $locator
     */
    private static function waitTimeout(
        array $locator,
        int $attempts,
        ?DatamollApiException $lastError,
        ?DatamollApiResponse $lastResponse
    ): DatamollApiException {
        $orderStatus = null;
        if ($lastError === null && $lastResponse !== null && is_array($lastResponse->data)) {
            $status = $lastResponse->data["status"] ?? null;
            $orderStatus = is_string($status) ? $status : null;
        }
        $progress = $lastError !== null && is_array($lastError->details) ? $lastError->details : [];

        $details = [
            "locator" => $locator,
            "attempts" => $attempts,
            "last_status_code" => $lastError !== null
                ? $lastError->statusCode
                : ($lastResponse !== null ? $lastResponse->statusCode : null),
            "last_error_code" => $lastError !== null ? $lastError->apiCode : null,
            "last_order_status" => $orderStatus,
            "requested_quantity" => $progress["requested_quantity"] ?? null,
            "delivered_quantity" => $progress["delivered_quantity"] ?? null,
        ];

        return new DatamollApiException(
            0,
            "wait_timeout",
            "Datamoll order is not final yet; it may still complete. Keep the local order pending and check it again later with the same identifier.",
            $lastError !== null ? $lastError->requestId : ($lastResponse !== null ? $lastResponse->requestId : null),
            $lastError !== null ? $lastError->retryAfter : null,
            null,
            $details,
            $lastError
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param callable(array<string, mixed>, RequestOptions): DatamollApiResponse $listPage
     */
    private function pollPaginated(array $params, PollOptions $options, callable $listPage): DatamollPollResult
    {
        $maxCycles = self::positiveInt($options->maxCycles, "maxCycles");
        $maxPagesPerCycle = self::positiveInt($options->maxPagesPerCycle ?: self::DEFAULT_MAX_PAGES_PER_CYCLE, "maxPagesPerCycle");
        $interval = self::nonNegativeNumber($options->interval, "interval");
        $maxRateLimitRetries = self::nonNegativeInt($options->maxRateLimitRetries, "maxRateLimitRetries");
        $maxRateLimitSleep = self::nonNegativeNumber($options->maxRateLimitSleep, "maxRateLimitSleep");
        $rateLimitMinRemaining = self::nonNegativeInt($options->rateLimitMinRemaining, "rateLimitMinRemaining");
        $result = new DatamollPollResult();
        $result->startedAt = gmdate("Y-m-d\TH:i:s\Z");

        for ($cycle = 0; $cycle < $maxCycles; $cycle++) {
            $query = $params;
            $reachedEnd = false;

            for ($pageIndex = 0; $pageIndex < $maxPagesPerCycle; $pageIndex++) {
                while (true) {
                    try {
                        $page = $listPage($query, $options->toRequestOptions());
                        break;
                    } catch (DatamollApiException $error) {
                        if (
                            !$this->shouldRetryRateLimit($error, $options->respectRateLimit)
                            || $result->rateLimitRetries >= $maxRateLimitRetries
                        ) {
                            throw $error;
                        }

                        $delay = DatamollErrorHelper::getRetryAfterSeconds($error, self::DEFAULT_RATE_LIMIT_RETRY_DELAY);
                        if ($delay > $maxRateLimitSleep) {
                            throw $error;
                        }

                        $result->rateLimitRetries++;
                        $this->sleepForPollRateLimit(
                            $result,
                            "retry-after",
                            $delay,
                            $result->rateLimitRetries,
                            $error->requestId,
                            null,
                            $error,
                            $options->onRateLimit,
                            $options->sleep
                        );
                    }
                }

                if (!is_array($page->data)) {
                    throw $this->invalidResponse("Datamoll paginated response must be a JSON object", $page);
                }

                $result->pages++;
                $result->lastRequestId = $page->requestId;
                if (is_callable($options->onPage)) {
                    ($options->onPage)($page);
                }

                $items = $page->data["items"] ?? [];
                if ($items === null) {
                    $items = [];
                }
                if (!is_array($items) || !self::isList($items)) {
                    throw $this->invalidResponse("Datamoll paginated response items must be a list", $page);
                }

                foreach ($items as $item) {
                    $result->items++;
                    if (is_callable($options->onItem)) {
                        ($options->onItem)($item, $page);
                    }
                }

                $rawHasMore = $page->data["has_more"] ?? null;
                if (!in_array($rawHasMore, [null, true, false], true)) {
                    throw $this->invalidResponse("Datamoll paginated response has_more must be a boolean", $page);
                }

                $hasMore = $rawHasMore === true;
                $nextAfterId = self::normalizeNullableInt($page->data["next_after_id"] ?? null);
                $result->nextAfterId = $nextAfterId;

                if ($hasMore && $nextAfterId === null) {
                    throw $this->invalidResponse("Datamoll paginated response has_more=true requires next_after_id", $page);
                }

                if (is_callable($options->onCheckpoint)) {
                    ($options->onCheckpoint)($result, $page);
                }

                if (!$hasMore) {
                    $reachedEnd = true;
                    break;
                }

                $query["after_id"] = $nextAfterId;

                if ($options->respectRateLimit) {
                    $delay = self::rateLimitResetDelay($page->rateLimit, $rateLimitMinRemaining);
                    if ($delay !== null) {
                        if ($delay > $maxRateLimitSleep) {
                            throw new DatamollApiException(
                                0,
                                "rate_limit_sleep_exceeded",
                                "Datamoll polling rate-limit reset delay {$delay}s exceeds maxRateLimitSleep",
                                $page->requestId,
                            );
                        }

                        $this->sleepForPollRateLimit(
                            $result,
                            "reset",
                            $delay,
                            $result->rateLimitSleeps + 1,
                            $page->requestId,
                            $page->rateLimit,
                            null,
                            $options->onRateLimit,
                            $options->sleep
                        );
                    }
                }
            }

            if (!$reachedEnd) {
                throw new DatamollApiException(
                    0,
                    "pagination_limit_exceeded",
                    "Datamoll polling exceeded {$maxPagesPerCycle} pages in one cycle",
                    $result->lastRequestId,
                );
            }

            $result->cycles++;

            if ($cycle + 1 < $maxCycles) {
                $this->sleep($interval, $options->sleep);
            }
        }

        $result->stoppedReason = "completed";
        $result->finishedAt = gmdate("Y-m-d\TH:i:s\Z");
        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function withDefaultLanguage(array $params): array
    {
        if ((!isset($params["language"]) || $params["language"] === null || $params["language"] === "") && $this->defaultLanguage !== null) {
            $params["language"] = $this->defaultLanguage;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildUrl(string $path, array $query): string
    {
        $normalizedPath = strpos($path, "/") === 0 ? $path : "/" . $path;
        $filteredQuery = [];

        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (!is_string($key) || $key === "") {
                throw new InvalidArgumentException("Datamoll query parameter names must be non-empty strings.");
            }

            $filteredQuery[$key] = self::normalizeQueryValue($value, $key);
        }

        $queryString = http_build_query($filteredQuery, "", "&", PHP_QUERY_RFC3986);

        return $this->baseUrl . $normalizedPath . ($queryString !== "" ? "?" . $queryString : "");
    }

    /**
     * @param array<string, string>|null $extra
     * @return array<string, string>
     */
    private function buildHeaders(
        string $requestId,
        ?string $idempotencyKey,
        bool $hasBody,
        ?array $extra,
        string $accept = "application/json"
    ): array
    {
        $headers = [];
        foreach ($extra ?? [] as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException("Datamoll extra headers must be string key/value pairs.");
            }

            if (in_array(strtolower($name), self::PROTECTED_HEADERS, true)) {
                continue;
            }

            self::assertSafeHeader($name, $value);
            $headers[$name] = $value;
        }

        $headers["Accept"] = $accept;
        $headers["X-Provider-Key"] = $this->providerKey;
        $headers["X-Request-ID"] = $requestId;
        $headers["User-Agent"] = $this->userAgent;

        if ($hasBody) {
            $headers["Content-Type"] = "application/json";
        }

        if ($idempotencyKey !== null) {
            $headers["Idempotency-Key"] = $idempotencyKey;
        }

        return $headers;
    }

    /**
     * A screenshot download, accepted only as one of the three picture types.
     *
     * @return DatamollApiResponse<DatamollDisputeEvidenceFile>
     */
    private static function evidenceResponse(TransportResponse $response, ?string $requestId): DatamollApiResponse
    {
        $declared = strtolower(trim(explode(";", (string) $response->header("content-type"))[0]));
        if (!in_array($declared, Evidence::IMAGE_TYPES, true) || Evidence::imageType($response->body) !== $declared) {
            throw new DatamollApiException(
                $response->statusCode,
                "invalid_response",
                "Datamoll screenshot response must be a PNG, JPEG or WebP picture",
                $requestId,
                null,
                null
            );
        }

        return new DatamollApiResponse(
            new DatamollDisputeEvidenceFile($declared, $response->body),
            $response->statusCode,
            $requestId,
            new DatamollRateLimitInfo(
                $response->header("ratelimit-limit"),
                $response->header("ratelimit-remaining"),
                $response->header("ratelimit-reset"),
                $response->header("retry-after")
            )
        );
    }

    /**
     * @return mixed
     */
    private function readJson(TransportResponse $response, ?string $requestId)
    {
        if (trim($response->body) === "") {
            return null;
        }

        try {
            return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            if ($response->statusCode >= 400) {
                return $response->body;
            }

            throw new DatamollApiException(
                $response->statusCode,
                "invalid_response",
                "Datamoll API returned invalid JSON",
                $requestId,
                $response->header("retry-after"),
                null,
                null,
                $error
            );
        }
    }

    /**
     * @param mixed $payload
     */
    private function buildApiException(TransportResponse $response, ?string $requestId, $payload): DatamollApiException
    {
        $error = is_array($payload) && isset($payload["error"]) && is_array($payload["error"])
            ? $payload["error"]
            : null;
        $code = is_array($error) && isset($error["code"]) && is_string($error["code"])
            ? $error["code"]
            : "http_" . $response->statusCode;
        $message = is_array($error) && isset($error["message"]) && is_string($error["message"])
            ? $error["message"]
            : "Datamoll API request failed with status " . $response->statusCode;

        return new DatamollApiException(
            $response->statusCode,
            $code,
            $message,
            $requestId,
            $response->header("retry-after"),
            $payload,
            is_array($error) && array_key_exists("details", $error) ? $error["details"] : null
        );
    }

    private function invalidResponse(string $message, ?DatamollApiResponse $response = null): DatamollApiException
    {
        return new DatamollApiException(
            $response !== null ? $response->statusCode : 0,
            "invalid_response",
            $message,
            $response !== null ? $response->requestId : null,
            null,
            null
        );
    }

    private function shouldRetryRateLimit(DatamollApiException $error, bool $respectRateLimit): bool
    {
        return $respectRateLimit && ($error->statusCode === 429 || $error->apiCode === "rate_limited");
    }

    private static function rateLimitResetDelay(DatamollRateLimitInfo $rateLimit, int $minRemaining): ?float
    {
        $remaining = self::parseNonNegativeHeaderNumber($rateLimit->remaining);
        if ($remaining === null || $remaining > $minRemaining) {
            return null;
        }

        return self::parseNonNegativeHeaderNumber($rateLimit->reset);
    }

    private static function parseNonNegativeHeaderNumber(?string $value): ?float
    {
        if ($value === null || trim($value) === "" || !is_numeric($value)) {
            return null;
        }

        $number = (float) $value;
        if (!is_finite($number) || $number < 0.0) {
            return null;
        }

        return $number;
    }

    /**
     * @param DatamollApiException|null $error
     * @param callable|null $onRateLimit
     * @param callable|null $sleep
     */
    private function sleepForPollRateLimit(
        DatamollPollResult $result,
        string $reason,
        float $delay,
        int $attempt,
        ?string $requestId,
        ?DatamollRateLimitInfo $rateLimit,
        $error,
        $onRateLimit,
        $sleep
    ): void {
        if (is_callable($onRateLimit)) {
            $onRateLimit([
                "reason" => $reason,
                "delay" => $delay,
                "attempt" => $attempt,
                "request_id" => $requestId,
                "rate_limit" => $rateLimit,
                "error" => $error,
            ]);
        }

        if ($delay <= 0.0) {
            return;
        }

        $result->rateLimitSleeps++;
        $result->rateLimitSleep += $delay;
        $this->sleep($delay, $sleep);
    }

    /**
     * @param callable|null $sleep
     */
    private function sleep(float $seconds, $sleep): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        if (is_callable($sleep)) {
            $sleep($seconds);
            return;
        }

        usleep((int) round($seconds * 1_000_000));
    }

    private static function defaultTransport(): TransportInterface
    {
        return extension_loaded("curl") ? new CurlTransport() : new StreamTransport();
    }

    private static function normalizeBaseUrl(string $baseUrl, bool $allowInsecureHttp): string
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === "") {
            throw new InvalidArgumentException("Datamoll Provider API baseUrl must be a non-empty URL.");
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !isset($parts["scheme"], $parts["host"]) || $parts["scheme"] === "" || $parts["host"] === "") {
            throw new InvalidArgumentException("Datamoll Provider API baseUrl must include a scheme and host.");
        }

        if (isset($parts["query"]) || isset($parts["fragment"])) {
            throw new InvalidArgumentException("Datamoll Provider API baseUrl must not include query strings or fragments.");
        }

        $scheme = strtolower((string) $parts["scheme"]);
        $host = strtolower((string) $parts["host"]);
        if ($scheme !== "https" && !($allowInsecureHttp && $scheme === "http" && self::isLocalhost($host))) {
            throw new InvalidArgumentException("Datamoll Provider API baseUrl must use HTTPS. Set allowInsecureHttp only for localhost development.");
        }

        return rtrim($baseUrl, "/");
    }

    private static function isLocalhost(string $host): bool
    {
        return in_array($host, ["localhost", "127.0.0.1", "::1"], true);
    }

    private static function resolveProviderKey(?string $apiKey, ?string $apiSecret, ?string $providerKey): string
    {
        if ($providerKey !== null) {
            return self::requireNonEmptyString($providerKey, "providerKey");
        }

        if ($apiKey !== null || $apiSecret !== null) {
            return self::requireNonEmptyString($apiKey, "apiKey") . ":" . self::requireNonEmptyString($apiSecret, "apiSecret");
        }

        throw new InvalidArgumentException("Provide either providerKey or both apiKey and apiSecret.");
    }

    private static function normalizeLanguage(?string $language): ?string
    {
        if ($language === null) {
            return null;
        }

        $language = self::requireNonEmptyString($language, "defaultLanguage");
        if (!in_array($language, self::LANGUAGES, true)) {
            throw new InvalidArgumentException("defaultLanguage must be one of ru, en, vi, zh.");
        }

        return $language;
    }

    private static function replaceIdempotencyKey(?RequestOptions $options, ?string $idempotencyKey): RequestOptions
    {
        if ($options === null) {
            return new RequestOptions($idempotencyKey);
        }

        return new RequestOptions($idempotencyKey, $options->requestId, $options->timeout, $options->headers);
    }

    private static function validateOrderPayload(array $data): void
    {
        if (!isset($data["product_id"]) || !is_int($data["product_id"]) || $data["product_id"] < 1) {
            throw new InvalidArgumentException("Invalid Datamoll order payload: product_id must be a positive integer.");
        }

        if (!isset($data["quantity"]) || !is_int($data["quantity"]) || $data["quantity"] < 1) {
            throw new InvalidArgumentException("Invalid Datamoll order payload: quantity must be a positive integer.");
        }

        if (array_key_exists("external_order_id", $data) && $data["external_order_id"] !== null) {
            $externalOrderId = self::requireNonEmptyString($data["external_order_id"], "external_order_id");
            if (strlen($externalOrderId) > 255) {
                throw new InvalidArgumentException("Invalid Datamoll order payload: external_order_id must be at most 255 bytes.");
            }
            // Datamoll trims the stored id, so a padded id would never be found
            // again by the value the caller keeps.
            if (trim($externalOrderId) !== $externalOrderId) {
                throw new InvalidArgumentException("Invalid Datamoll order payload: external_order_id must not start or end with whitespace.");
            }
        }
    }

    /**
     * Order lookup takes the id as one path segment, and Datamoll decodes %2F
     * before routing, so an id with "/" can be created but never found again.
     */
    private static function assertExternalOrderIdAddressable(string $externalOrderId): void
    {
        if (strpos($externalOrderId, "/") !== false) {
            throw new InvalidArgumentException(
                "external_order_id must not contain \"/\": Datamoll cannot look such an order up, so a timeout could not be recovered. Use another separator."
            );
        }
    }

    private static function validateDisputePayload(array $data): void
    {
        // Datamoll counts these limits in characters, before trimming.
        // Blank as Datamoll sees it: U+3000 is blank, "\0" is not.
        $reason = $data["reason"] ?? null;
        if (!is_string($reason) || DisputeLines::isBlank($reason)) {
            throw new InvalidArgumentException("Invalid Datamoll dispute payload: reason must not be blank.");
        }
        $reasonLength = self::characterCount($reason);
        if ($reasonLength === null || $reasonLength > self::DISPUTE_REASON_MAX_CHARACTERS) {
            throw new InvalidArgumentException("Invalid Datamoll dispute payload: reason must be UTF-8 text of at most 5000 characters.");
        }

        foreach (["external_order_id", "external_dispute_id"] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $length = self::characterCount(self::requireNonEmptyString($data[$field], $field));
                if ($length === null || $length > 255) {
                    throw new InvalidArgumentException("Invalid Datamoll dispute payload: {$field} must be UTF-8 text of at most 255 characters.");
                }
            }
        }

        if (array_key_exists("order_id", $data) && $data["order_id"] !== null && (!is_int($data["order_id"]) || $data["order_id"] < 1)) {
            throw new InvalidArgumentException("Invalid Datamoll dispute payload: order_id must be a positive integer.");
        }

        // Datamoll prefers order_id and ignores a different external_order_id.
        $hasOrderId = isset($data["order_id"]);
        $hasExternalOrderId = isset($data["external_order_id"]);
        if ($hasOrderId === $hasExternalOrderId) {
            throw new InvalidArgumentException("Invalid Datamoll dispute payload: provide exactly one of order_id or external_order_id.");
        }

        try {
            Evidence::check($data["evidence"] ?? null);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("Invalid Datamoll dispute payload: " . $error->getMessage());
        }

        if (array_key_exists("items", $data) && $data["items"] !== null) {
            if (!is_array($data["items"]) || !self::isList($data["items"]) || count($data["items"]) > 1000) {
                throw new InvalidArgumentException("Invalid Datamoll dispute payload: items must be a list with at most 1000 entries.");
            }
            // Datamoll drops blank items, and an empty list disputes the whole order.
            if ($data["items"] === []) {
                throw new InvalidArgumentException("Invalid Datamoll dispute payload: items must contain at least one line; omit items to dispute the whole order.");
            }

            $seen = [];
            foreach ($data["items"] as $item) {
                // Datamoll drops a blank item, so ["\u{3000}"] would dispute the whole order.
                if (!is_string($item) || DisputeLines::isBlank($item) || strlen($item) > self::DISPUTE_LINE_MAX_BYTES) {
                    throw new InvalidArgumentException("Invalid Datamoll dispute payload: each item must be a non-empty string up to 65536 bytes.");
                }
                // A repeated line makes Datamoll reject the whole request.
                if (isset($seen[$item])) {
                    throw new InvalidArgumentException("Invalid Datamoll dispute payload: items must not repeat a line.");
                }
                $seen[$item] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $locator
     */
    private static function assertSingleOrderLocator(array $locator): void
    {
        $count = 0;
        foreach (["order_id", "external_order_id", "idempotency_key"] as $field) {
            if (array_key_exists($field, $locator) && $locator[$field] !== null && $locator[$field] !== "") {
                $count++;
            }
        }

        if ($count !== 1) {
            throw new InvalidArgumentException("Provide exactly one order locator: order_id, external_order_id, or idempotency_key.");
        }
    }

    /**
     * @param array<string, mixed> $order
     */
    private static function isOrderReady(array $order): bool
    {
        $status = isset($order["status"]) && is_string($order["status"]) ? strtolower($order["status"]) : null;

        return $status === null || !in_array($status, ["created", "pending", "processing", "queued"], true);
    }

    private static function isOrderNotFoundError(DatamollApiException $error): bool
    {
        return $error->statusCode === 404 || $error->apiCode === "order_not_found";
    }

    private static function isOrderProcessingError(DatamollApiException $error): bool
    {
        return in_array($error->apiCode, ["order_processing", "order_processing_pending"], true);
    }

    private static function isUnreadableSuccess(DatamollApiException $error): bool
    {
        // A successful create may have committed. Resolve it only by GET in
        // the processing window, even when lookupAfterFailure is disabled.
        return $error->apiCode === "invalid_response"
            && $error->statusCode >= 200 && $error->statusCode < 300;
    }

    /**
     * Not final, but needs a person: the order may still complete or be
     * rejected hours later.
     */
    private static function isOrderStalledError(DatamollApiException $error): bool
    {
        return in_array($error->apiCode, ["order_manual_review", "order_result_unavailable", "order_result_invalid"], true);
    }

    /**
     * createOrderWithRecovery() returns only the requested paid exact-N goods.
     *
     * @param array<string, mixed> $expected
     */
    private static function requireDelivered(DatamollApiResponse $response, array $expected): DatamollApiResponse
    {
        $order = is_array($response->data) ? $response->data : [];
        $reason = null;
        if (!isset($order["order_id"]) || !is_int($order["order_id"]) || $order["order_id"] < 1) {
            $reason = "invalid_order_id";
        } elseif (($order["product_id"] ?? null) !== $expected["product_id"]) {
            $reason = "product_mismatch";
        } elseif (($order["quantity"] ?? null) !== $expected["quantity"]) {
            $reason = "quantity_mismatch";
        } elseif (!isset($order["external_order_id"]) || !is_string($order["external_order_id"])
            || strcasecmp($order["external_order_id"], $expected["external_order_id"]) !== 0) {
            // ASCII case aliases already resolve to the same order in Core.
            // Other opaque identifiers must match exactly; never trim them.
            $reason = "external_order_id_mismatch";
        }
        $status = $order["status"] ?? null;
        $paymentStatus = $order["payment_status"] ?? null;
        if ($reason === null && ($status === "cancelled" || $paymentStatus === "refunded")) {
            $metadata = ["order_id" => $order["order_id"], "status" => $status, "payment_status" => $paymentStatus];
            // Only canonical public states may be echoed in diagnostics.
            if (!in_array($status, ["fulfilled", "cancelled"], true)
                || !in_array($paymentStatus, ["paid", "unpaid", "refunded"], true)) {
                $reason = "invalid_terminal_state";
            } else {
                throw new DatamollApiException(
                    $response->statusCode,
                    "order_not_delivered",
                    "Datamoll order was cancelled or refunded and has nothing to deliver. Reconcile the original order before any local refund or new purchase.",
                    $response->requestId,
                    null,
                    $metadata,
                    $metadata
                );
            }
        }
        if ($reason === null && ($status !== "fulfilled" || $paymentStatus !== "paid")) {
            $reason = "not_fulfilled_paid";
        }
        $items = $order["items"] ?? null;
        if ($reason === null && (!is_array($items) || !self::isList($items) || count($items) !== $expected["quantity"])) {
            $reason = "invalid_item_count_or_list";
        }
        if ($reason === null) {
            $seen = [];
            foreach ($items as $item) {
                if (!is_string($item) || DisputeLines::isBlank($item)) {
                    $reason = "invalid_item";
                    break;
                }
                // Prefix preserves byte identity even for numeric-looking lines.
                $key = "line:" . $item;
                if (isset($seen[$key])) {
                    $reason = "duplicate_item";
                    break;
                }
                $seen[$key] = true;
            }
        }
        if ($reason === null) {
            return $response;
        }

        throw new DatamollApiException(
            $response->statusCode,
            "order_result_invalid",
            "Datamoll delivery does not match the requested paid order. Keep the original identity pending for reconciliation; do not deliver, refund or create a replacement purchase from this response.",
            $response->requestId,
            null,
            null,
            [
                "reason" => $reason,
                "external_order_id" => $expected["external_order_id"],
                "product_id" => $expected["product_id"],
                "requested_quantity" => $expected["quantity"],
                "received_count" => is_array($items) ? count($items) : null,
            ]
        );
    }

    /**
     * @param mixed $payload
     */
    private static function isOrderProcessingResponse(int $statusCode, $payload): bool
    {
        return $statusCode === 202
            && is_array($payload)
            && isset($payload["error"])
            && is_array($payload["error"])
            && ($payload["error"]["code"] ?? null) === "order_processing";
    }

    private static function createRequestId(): string
    {
        try {
            return "dm-" . bin2hex(random_bytes(16));
        } catch (\Throwable $error) {
            return "dm-" . dechex((int) (microtime(true) * 1000000)) . "-" . mt_rand(100000, 999999);
        }
    }

    /**
     * @param mixed $value
     * @return string|int|float
     */
    private static function normalizeQueryValue($value, string $name)
    {
        if (is_bool($value)) {
            return $value ? "true" : "false";
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        throw new InvalidArgumentException("Datamoll query parameter {$name} must be a scalar value.");
    }

    /**
     * @param mixed $value
     */
    private static function normalizeNullableInt($value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private static function assertSafeHeader(string $name, string $value): void
    {
        if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid HTTP header name: " . $name);
        }

        if (strpos($value, "\r") !== false || strpos($value, "\n") !== false) {
            throw new InvalidArgumentException("Invalid HTTP header value for " . $name);
        }
    }

    /**
     * @param mixed $value
     */
    private static function requireNonEmptyString($value, string $name): string
    {
        if (!is_string($value) || trim($value) === "") {
            throw new InvalidArgumentException("{$name} must be a non-empty string.");
        }

        return $value;
    }

    private static function optionalNonEmptyString(?string $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::requireNonEmptyString($value, $name);
    }

    private static function positiveFiniteNumber(float $value, string $name): float
    {
        if (!is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException("{$name} must be a positive finite number.");
        }

        return $value;
    }

    private static function nonNegativeNumber(float $value, string $name): float
    {
        if (!is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException("{$name} must be a non-negative finite number.");
        }

        return $value;
    }

    private static function positiveInt(int $value, string $name): int
    {
        if ($value < 1) {
            throw new InvalidArgumentException("{$name} must be a positive integer.");
        }

        return $value;
    }

    private static function nonNegativeInt(int $value, string $name): int
    {
        if ($value < 0) {
            throw new InvalidArgumentException("{$name} must be a non-negative integer.");
        }

        return $value;
    }

    /**
     * array_is_list() for PHP 7.4.
     *
     * @param array<array-key, mixed> $value
     */
    private static function isList(array $value): bool
    {
        $expected = 0;
        foreach ($value as $key => $_) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }

        return true;
    }
}
