<?php

declare(strict_types=1);

namespace Cleq;

interface Transport
{
    /**
     * POSTs `$body` and returns the answer, whatever its status.
     *
     * @param string[] $headers "Name: value" lines
     * @throws TransportException on network errors and timeouts
     */
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): Response;
}
