<?php

declare(strict_types=1);

namespace Cleq;

/** The request got no HTTP answer (network error or timeout). The message never contains the key. */
final class TransportException extends \RuntimeException
{
}
