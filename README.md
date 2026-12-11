# Datamoll Provider SDK for PHP

Official PHP SDK for the Datamoll External Provider API.

This SDK is intended for partner backends, forums, CMS integrations, Telegram
bot backends, reseller panels, and custom storefronts. Do not use it in browser
or client-side code because provider credentials are secrets.

## Status

`0.4.1` beta SDK. The public API surface maps to the current Datamoll External
OpenAPI contract and adds checkout-safe helpers:

- balance
- additive total, held, credit-limit, active-hold, and available balance fields
- categories
- catalog
- product details
- orders and order recovery
- wait helper for delayed order availability
- polling helpers for catalog, orders, and balance transactions with adaptive
  rate-limit sleeps
- balance transactions
- disputes
- PHPDoc/OpenAPI-derived array shapes
- typed API errors with `X-Request-ID`

## Requirements

- PHP 7.4 or newer (tested on 7.4, 8.1, 8.4 and 8.5)
- `ext-json`; `ext-curl` is used when loaded, otherwise the SDK falls back to
  PHP streams
- `ext-zlib` is needed to decode compressed responses when requesting gzip or
  deflate. Default SDK requests do not request compression.

SDK `0.1.x` required PHP 8.1. On PHP 7.4 Composer installs `0.2.0` or newer.

## Install

```bash
composer require datamoll/provider-sdk
```

The package is published on Packagist as
[`datamoll/provider-sdk`](https://packagist.org/packages/datamoll/provider-sdk).

Projects that already have the Datamoll Composer repository
(`composer config repositories.datamoll composer https://docs.datamollcore.com/composer`)
keep working: Composer takes the package from that repository first, and it
keeps serving every version as a zip archive, because Composer 2.7+ refuses to
unpack tar archives on PHP 7.x. To move to Packagist, run
`composer config --unset repositories.datamoll`. Composer needs the `zip`
extension or the `unzip` command, as for any Packagist package.

Without Composer, download the archive and its checksum, unpack it and load its
autoloader:

```bash
curl -O https://docs.datamollcore.com/downloads/datamoll-provider-sdk-php-0.4.1.tar.gz
curl -O https://docs.datamollcore.com/downloads/datamoll-provider-sdk-php-0.4.1.tar.gz.sha256
shasum -a 256 -c datamoll-provider-sdk-php-0.4.1.tar.gz.sha256
tar -xzf datamoll-provider-sdk-php-0.4.1.tar.gz
```

```php
require __DIR__ . "/datamoll-provider-sdk-php-0.4.1/autoload.php";
```

## Usage

### Compressed responses and upgrade verification (0.3.0)

The bundled cURL and stream transports decode gzip/x-gzip and deflate before
JSON parsing, including HTTP201 delivery, HTTP202 processing and recovery GETs.
Custom transports continue to own their response decoding. Until installing
this fix, omit `Accept-Encoding: gzip` or request `identity` as a workaround.

To upgrade an existing Composer installation to 0.3.0, run the pinned
`composer require datamoll/provider-sdk:0.3.0` command in the project, review
the resulting `composer.json` and `composer.lock`, and test before deploying.
The beta recommendation is an exact version pin. Archive installations unpack
the new version alongside the old one and switch the application's autoload path.
Restart long-running workers and ensure the web PHP process has loaded the new
files. Publishing on Datamoll does not update an already installed SDK.

For a post-install check, use the backend's existing environment credentials
(do not put them in command-line arguments), set `DATAMOLL_EXISTING_ORDER_ID`
to an existing fulfilled order owned by this partner, and read that order:

```bash
php examples/diagnose_order.php --order-id="$DATAMOLL_EXISTING_ORDER_ID" --encoding=gzip
```

For Composer, the script is under `vendor/datamoll/provider-sdk/examples/`.
It prints the version of the loaded client, HTTP/request id, final status and
delivery count, without keys or accounts. Exit0 means fulfilled+paid with exact
quantity; it does not prove the CMS saved or issued the delivery to its buyer.
The command never creates a new purchase, refunds or changes the CMS's queue.
Compare `--encoding=identity` when diagnosing a compression/transport issue.

The storefront must also adopt the checkout example's
`DatamollErrorHelper::isFinalOrderFailure()` decision: a timeout, unreadable
response or authentication error alone must keep the original order pending
for reconciliation. Updating the library does not rewrite a CMS handler that
refunds every nonretryable error. Confirm that handler and durable queue in the
partner application before resuming affected orders.

### Basic usage

The examples use `fromArray()`, which works on every supported PHP version.
Its keys are the constructor parameter names.

```php
<?php

use Datamoll\Provider\DatamollProviderClient;

require __DIR__ . "/vendor/autoload.php";

$datamoll = DatamollProviderClient::fromArray([
    "apiKey" => getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    "apiSecret" => getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
    "defaultLanguage" => "en",
]);

$catalog = $datamoll->listCatalog(["language" => "en"]);

$order = $datamoll->createOrderWithRecovery([
    "product_id" => 5,
    "quantity" => 1,
    "external_order_id" => "partner-order-10001",
]);

print_r([
    "order_id" => $order->data["order_id"],
    "status" => $order->data["status"],
    "request_id" => $order->requestId,
    "catalog_items" => count($catalog->data["items"] ?? []),
]);
```

On PHP 8 the same options can be passed as named arguments:

```php
$datamoll = new DatamollProviderClient(
    apiKey: getenv("DATAMOLL_PROVIDER_API_KEY") ?: null,
    apiSecret: getenv("DATAMOLL_PROVIDER_API_SECRET") ?: null,
    defaultLanguage: "en",
);
```

`RequestOptions`, `PollOptions`, `CreateOrderWithRecoveryOptions` and
`WaitForOrderOptions` have the same `fromArray()`. An unknown key throws
`InvalidArgumentException`, so a typo such as `onitem` does not pass silently.

## Main Methods

Direct API wrappers:

- `getBalance()`
- `listCategories()`
- `listCatalog()`
- `getProduct($productId)`
- `createOrder($data)`
- `getOrder($orderId)`
- `getOrderByExternalId($externalOrderId)`
- `getOrderByIdempotency($idempotencyKey)`
- `listOrders($params)`
- `listTransactions($params)`
- `createDispute($data)`
- `listDisputes($params)`
- `getDispute($disputeId)`
- `getDisputeEvidence($disputeId, $position)`
- `getDisputeReplyEvidence($disputeId, $position)`

Checkout-safe helpers:

- `createOrderWithRecovery($data, $options)`
- `waitForOrder($locator, $options)`

Buyer dispute helpers:

- `forwardDispute($request, $options)`
- `refreshDisputes($disputeIds, $options, $maxPages)`
- `DatamollDisputeHelper::lineOutcomes($dispute, $lines)`
- `DatamollDisputeHelper::isFinal($dispute)`
- `DatamollDisputeHelper::disputeIdFromTransaction($transaction)`
- `DatamollDisputeEvidence::fromBytes($bytes)`

Polling helpers for cron/worker flows:

- `pollCatalog($params, $options)`
- `pollOrders($params, $options)`
- `pollTransactions($params, $options)`

Error helpers:

- `DatamollErrorHelper::isDatamollApiException($error)`
- `DatamollErrorHelper::isRetryable($error)`
- `DatamollErrorHelper::isFinalOrderFailure($error)`
- `DatamollErrorHelper::getRequestId($error)`
- `DatamollErrorHelper::getRetryAfterSeconds($error)`

`DatamollApiException` exposes the API error code as `$error->apiCode`, because
PHP reserves the base exception `code` field for numeric exception codes.

## Safe Checkout Pattern

Always create partner-side local orders first and pass their stable id as
`external_order_id`. Use letters, digits, `-`, `_`, `.` or `:`: an id with `/`
cannot be looked up again, and an id with leading or trailing spaces is
trimmed by Datamoll, so the SDK rejects both. Ids that differ only in letter
case are the same order for Datamoll.

```php
use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollErrorHelper;

try {
    $order = $datamoll->createOrderWithRecovery([
        "product_id" => $product["datamoll_product_id"],
        "quantity" => 1,
        "external_order_id" => "partner-order-" . $localOrderId,
    ]);
    deliverToBuyer($localOrderId, $order->data["items"]);
} catch (DatamollApiException $error) {
    if (DatamollErrorHelper::isFinalOrderFailure($error)) {
        // Authoritative refusal/undeliverable result; reconcile local money
        // separately. Do not automatically create a replacement purchase.
        markFailed($localOrderId, $error->apiCode, $error->requestId);
    } else {
        // Unresolved: retain the original payload, external_order_id and key.
        markPending($localOrderId, $error->apiCode, $error->requestId);
        if (!DatamollErrorHelper::isRetryable($error)
            || $error->apiCode === "order_result_invalid") {
            // Fix access/configuration or investigate the response before retry.
            flagForReview($localOrderId, $error->apiCode, $error->requestId);
        }
    }
}
```

`createOrderWithRecovery()` returns only a delivered order
(`status=fulfilled`, explicit `payment_status=paid`, the requested product,
quantity and external identity, and exactly that many distinct nonblank string
`items`). Opaque item bytes are preserved. ASCII case aliases of an external
id remain compatible; other identifiers must match exactly. Along the way it:

- waits out HTTP `202 order_processing` and `503 order_processing_pending` by
  polling the same `external_order_id`, honoring `Retry-After`, for up to
  `processingTimeout` seconds (60 by default);
- after a timeout or network failure first looks the order up, and repeats
  the original `POST /orders` with the same payload and idempotency key when
  lookup returns not-found or fails transiently and cannot resolve the result;
- after an unreadable successful `POST` (invalid JSON/compression or a scalar
  body) uses bounded GET recovery on the original id, including when
  `lookupAfterFailure=false`; unreadable GET results stay in that wait loop;
- after `429` repeats the `POST` after `Retry-After`, without a lookup;
- caps every pause, including a long `Retry-After`, by the time left.

What an error means:

| Error | Final? | What to do |
| --- | --- | --- |
| `wait_timeout`, `order_processing` | No | The order is still being assembled, for example by a slow supplier. `details` holds the last status and the `requested_quantity` / `delivered_quantity` progress. Check again later with the same id. |
| `order_manual_review`, `order_result_unavailable` | No | A person has to look at the order. It may still complete or be rejected, possibly hours later. Check again later with the same id; contact Datamoll support with the request id if it stays there. |
| `invalid_response`, `order_result_invalid` | No | Never deliver, refund or replace the id from this response. An unreadable success is looked up; an inconsistent delivery stops for reconciliation. Diagnostics omit goods. Keep the same identity and contact support if unresolved. |
| `401`/`403`, configuration/validation errors, unknown error codes | Unconfirmed | Stop automatic retries where needed, restore access or fix the integration, then read the original order. A nonretryable technical error does not prove absence of a charge. |
| `timeout`, `network_error`, `429`, `5xx` (including `order_timeout` with `details.retry=same_idempotency_key`, `provider_busy`) | No | The result is unknown or the request was not processed. Retry later with the same id. |
| `order_timeout` with `details.retry=new_idempotency_key` | Yes | Datamoll stopped the purchase and will not charge it. This id is spent; buy again with a new id. |
| `order_rejected`, `order_failed` | Yes | The purchase failed after it was accepted; nothing was charged. `details.error_code` says why. |
| `insufficient_balance`, `out_of_stock`, `product_unavailable`, `product_not_found` in their native refusal envelopes | Yes | The purchase was refused. Reconcile the local sale before deliberately starting another purchase with a new id. |
| `order_not_delivered` | Yes | Datamoll cancelled or refunded the order. Do not hand anything over. |
| `idempotency_mismatch` | Unconfirmed | Integration error: the id was already used with another product or quantity. Look the original order up before doing anything else; never infer its financial result from the mismatch. |

`isRetryable()` describes safe later recovery with the same identity; it is not
a proof of final failure. `isFinalOrderFailure()` conservatively recognizes the
documented refusal envelopes and matched cancelled/refunded orders. Neither
helper applies a local buyer refund. Persist pending work before HTTP and use
an owned durable job to reconcile it after a process/web request ends. Buyer
delivery and its local balance transaction must be applied once by your store.

The lower-level methods do not interpret results: `createOrder()` throws
`202` as a retryable `order_processing` error, and `getOrder*()` /
`waitForOrder()` return a cancelled order as is. Do not rely on
`reused_existing`: an order recovered after a server-side timeout can come back
as `201` with `reused_existing=false`.

If an id keeps getting the same retryable answer for hours, contact Datamoll
support with the request id instead of retrying it forever.

In a web request keep the whole wait short, for example
`CreateOrderWithRecoveryOptions::fromArray(["processingTimeout" => 20.0])`, and
let a cron job finish pending orders: web servers often cut requests after
30-60 seconds, and some supplier deliveries take minutes.
`processingTimeout` bounds the processing loop and its pauses, not the entire
call: initial POST/recovery requests and one final GET can add their own HTTP
timeout (30 seconds by default). A later `waitForOrder()` resumes by GET of the
same id; it is a raw reader, so its result still needs delivery/state validation.

Do not log `$order->data["items"]` in production logs. Delivered item lines are
customer secrets and should only be stored in the partner order-delivery path.

## Delegating Buyer Disputes

When a buyer opens a dispute on your storefront about goods you bought from
Datamoll, forward it with one call. Keep the `external_order_id` of the
Datamoll purchase on your sale record, and forward as soon as the buyer
complains: Datamoll accepts disputes for 24 hours after the order.

```php
$result = $datamoll->forwardDispute([
    "ticket_id" => "ticket-" . $ticket->id,          // your id: visible ASCII, up to 200 characters
    "external_order_id" => $sale->datamollOrderId,   // or "order_id" => Datamoll's order id
    "reason" => $ticket->buyerMessage,               // longer text is cut to 5000 characters
    "lines" => $ticket->disputedLines,               // required: the buyer's lines, or null for the whole order
]);

foreach ($result->lines as $row) {
    saveTicketLine($ticket->id, $row["line"], $row["status"], $row["dispute_id"]);
}
```

What `forwardDispute()` takes care of:

- It reads the Datamoll order and sends only lines that belong to it, in the
  exact form Datamoll delivered them. The buyer's copy may differ in spaces,
  line breaks and field separators (`:`, `|`, `;`, `,`, tab, `----`); letter
  case must match, because passwords are case sensitive.
- It never sends an empty line list, which Datamoll would read as the whole
  order; pass `"lines" => null` to dispute the whole order on purpose. The
  `lines` key is required and unknown keys are rejected, so a typo such as
  `"line"` cannot open a whole-order dispute.
- Lines that already have a Datamoll dispute or refund do not block the rest.
  They are reported, together with the dispute that holds them when Datamoll
  lists it.
- It is safe to repeat: one ticket never opens a second dispute for the same
  line. After a crash or a retryable error, call it again with the same
  arguments.
- A usual forward costs two requests. Orders of more than 1000 lines, or with
  very long lines, are sent in several requests, one dispute each.

`$result->outcome`:

| Outcome | Meaning |
|---|---|
| `opened` | At least one new Datamoll dispute; track `$result->disputeIds()`. |
| `already_open` | Nothing new: the lines already sit in disputes of this ticket, which `disputeIds()` returns. |
| `not_forwarded` | Every matched line was refused: already disputed or refunded under another ticket, or not accepted. |
| `no_matching_lines` | No line belongs to this Datamoll order; nothing was sent. |
| `window_expired` | More than 24 hours passed since the order. Lines forwarded in time still show as `forwarded`. |
| `order_not_found` | Datamoll has no such order for your key. |
| `order_not_delivered` | The order is still processing, failed, or was cancelled and refunded. |

Line statuses: `forwarded`, `not_in_order`, `ambiguous` (the buyer's text fits
two delivered lines; send the exact line), `duplicate_line` (repeated in the
buyer's list), `already_disputed`, `already_refunded`, `not_accepted`,
`window_expired`. For `forwarded`, `already_disputed` and `already_refunded`,
`dispute_id` names the Datamoll dispute when it is known.

Invalid arguments throw `InvalidArgumentException` before any request.
Network errors, `429` and `5xx` throw a `DatamollApiException` that
`DatamollErrorHelper::isRetryable()` accepts: queue the ticket and forward it
again later with the same arguments. See `examples/forward_dispute.php`.

### Screenshots

Up to 3 screenshots go with a dispute: PNG, JPEG or WebP, at most 2 MiB each.
Build each from the picture file's bytes with `DatamollDisputeEvidence::fromBytes()`
and pass them as `evidence` to `forwardDispute()` or `createDispute()`:

```php
use Datamoll\Provider\DatamollDisputeEvidence;

$result = $datamoll->forwardDispute([
    "ticket_id" => "ticket-" . $ticket->id,
    "external_order_id" => $sale->datamollOrderId,
    "reason" => $ticket->buyerMessage,
    "lines" => $ticket->disputedLines,
    "evidence" => array_map(
        static fn (string $path): array => DatamollDisputeEvidence::fromBytes((string) file_get_contents($path)),
        $ticket->screenshotPaths
    ),
]);
```

- Screenshots are checked before any request: more than 3, an empty file, a
  file above 2 MiB or anything but PNG, JPEG or WebP throws
  `InvalidArgumentException`. Datamoll also refuses a side above 10000 px
  (`422 evidence_invalid`).
- Every Datamoll dispute the call opens carries them, and each request with
  them counts toward Datamoll's 60 disputes with screenshots an hour. A
  dispute Datamoll already has keeps its pictures: forwarding again never adds
  or replaces them.
- `409 evidence_unavailable` means Datamoll does not take screenshots now:
  forward again without `evidence`. `503 evidence_busy` is retryable.
- `evidence_count` and `reply_evidence_count` of a dispute say how many
  pictures can be downloaded: yours with `getDisputeEvidence($disputeId,
  $position)`, the operator's (while the decision's reason is shown to you)
  with `getDisputeReplyEvidence($disputeId, $position)`. Both return a
  `DatamollDisputeEvidenceFile` in `$response->data`, with `contentType` and
  `content` (the bytes). Show it to buyers only as a picture, never as HTML,
  with its own `Content-Type` and `X-Content-Type-Options: nosniff`.
  Datamoll deletes the pictures 90 days after the decision; a deleted picture
  answers `404 evidence_not_found`.

### Applying Datamoll decisions

A cron job follows the tracked disputes and settles each line with the buyer:

```php
use Datamoll\Provider\DatamollDisputeHelper;

$state = $datamoll->refreshDisputes(array_keys($trackedLines)); // dispute id => lines
foreach ($state->final as $disputeId => $dispute) {
    foreach (DatamollDisputeHelper::lineOutcomes($dispute, $trackedLines[$disputeId]) as $row) {
        if ($row["status"] === "refunded") {
            refundBuyer($disputeId, $row["line"], $row["refund_amount"]);
        } elseif ($row["status"] === "rejected") {
            explainRejection($disputeId, $row["line"], $dispute["admin_reason"] ?? null);
        }
    }
}
```

`refreshDisputes()` reads the dispute list newest first, about one request per
100 disputes opened since the oldest tracked one, and returns `final`
(`resolved` or `rejected`), `pending`, `missing` (not listed for your key) and
`unchecked` (not reached within `$maxPages`; check again on the next run).

Datamoll credits each refund to your balance as a `dispute_refund`
transaction; `DatamollDisputeHelper::disputeIdFromTransaction($transaction)`
returns its dispute id for ledger reconciliation. The Datamoll order stays
`fulfilled` and `paid` after a partial refund. See
`examples/sync_disputes.php`.

Dispute lines are credentials: keep them out of logs.

## Catalog Sync Pattern

For a cron/worker process, call polling helpers from the partner backend:

```php
$datamoll->pollCatalog(
    ["updated_since" => $lastSyncAt, "limit" => 100, "language" => "en"],
    \Datamoll\Provider\PollOptions::fromArray([
        "respectRateLimit" => true,
        "maxRateLimitRetries" => 3,
        "onItem" => function (array $product) {
            upsertLocalProduct($product);
        },
        "onCheckpoint" => function (\Datamoll\Provider\DatamollPollResult $checkpoint) {
            saveSyncCheckpoint([
                "lastRequestId" => $checkpoint->lastRequestId,
                "pages" => $checkpoint->pages,
                "items" => $checkpoint->items,
                "startedAt" => $checkpoint->startedAt,
                "finishedAt" => $checkpoint->finishedAt,
            ]);
        },
    ])
);
```

The SDK handles keyset pagination through `after_id`, retries `429` pages by
sleeping for `Retry-After`, and can pause before the next page when
`RateLimit-Remaining` reaches the configured threshold. The returned
`DatamollPollResult` includes page/item counters, rate-limit retry/sleep
counters, `lastRequestId`, and `startedAt` / `finishedAt` timestamps for local
checkpoint storage. Datamoll API returns `Retry-After` on `429`; the SDK
60-second fallback is only for malformed intermediary/proxy responses.

`updated_since` is not a tombstone/delete feed. Use delta sync for frequent
updates, but also run a periodic full sync, for example every 6-24 hours, to
hide products that were disabled or removed from the partner catalog.
Use a 15-60 minute full sync interval only for small catalogs or stricter
stale-item removal requirements.

The scheduler, persistent sync state, distributed locks, and product table
mapping belong in the Starter Kit or partner backend because cron/systemd/
Docker/Kubernetes setup differs by project.

## Security Notes

- Keep `DATAMOLL_PROVIDER_API_KEY` and `DATAMOLL_PROVIDER_API_SECRET` only on a backend.
- The SDK rejects non-HTTPS `baseUrl` values unless `allowInsecureHttp` is set
  for localhost development.
- Credentials, request IDs, idempotency keys, and timeouts are validated before
  any HTTP call.
- Extra request headers cannot override `X-Provider-Key`, `X-Request-ID`,
  `User-Agent`, `Content-Type`, or `Idempotency-Key`.
- Polling has a `maxPagesPerCycle` guard, adaptive `Retry-After` handling, and
  `maxRateLimitSleep` / `maxRateLimitRetries` caps so worker loops do not run
  unbounded on malformed pagination or rate-limit responses.
- Malformed paginated API responses become typed `DatamollApiException`
  exceptions with code `invalid_response`.

## Local Development

```bash
composer install
composer test
composer test:transport
```

`composer test` fails on any notice or deprecation and lints every shipped PHP
file, so run it on the oldest and newest supported PHP before a release.
`composer test:transport` sends real HTTP requests through the cURL and stream
transports to a local `php -S` server.

The array shapes follow the public Datamoll External OpenAPI contract
(https://docs.datamollcore.com/datamoll-external/openapi.yaml).

Packagist publishes every `vX.Y.Z` tag of this repository; the tag must equal
`VERSION`.
