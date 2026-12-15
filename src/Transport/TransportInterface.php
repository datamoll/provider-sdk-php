<?php

declare(strict_types=1);

namespace Datamoll\Provider\Transport;

interface TransportInterface
{
    /**
     * @throws TransportException
     */
    public function send(TransportRequest $request): TransportResponse;
}
