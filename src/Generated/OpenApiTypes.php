<?php

declare(strict_types=1);

namespace Datamoll\Provider\Generated;

/**
 * PHPDoc array shapes derived from Datamoll External OpenAPI.
 *
 * @phpstan-type ProviderBalanceResponse array{
 *   partner_id:int,
 *   balance:string,
 *   total_balance:string,
 *   held_balance:string,
 *   active_holds_count:int,
 *   credit_limit?:string,
 *   available_balance:string,
 *   currency:string
 * }
 * @phpstan-type ProviderOrderRequest array{
 *   product_id:int,
 *   quantity:int,
 *   external_order_id?:string|null
 * }
 * @phpstan-type ProviderOrderResponse array{
 *   order_id:int,
 *   external_order_id:string|null,
 *   status:string,
 *   payment_status:string,
 *   product_id:int,
 *   quantity:int,
 *   unit_price:string,
 *   total_amount:string,
 *   currency:string,
 *   items:list<string>,
 *   created_at:string|null,
 *   reused_existing:bool
 * }
 * @phpstan-type ProviderOrderSummary array{
 *   order_id:int,
 *   external_order_id:string|null,
 *   status:string,
 *   payment_status:string,
 *   product_id:int,
 *   quantity:int,
 *   unit_price:string,
 *   total_amount:string,
 *   currency:string,
 *   created_at:string|null
 * }
 * @phpstan-type ProviderDisputeCreateRequest array{
 *   order_id?:int|null,
 *   external_order_id?:string|null,
 *   external_dispute_id?:string|null,
 *   reason:string,
 *   items?:list<string>|null
 * }
 * @phpstan-type ProviderPage array{
 *   items:list<array<string, mixed>>,
 *   has_more?:bool,
 *   next_after_id?:int|null
 * }
 */
final class OpenApiTypes
{
}
