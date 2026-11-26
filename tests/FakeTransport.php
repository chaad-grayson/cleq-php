<?php

declare(strict_types=1);

namespace Cleq\Tests;

use Cleq\Response;
use Cleq\Transport;

/** Records every send and answers from a script; once the script is empty it answers 200. */
final class FakeTransport implements Transport
{
    /** @var list<array{url: string, headers: array, body: string, timeout: float}> */
    public array $calls = [];
    /** @var list<Response|\Throwable> */
    private array $script;

    public function __construct(Response|\Throwable ...$script)
    {
        $this->script = array_values($script);
    }

    /** A transport that fails the same way on every call. */
    public static function always(Response|\Throwable $answer): self
    {
        $t = new self();
        $t->repeat = $answer;
        return $t;
    }

    private Response|\Throwable|null $repeat = null;
    /** Called on every send, e.g. to advance a fake clock. */
    public $onSend = null;

    public function send(string $url, array $headers, string $body, float $timeoutSeconds): Response
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
        $next = $this->script !== [] ? array_shift($this->script) : ($this->repeat ?? new Response(200, '', null));
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }

    /** Decoded body of call `$i`. */
    public function body(int $i = 0): array
    {
        return json_decode($this->calls[$i]['body'], true, 512, JSON_THROW_ON_ERROR);
    }
}
