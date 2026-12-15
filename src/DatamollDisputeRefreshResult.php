<?php

declare(strict_types=1);

namespace Datamoll\Provider;

/**
 * Current state of the disputes a partner tracks, from refreshDisputes().
 */
final class DatamollDisputeRefreshResult
{
    /**
     * Disputes Datamoll has decided (`resolved` or `rejected`), keyed by id.
     *
     * @var array<int, array<string, mixed>>
     * @readonly
     */
    public array $final;
    /**
     * Disputes still `pending`, keyed by id.
     *
     * @var array<int, array<string, mixed>>
     * @readonly
     */
    public array $pending;
    /**
     * Ids Datamoll does not list for this partner.
     *
     * @var list<int>
     * @readonly
     */
    public array $missing;
    /**
     * Ids not reached before the page limit; refresh them again later.
     *
     * @var list<int>
     * @readonly
     */
    public array $unchecked;
    /**
     * @var list<string>
     * @readonly
     */
    public array $requestIds;

    /**
     * @param array<int, array<string, mixed>> $final
     * @param array<int, array<string, mixed>> $pending
     * @param list<int> $missing
     * @param list<int> $unchecked
     * @param list<string> $requestIds
     */
    public function __construct(array $final, array $pending, array $missing, array $unchecked, array $requestIds)
    {
        $this->final = $final;
        $this->pending = $pending;
        $this->missing = $missing;
        $this->unchecked = $unchecked;
        $this->requestIds = $requestIds;
    }
}
