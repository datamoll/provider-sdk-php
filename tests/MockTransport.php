<?php

declare(strict_types=1);

namespace Datamoll\Provider\Tests;

use Datamoll\Provider\Transport\TransportInterface;
use Datamoll\Provider\Transport\TransportRequest;
use Datamoll\Provider\Transport\TransportResponse;
use Throwable;

final class MockTransport implements TransportInterface
{
    /**
     * @var list<TransportRequest>
     */
    public array $requests = [];

    /**
     * @var callable(TransportRequest, self): TransportResponse|list<TransportResponse|Throwable>
     */
    private $handler;

    /**
     * @param callable(TransportRequest, self): TransportResponse|list<TransportResponse|Throwable> $handler
     */
    public function __construct($handler)
    {
        $this->handler = $handler;
    }

    public function send(TransportRequest $request): TransportResponse
    {
        $this->requests[] = $request;

        if (is_callable($this->handler)) {
            return ($this->handler)($request, $this);
        }

        $next = array_shift($this->handler);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
