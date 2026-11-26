<?php

declare(strict_types=1);

namespace Cleq;

/** Failure report passed to `on_error`. Never contains the key. Never thrown into the app. */
final class CleqException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly int $dropped = 0)
    {
        parent::__construct($message);
    }
}
