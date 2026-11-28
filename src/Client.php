<?php

declare(strict_types=1);

namespace Cleq;

/** Buffers log entries and posts them in batches to the CLEQ ingest gateway. Never throws into the app. */
final class Client
{
    private const ENVELOPE_SLACK = 1024; // room for project/dataset and the array brackets
    // Substitute bad UTF-8 and keep what can be encoded: one odd value must not lose the line.
    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES;

    private readonly Transport $transport;
    /** @var callable(CleqException): void */
    private $onError;
    /** @var callable(int): void */
    private $sleep;
    /** @var callable(): float */
    private $clock;
    private int $maxBatchEntries;
    private int $maxBufferEntries;
    private int $maxBatchBytes;
    private int $maxAttempts;
    private float $timeout;
    private int $retryBaseMs;
    private int $retryMaxMs;
    private float $flushInterval;
    private float $flushBudget;
    private float $failureCooldown;
    private float $cooldownUntil = 0.0;
    private bool $enabled;
    private string $endpoint = '';
    private string $key = '';
    private string $head = '';
    /** @var list<array{json: string, bytes: int, at: float}> */
    private array $buffer = [];
    private int $dropped = 0;
    private bool $flushing = false;
    private bool $closed = false;
    private ?float $lastReport = null;

    /**
     * Options win over the CLEQ_INGEST_URL, CLEQ_INGEST_KEY, CLEQ_DATASET and CLEQ_PROJECT variables
     * (read from `env`, default getenv()). A missing url, key or dataset reports once and disables the client.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [], ?Transport $transport = null)
    {
        $this->transport = $transport ?? new CurlTransport();
        $this->clock = $options['clock'] ?? static fn (): float => microtime(true);
        $this->sleep = $options['sleep'] ?? static function (int $us): void {
            usleep($us);
        };
        $this->onError = $options['on_error'] ?? function (CleqException $e): void {
            $now = ($this->clock)();
            if ($this->lastReport !== null && $now - $this->lastReport < 10) {
                return;
            }
            $this->lastReport = $now;
            error_log('cleq: ' . $e->getMessage());
        };
        $this->maxBatchEntries = (int) ($options['max_batch_entries'] ?? 1000);
        $this->maxBufferEntries = (int) ($options['max_buffer_entries'] ?? 10000);
        $this->maxBatchBytes = (int) ($options['max_batch_bytes'] ?? 4 * 1024 * 1024);
        $this->maxAttempts = max(1, (int) ($options['max_attempts'] ?? 5));
        $this->timeout = (float) ($options['timeout'] ?? 2.0);
        $this->retryBaseMs = (int) ($options['retry_base_ms'] ?? 100);
        $this->retryMaxMs = (int) ($options['retry_max_ms'] ?? 1000);
        $this->flushInterval = (float) ($options['flush_interval'] ?? 1.0);
        $this->flushBudget = (float) ($options['flush_budget'] ?? 3.0);
        $this->failureCooldown = (float) ($options['failure_cooldown'] ?? 10.0);

        $env = $options['env'] ?? getenv();
        $pick = static fn (string $opt, string $var): string => (string) ($options[$opt] ?? $env[$var] ?? '');
        $url = $pick('url', 'CLEQ_INGEST_URL');
        $key = $pick('key', 'CLEQ_INGEST_KEY');
        $dataset = $pick('dataset', 'CLEQ_DATASET');
        $project = $pick('project', 'CLEQ_PROJECT');
        $missing = array_keys(array_filter(['url' => $url, 'key' => $key, 'dataset' => $dataset], static fn ($v) => $v === ''));
        $this->enabled = $missing === [];
        if (!$this->enabled) {
            $this->report(new CleqException('disabled: missing ' . implode(', ', $missing)));
            return;
        }
        $this->endpoint = rtrim($url, '/') . '/v1/logs';
        $this->key = $key;
        $this->head = '{' . ($project !== '' ? '"project":' . json_encode($project, self::JSON_FLAGS) . ',' : '')
            . '"dataset":' . json_encode($dataset, self::JSON_FLAGS) . ',"entries":[';

        // A WeakReference lets the destructor still run when the app drops the client early.
        $ref = \WeakReference::create($this);
        register_shutdown_function(static function () use ($ref): void {
            $ref->get()?->flush();
        });
    }

    public function __destruct()
    {
        $this->flush();
    }

    /** Number of entries dropped so far (buffer overflow, oversized entry, failed batch). */
    public function dropped(): int
    {
        return $this->dropped;
    }

    /**
     * Queues one entry. Flushes when maxBatchEntries are buffered or the oldest buffered entry is
     * older than flush_interval. `$level` is sent to the gateway raw. Never throws.
     *
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = [], ?\DateTimeInterface $time = null): void
    {
        try {
            if (!$this->enabled || $this->closed) {
                return;
            }
            if ($message === '') {
                // The gateway rejects a whole batch over one empty message.
                $this->dropped++;
                $this->report(new CleqException('entry without a message dropped', null, 1));
                return;
            }
            $json = $this->serialize($level, $message, $context, $time);
            $bytes = strlen($json);
            if ($bytes + self::ENVELOPE_SLACK > $this->maxBatchBytes) {
                $this->dropped++;
                $this->report(new CleqException('entry larger than max_batch_bytes dropped', null, 1));
                return;
            }
            $now = ($this->clock)();
            $this->buffer[] = ['json' => $json, 'bytes' => $bytes, 'at' => $now];
            $over = count($this->buffer) - $this->maxBufferEntries;
            if ($over > 0) {
                array_splice($this->buffer, 0, $over);
                $this->dropped += $over;
            }
            // After a failed flush the gateway is presumed down: keep buffering, retry only on explicit flush/shutdown.
            if ($now >= $this->cooldownUntil
                && (count($this->buffer) >= $this->maxBatchEntries || $now - $this->buffer[0]['at'] >= $this->flushInterval)) {
                $this->flush();
            }
        } catch (\Throwable $e) {
            $this->report(new CleqException('log failed: ' . $this->clean($e->getMessage())));
        }
    }

    /**
     * Sends what is buffered, one batch at a time, within `flush_budget` seconds in total. Stops after the
     * first batch that exhausts its attempts (the rest stays buffered); when the budget runs out, every
     * undelivered entry is dropped. Either failure starts the cooldown. Never throws.
     */
    public function flush(): void
    {
        if (!$this->enabled || $this->flushing) {
            return;
        }
        $this->flushing = true;
        $deadline = ($this->clock)() + $this->flushBudget;
        try {
            while ($this->buffer !== []) {
                $n = 0;
                $size = self::ENVELOPE_SLACK;
                $total = count($this->buffer);
                while ($n < $total && $n < $this->maxBatchEntries && $size + $this->buffer[$n]['bytes'] + 1 <= $this->maxBatchBytes) {
                    $size += $this->buffer[$n]['bytes'] + 1;
                    $n++;
                }
                $batch = array_splice($this->buffer, 0, max($n, 1));
                $result = $this->send($batch, $deadline);
                if ($result === 'timeout') {
                    $lost = count($batch) + count($this->buffer);
                    $this->buffer = [];
                    $this->dropped += $lost;
                    $this->report(new CleqException("flush timed out, {$lost} entries dropped", null, $lost));
                }
                if ($result !== 'ok') {
                    $this->cooldownUntil = ($this->clock)() + $this->failureCooldown;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->report(new CleqException('flush failed: ' . $this->clean($e->getMessage())));
        } finally {
            $this->flushing = false;
        }
    }

    /** Flushes once. Afterwards log() is a no-op. */
    public function close(): void
    {
        $this->flush();
        $this->closed = true;
    }

    /** @param array<string, mixed> $context */
    private function serialize(string $level, string $message, array $context, ?\DateTimeInterface $time): string
    {
        $time ??= new \DateTimeImmutable();
        $out = ['time' => $time->format('Y-m-d\TH:i:s.uP'), 'level' => $level, 'message' => $message];
        if ($context !== []) {
            $out['context'] = $context;
        }
        $flags = self::JSON_FLAGS;
        $json = json_encode($out, $flags);
        if ($json === false) {
            $out['context'] = ['_cleq_error' => 'context not serializable'];
            $json = json_encode($out, $flags);
        }
        return $json === false ? throw new \RuntimeException('entry not serializable') : $json;
    }

    /**
     * Posts one batch with retries until `$deadline`. Returns 'ok', 'failed' (attempts exhausted, already
     * reported and counted as dropped) or 'timeout' (budget ran out; the caller counts and reports).
     *
     * @param list<array{json: string, bytes: int, at: float}> $batch
     */
    private function send(array $batch, float $deadline): string
    {
        $body = $this->head . implode(',', array_column($batch, 'json')) . ']}';
        $headers = ['Authorization: Bearer ' . $this->key, 'Content-Type: application/json'];
        $message = '';
        $status = null;
        for ($attempt = 0; $attempt < $this->maxAttempts; $attempt++) {
            $retryAfter = null;
            $remaining = $deadline - ($this->clock)();
            if ($remaining <= 0) {
                return 'timeout';
            }
            try {
                $res = $this->transport->send($this->endpoint, $headers, $body, min($this->timeout, $remaining));
                if ($res->status >= 200 && $res->status < 300) {
                    return 'ok';
                }
                $detail = '';
                $decoded = json_decode($res->body, true);
                if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])) {
                    $detail = $this->clean($decoded['error']);
                }
                $status = $res->status;
                $message = "gateway answered {$res->status}" . ($detail !== '' ? ": {$detail}" : '');
                if ($res->status !== 429 && $res->status < 500) {
                    break; // 400, 401, 403, 413 and other 4xx are final
                }
                $retryAfter = $res->retryAfter;
            } catch (\Throwable $e) {
                $status = null;
                $message = 'request failed: ' . $this->clean($e->getMessage());
            }
            if ($attempt + 1 < $this->maxAttempts) {
                $wait = $this->backoffMs($attempt, $retryAfter);
                if (($this->clock)() + $wait / 1000 >= $deadline) {
                    return 'timeout'; // never sleep past the deadline
                }
                ($this->sleep)($wait * 1000);
            }
        }
        $n = count($batch);
        $this->dropped += $n;
        $this->report(new CleqException($message, $status, $n));
        return 'failed';
    }

    /** Free text for an error message: the key replaced by [redacted], cut to 200 characters. */
    private function clean(string $text): string
    {
        $text = str_replace($this->key, '[redacted]', $text);
        return preg_match('/^.{0,200}/su', $text, $m) === 1 ? $m[0] : substr($text, 0, 200);
    }

    /** Wait before retry `$attempt` (0-based): full jitter, never less than Retry-After, never more than the cap. */
    private function backoffMs(int $attempt, ?string $retryAfter): int
    {
        $exp = min($this->retryMaxMs, $this->retryBaseMs * (2 ** $attempt));
        $wait = mt_rand(0, max(0, $exp));
        return min($this->retryMaxMs, max($wait, $this->retryAfterMs($retryAfter)));
    }

    /** Milliseconds a Retry-After header asks for (delta-seconds or HTTP date); 0 when absent or unparsable. */
    private function retryAfterMs(?string $header): int
    {
        $v = trim((string) $header);
        if ($v === '') {
            return 0;
        }
        if (ctype_digit($v)) {
            return (int) min((float) $v, 86400.0) * 1000;
        }
        $at = strtotime($v);
        return $at === false ? 0 : max(0, ($at - time()) * 1000);
    }

    private function report(CleqException $e): void
    {
        try {
            ($this->onError)($e);
        } catch (\Throwable) {
        }
    }
}
