<?php

declare(strict_types=1);

namespace Cleq\Monolog;

use Cleq\Client;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/** Sends Monolog records to CLEQ. The level goes out raw (e.g. "WARNING"); the gateway maps it. */
final class CleqHandler extends AbstractProcessingHandler
{
    private readonly Client $client;

    /** @param Client|array<string, mixed> $client A ready client or the options to build one. */
    public function __construct(Client|array $client = [], int|string|Level $level = Level::Debug, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $this->client = $client instanceof Client ? $client : new Client($client);
    }

    public function client(): Client
    {
        return $this->client;
    }

    protected function write(LogRecord $record): void
    {
        try {
            $context = self::normalize($record->context);
            if ($record->extra !== []) {
                $context['extra'] = self::normalize($record->extra);
            }
            $message = $record->message;
            $ex = $record->context['exception'] ?? null;
            if ($message === '' && $ex instanceof \Throwable) {
                $message = $ex->getMessage();
            }
            $this->client->log($record->level->getName(), $message, $context, $record->datetime);
        } catch (\Throwable) {
            // Logging must never break the app.
        }
    }

    public function close(): void
    {
        $this->client->flush();
        parent::close();
    }

    public function reset(): void
    {
        $this->client->flush();
        parent::reset();
    }

    /** Replaces exceptions (at any depth) with `{class, message, code, file, trace}`. */
    private static function normalize(array $data, int $depth = 0): array
    {
        foreach ($data as $k => $v) {
            if ($v instanceof \Throwable) {
                $data[$k] = [
                    'class' => $v::class, 'message' => $v->getMessage(), 'code' => $v->getCode(),
                    'file' => $v->getFile() . ':' . $v->getLine(), 'trace' => $v->getTraceAsString(),
                ];
            } elseif (is_array($v) && $depth < 5) {
                $data[$k] = self::normalize($v, $depth + 1);
            }
        }
        return $data;
    }
}
