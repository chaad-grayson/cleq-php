<?php

declare(strict_types=1);

namespace Cleq;

/** What a transport got back from the gateway. */
final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly ?string $retryAfter,
    ) {
    }
}
