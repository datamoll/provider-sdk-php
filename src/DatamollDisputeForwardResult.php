<?php

declare(strict_types=1);

namespace Datamoll\Provider;

/**
 * What forwardDispute() did with a buyer complaint.
 *
 * `lines` repeats the lines it was given (or, for a whole-order dispute, the
 * order's lines): they are credentials, so keep them out of logs.
 */
final class DatamollDisputeForwardResult
{
    /** At least one new Datamoll dispute was opened by this call. */
    public const OPENED = "opened";
    /** Nothing new: the lines already sit in disputes of this ticket. */
    public const ALREADY_OPEN = "already_open";
    /** Every matched line was refused: disputed or refunded elsewhere, or not accepted. */
    public const NOT_FORWARDED = "not_forwarded";
    /** None of the lines belongs to this Datamoll order; nothing was sent. */
    public const NO_MATCHING_LINES = "no_matching_lines";
    /** More than 24 hours passed since the order; lines forwarded in time stay `forwarded`. */
    public const WINDOW_EXPIRED = "window_expired";
    /** Datamoll has no such order for this partner. */
    public const ORDER_NOT_FOUND = "order_not_found";
    /** The order was not delivered, or Datamoll already cancelled or refunded it. */
    public const ORDER_NOT_DELIVERED = "order_not_delivered";

    public const LINE_FORWARDED = "forwarded";
    public const LINE_NOT_IN_ORDER = "not_in_order";
    public const LINE_AMBIGUOUS = "ambiguous";
    public const LINE_DUPLICATE = "duplicate_line";
    public const LINE_ALREADY_DISPUTED = "already_disputed";
    public const LINE_ALREADY_REFUNDED = "already_refunded";
    public const LINE_NOT_ACCEPTED = "not_accepted";
    public const LINE_WINDOW_EXPIRED = "window_expired";

    /** @readonly */
    public string $outcome;
    /**
     * Datamoll disputes of this ticket that hold its forwarded lines, opened
     * now or before.
     *
     * @var list<array<string, mixed>>
     * @readonly
     */
    public array $disputes;
    /**
     * One row per submitted line, in the order given (blank lines dropped).
     * `dispute_id` is the Datamoll dispute holding the line when known: this
     * ticket's for `forwarded`, another one's for `already_disputed` and
     * `already_refunded`.
     *
     * @var list<array{line:string,status:string,dispute_id:int|null}>
     * @readonly
     */
    public array $lines;
    /**
     * @var array{order_id:int|null,external_order_id:string|null,created_at:string|null}|null
     * @readonly
     */
    public ?array $order;
    /** @readonly */
    public ?string $deadlineAt;
    /**
     * @var list<string>
     * @readonly
     */
    public array $requestIds;

    /**
     * @param list<array<string, mixed>> $disputes
     * @param list<array{line:string,status:string,dispute_id:int|null}> $lines
     * @param array{order_id:int|null,external_order_id:string|null,created_at:string|null}|null $order
     * @param list<string> $requestIds
     */
    public function __construct(
        string $outcome,
        array $disputes,
        array $lines,
        ?array $order,
        ?string $deadlineAt,
        array $requestIds
    ) {
        $this->outcome = $outcome;
        $this->disputes = $disputes;
        $this->lines = $lines;
        $this->order = $order;
        $this->deadlineAt = $deadlineAt;
        $this->requestIds = $requestIds;
    }

    /** True when Datamoll holds a dispute for at least one of the lines. */
    public function isForwarded(): bool
    {
        return $this->outcome === self::OPENED || $this->outcome === self::ALREADY_OPEN;
    }

    /**
     * @return list<int>
     */
    public function disputeIds(): array
    {
        $ids = [];
        foreach ($this->disputes as $dispute) {
            if (isset($dispute["id"]) && is_int($dispute["id"])) {
                $ids[] = $dispute["id"];
            }
        }

        return $ids;
    }

    /**
     * Lines with the given status, for example LINE_NOT_IN_ORDER.
     *
     * @return list<string>
     */
    public function linesWithStatus(string $status): array
    {
        $lines = [];
        foreach ($this->lines as $row) {
            if ($row["status"] === $status) {
                $lines[] = $row["line"];
            }
        }

        return $lines;
    }
}
