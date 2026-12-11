<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

use RuntimeException;
use Throwable;

final class TransportException extends RuntimeException
{
    public const KIND_NETWORK = "network";
    public const KIND_TIMEOUT = "timeout";

    /** @readonly */
    public string $kind;

    public function __construct(
        string $message,
        string $kind = self::KIND_NETWORK,
        ?Throwable $previous = null
    ) {
        $this->kind = $kind;
        parent::__construct($message, 0, $previous);
    }
}
