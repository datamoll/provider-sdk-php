# Changelog

All notable changes to `datamoll/provider-sdk` are tracked here.

## 0.4.2 - 2026-12-15

### Changed

- Published on Packagist from the tag `v0.4.2`; the code is the same as
  `0.4.1`.
- `0.4.1` is no longer on Packagist; it stays on the Datamoll docs host
  unchanged.

## 0.4.1 - 2026-12-11

### Changed

- Published on Packagist as `datamoll/provider-sdk`; the code is the same as
  `0.4.0`. The package now carries the MIT `LICENSE` and links to its source
  repository and issues.
- `0.4.0` stays on the Datamoll docs host unchanged; it is not on Packagist.

## 0.4.0 - 2026-12-10

### Added

- Dispute screenshots: `createDispute()` and `forwardDispute()` take up to 3
  pictures in `evidence`, each built with `DatamollDisputeEvidence::fromBytes()`
  from a PNG, JPEG or WebP file of at most 2 MiB and checked before any
  request; `forwardDispute()` sends them with every dispute it opens.
  `getDisputeEvidence()` and `getDisputeReplyEvidence()` download the
  partner's and the operator's pictures as `DatamollDisputeEvidenceFile`
  (`contentType`, `content`), accepted only when the answer is the PNG, JPEG
  or WebP picture it says it is. Datamoll deletes the pictures 90 days after
  the decision.

### Notes

- `listCatalog()` and `getProduct()` with `['description' => 'product']` work
  already in 0.3.0, which passes the parameter and the answer through: the
  product's `description` is then only the text about the product, and the
  product carries `faq`, `rules` and `refund_policy`, the FAQ, rules and refund
  policy blocks of the description, each without its heading, or `null` when
  the product has none. The default `full` answers as before, without the
  three keys, so existing integrations see no change.
- 0.3.0 passes `evidence` of `createDispute()` through, but refuses it in
  `forwardDispute()` and cannot download the pictures.

## 0.3.0 - 2026-10-05

- `createOrderWithRecovery()` resolves unreadable successful POST responses
  with bounded GET recovery of the original external id, never another POST
  during that wait. Invalid JSON/compression is nonfinal, including after202.
- Added `DatamollErrorHelper::isFinalOrderFailure()` and corrected the checkout
  example: nonretryable auth/access/validation or idempotency mismatch cannot
  prove that an accepted purchase failed. Original identity remains pending
  for reconciliation; the SDK never refunds or creates a replacement key.
- Delivery requires explicit fulfilled/paid status, the requested product,
  quantity and external id, and an exact distinct nonblank string list. Invalid
  deliveries now raise nonfinal `order_result_invalid` without account content;
  canonical cancelled/refunded results retain `order_not_delivered`. Raw
  create/get/wait APIs and valid delivery bytes remain unchanged.
- The bundled cURL and stream transports decode gzip/x-gzip and deflate
  responses before parsing JSON. Previously, a custom `Accept-Encoding: gzip`
  header caused a valid HTTP 200/201/202 response to fail as `invalid_response`,
  including order recovery. Default request headers, custom transports,
  purchase identities stay the same. Invalid compression is
  reported without including raw delivery content.
- Added a read-only `examples/diagnose_order.php` command that reports the loaded
  SDK version, status, request id and delivery count without printing keys or
  delivered accounts. It only reads an existing order.

- `forwardDispute()` names the order by the `order_id` it has just read.
  Datamoll finds an order bought with only an `Idempotency-Key` by that key at
  `/orders/by-external-id`, but `POST /disputes` matches `external_order_id`
  alone, so such an order could not be disputed (404 `order_not_found`).
  Node `0.2.0` and Python `0.3.0` ship the same rule.

## 0.2.0 - 2026-09-29

- Supports PHP 7.4 and newer (was PHP 8.1): tested on PHP 7.4, 8.1, 8.4 and
  8.5 with every notice and deprecation treated as a failure. Composer on
  PHP 7.4 now resolves this release; 0.1.x stays PHP 8.1-only in the
  self-hosted repository metadata.
- Added `fromArray()` to `DatamollProviderClient`, `RequestOptions`,
  `PollOptions`, `CreateOrderWithRecoveryOptions` and `WaitForOrderOptions`.
  Keys are the constructor parameter names, so PHP 7.4 code can pass the same
  options that PHP 8 code passes as named arguments; unknown keys are rejected.
- Calls written for 0.1.x keep working on PHP 8: constructor and method
  parameter names, order and defaults are unchanged and pinned by a test, so
  named and positional calls keep working. The results of
  `createOrderWithRecovery()` change as listed below. Public response, error and option properties are no
  longer declared `readonly` because PHP 7.4 has no readonly properties; treat
  them as read-only (`@readonly` is kept for static analysis).
- `createOrderWithRecovery()` follows the server's real outcomes, checked
  against Core:
  - a lookup that finds the order still processing (HTTP 202 or a
    not-yet-final order) is waited out instead of being returned or retried
    as a new `POST`, and `503 order_processing_pending` is waited out like
    `202`;
  - `wait_timeout` is retryable and its `details` carry the last status code,
    error code, order status and `requested_quantity` / `delivered_quantity`;
  - `order_manual_review` and `order_result_unavailable` are reported at once
    and are retryable: the order may still complete later;
  - `503 order_timeout` with `details.retry=new_idempotency_key` is final and
    no longer repeated with the same id;
  - a cancelled or refunded order is thrown as `order_not_delivered` instead
    of being returned as a result;
  - every pause, including a long `Retry-After`, is capped by the time left,
    and a `429` answer to `POST` is retried without an order lookup.
- `external_order_id` values with `/` (Datamoll cannot look them up) or with
  leading/trailing whitespace (Datamoll trims them) are rejected before any
  request, and a dispute idempotency key longer than 255 bytes is rejected.
- Added `forwardDispute()`: one call forwards a buyer's dispute from the
  partner storefront to Datamoll. It sends only lines of the given order, in
  the exact delivered form (the buyer's copy may differ in spacing and field
  separators), isolates lines that already have a dispute or refund and names
  the dispute holding them, splits orders above 1000 lines or 192 KiB of
  lines into several requests, and is idempotent per ticket. `lines` is
  required (`null` disputes the whole order) and unknown keys are rejected,
  so a typo cannot open a whole-order dispute.
- Added `refreshDisputes()` for cron jobs and `DatamollDisputeHelper`
  (`lineOutcomes()`, `isFinal()`, `disputeIdFromTransaction()`) to apply
  Datamoll decisions per line and match `dispute_refund` transactions.
- `createDispute()` now rejects before any request: both `order_id` and
  `external_order_id` (Datamoll used `order_id` and ignored the other),
  `items: []` (Datamoll disputes the whole order for it) and a repeated line
  (Datamoll rejects the whole request), and a blank item or reason by
  Datamoll's rule, including one made of U+3000 (Datamoll drops such an item,
  so the request would dispute the whole order). Its limits follow Datamoll: `reason`
  up to 5000 characters and ids up to 255 characters (were bytes), items up
  to 65536 bytes (was 10000).
- An HTTP-date `Retry-After` is now read as GMT. Before, it was read in the
  server's default timezone: on a server set to Asia/Shanghai the SDK did not
  wait at all, and west of UTC it waited hours too long. Numeric
  `Retry-After` values, which the Datamoll API sends, were not affected.
- Removed calls deprecated in PHP 8.5 (`DATE_RFC7231`, `curl_close()`).
- The self-hosted Composer repository serves this release as a zip archive
  (Composer 2.7+ refuses tar archives on PHP 7.x); the tar.gz download stays.
- Added `autoload.php` for projects without Composer.
- Added `composer test:transport`, a real-HTTP smoke test of the cURL and
  stream transports against a local `php -S` server.

## 0.1.4 - 2026-08-04

- Regenerated `ProviderBalanceResponse` for additive total, held, active-hold,
  credit-limit and available balance fields while retaining legacy `balance`.
- Published the expanded generated contract under a new patch artifact and
  checksum rather than replacing `0.1.3` in place.

## 0.1.3 - 2026-07-10

- `createOrderWithRecovery()` now treats HTTP `202 order_processing` as an
  accepted order and polls the same `external_order_id` until the final order.
- Raw order creation and lookup expose `202` as a retryable typed exception with
  `Retry-After` and `X-Request-ID`.
- Added bounded processing wait options and made `waitForOrder()` honor
  `Retry-After` from processing responses.

## 0.1.2 - 2026-05-23

- Added adaptive polling guards for catalog, order, and transaction pollers:
  `429` pages are retried in-place using `Retry-After`, successful pages can
  pause before the next page when `RateLimit-Remaining` reaches the configured
  threshold, and callbacks can observe rate-limit sleeps and checkpoints.
- Expanded `DatamollPollResult` with started/finished timestamps, rate-limit
  retry/sleep counters, and completion reason for partner-side checkpoint
  storage.
- Documented that `updated_since` is not a tombstone feed and partners should
  combine frequent delta sync with periodic full catalog sync.

## 0.1.1 - 2026-05-22

- Added dispute create/list/get and duplicate-dispute regression coverage.
- Rejected invalid custom header names and CR/LF header values before
  transport while keeping Datamoll auth/correlation headers protected.

## 0.1.0 - 2026-05-22

- Initial beta PHP SDK for Datamoll External Provider API.
- Added backend-safe auth, request IDs, idempotency, typed API errors, safe
  order recovery, wait helpers, catalog/order/transaction polling, examples,
  and self-hosted Composer/download release packaging.
