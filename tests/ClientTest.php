<?php

declare(strict_types=1);

namespace Cleq\Tests;

use Cleq\CleqException;
use Cleq\Client;
use Cleq\Response;
use Cleq\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const KEY = 'cleq_ingest_SECRETSECRETSECRETSECRETSECRET1';

    private float $now = 1000.0;
    /** @var list<int> */
    private array $sleeps = [];
    /** @var list<CleqException> */
    private array $errors = [];

    private function client(FakeTransport $t, array $o = []): Client
    {
        return new Client($o + [
            'url' => 'http://gw.test/', 'key' => self::KEY, 'dataset' => 'app', 'env' => [],
            'clock' => fn () => $this->now,
            'sleep' => function (int $us) { $this->sleeps[] = $us; $this->now += $us / 1e6; },
            'on_error' => function (CleqException $e) { $this->errors[] = $e; },
        ], $t);
    }

    public function testSendsBatchWithProjectDatasetAndBearer(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t, ['project' => 'shop']);
        $c->log('INFO', 'hello', ['user' => 7], new \DateTimeImmutable('2026-11-26T10:00:00.123456+01:00'));
        $c->flush();
        $this->assertCount(1, $t->calls);
        $this->assertSame('http://gw.test/v1/logs', $t->calls[0]['url']);
        $this->assertContains('Authorization: Bearer ' . self::KEY, $t->calls[0]['headers']);
        $this->assertContains('Content-Type: application/json', $t->calls[0]['headers']);
        $this->assertSame(2.0, $t->calls[0]['timeout']);
        $this->assertSame([
            'project' => 'shop', 'dataset' => 'app',
            'entries' => [['time' => '2026-11-26T10:00:00.123456+01:00', 'level' => 'INFO', 'message' => 'hello', 'context' => ['user' => 7]]],
        ], $t->body());
    }

    public function testEmptyMessageIsSkippedAndCounted(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('INFO', 'a');
        $c->log('INFO', '');
        $c->log('INFO', 'b');
        $c->flush();
        $this->assertCount(1, $t->calls);
        $this->assertSame(['a', 'b'], array_column($t->body()['entries'], 'message'));
        $this->assertSame(1, $c->dropped());
        $this->assertCount(1, $this->errors);
    }

    public function testDefaultTimeIsRfc3339WithMicroseconds(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', 'x');
        $c->flush();
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}(Z|[+-]\d\d:\d\d)$/', $t->body()['entries'][0]['time']);
    }

    public function testOmitsProjectAndEmptyContext(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', 'x');
        $c->flush();
        $b = $t->body();
        $this->assertArrayNotHasKey('project', $b);
        $this->assertArrayNotHasKey('context', $b['entries'][0]);
    }

    public function testReadsEnv(): void
    {
        $t = new FakeTransport();
        $c = new Client(['env' => [
            'CLEQ_INGEST_URL' => 'http://env.test', 'CLEQ_INGEST_KEY' => 'k', 'CLEQ_DATASET' => 'd', 'CLEQ_PROJECT' => 'p',
        ]], $t);
        $c->log('info', 'x');
        $c->flush();
        $this->assertSame('http://env.test/v1/logs', $t->calls[0]['url']);
        $this->assertSame('p', $t->body()['project']);
        $this->assertSame('d', $t->body()['dataset']);
    }

    public function testOptionsWinOverEnv(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t, ['env' => ['CLEQ_DATASET' => 'other']]);
        $c->log('info', 'x');
        $c->flush();
        $this->assertSame('app', $t->body()['dataset']);
    }

    public function testMissingConfigReportsOnceAndIsNoop(): void
    {
        $t = new FakeTransport();
        $c = new Client(['env' => [], 'on_error' => function (CleqException $e) { $this->errors[] = $e; }], $t);
        $c->log('info', 'x');
        $c->flush();
        $c->close();
        $this->assertCount(0, $t->calls);
        $this->assertCount(1, $this->errors);
        $this->assertSame('disabled: missing url, key, dataset', $this->errors[0]->getMessage());
    }

    public function testFlushesAtMaxBatchEntries(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        for ($i = 0; $i < 999; $i++) {
            $c->log('info', "m$i");
        }
        $this->assertCount(0, $t->calls);
        $c->log('info', 'last');
        $this->assertCount(1, $t->calls);
        $this->assertCount(1000, $t->body()['entries']);
    }

    public function testFlushesWhenOldestEntryOlderThanInterval(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', 'a');
        $this->now += 0.9;
        $c->log('info', 'b');
        $this->assertCount(0, $t->calls);
        $this->now += 0.2;
        $c->log('info', 'c');
        $this->assertCount(1, $t->calls);
        $this->assertCount(3, $t->body()['entries']);
    }

    public function testSplitsByMaxBatchBytes(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t, ['max_batch_bytes' => 3000]);
        for ($i = 0; $i < 4; $i++) {
            $c->log('info', str_repeat('x', 900));
        }
        $c->flush();
        $this->assertGreaterThan(1, count($t->calls));
        $total = 0;
        foreach ($t->calls as $i => $call) {
            $this->assertLessThanOrEqual(3000, strlen($call['body']));
            $total += count($t->body($i)['entries']);
        }
        $this->assertSame(4, $total);
    }

    public function testDropsOversizedEntry(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t, ['max_batch_bytes' => 3000]);
        $c->log('info', str_repeat('x', 5000));
        $c->flush();
        $this->assertCount(0, $t->calls);
        $this->assertSame(1, $c->dropped());
        $this->assertCount(1, $this->errors);
        $this->assertSame(1, $this->errors[0]->dropped);
    }

    public function testBufferCapDropsOldest(): void
    {
        $t = FakeTransport::always(new TransportException('down'));
        $c = $this->client($t, ['max_buffer_entries' => 10]);
        for ($i = 0; $i < 15; $i++) {
            $c->log('info', "m$i");
        }
        $this->assertSame(5, $c->dropped());
        $t = new FakeTransport();
        $c = $this->client($t, ['max_buffer_entries' => 10]);
        for ($i = 0; $i < 15; $i++) {
            $c->log('info', "m$i");
        }
        $c->flush();
        $msgs = array_column($t->body()['entries'], 'message');
        $this->assertSame(range(5, 14), array_map(fn ($m) => (int) substr($m, 1), $msgs));
    }

    public function testRetries429And5xxAndNetworkErrors(): void
    {
        $t = new FakeTransport(new Response(429, '', null), new Response(503, '', null), new TransportException('boom'), new Response(200, '', null));
        $c = $this->client($t);
        $c->log('info', 'x');
        $c->flush();
        $this->assertCount(4, $t->calls);
        $this->assertCount(3, $this->sleeps);
        $this->assertSame([], $this->errors);
        $this->assertSame(0, $c->dropped());
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        $t = FakeTransport::always(new Response(500, '{"error":"nope"}', null));
        $c = $this->client($t);
        $c->log('info', 'a');
        $c->log('info', 'b');
        $c->flush();
        $this->assertCount(5, $t->calls);
        $this->assertCount(4, $this->sleeps);
        $this->assertCount(1, $this->errors);
        $this->assertSame(2, $this->errors[0]->dropped);
        $this->assertSame(500, $this->errors[0]->status);
        $this->assertSame('gateway answered 500: nope', $this->errors[0]->getMessage());
        $this->assertSame(2, $c->dropped());
    }

    public function testMaxAttemptsIsAtLeastOne(): void
    {
        $t = FakeTransport::always(new Response(500, '', null));
        $c = $this->client($t, ['max_attempts' => 0]);
        $c->log('info', 'a');
        $c->flush();
        $this->assertCount(1, $t->calls);
    }

    public static function finalStatuses(): array
    {
        return [[400], [401], [403], [413]];
    }

    #[DataProvider('finalStatuses')]
    public function testNoRetryOn400_401_403_413(int $status): void
    {
        $t = FakeTransport::always(new Response($status, '{"error":"bad"}', null));
        $c = $this->client($t);
        $c->log('info', 'x');
        $c->flush();
        $this->assertCount(1, $t->calls);
        $this->assertSame([], $this->sleeps);
        $this->assertSame($status, $this->errors[0]->status);
        $this->assertSame(1, $this->errors[0]->dropped);
    }

    public function testErrorDetailTruncatedTo200(): void
    {
        $t = new FakeTransport(new Response(400, json_encode(['error' => str_repeat('é', 500)]), null));
        $c = $this->client($t);
        $c->log('info', 'x');
        $c->flush();
        $this->assertSame('gateway answered 400: ' . str_repeat('é', 200), $this->errors[0]->getMessage());
    }

    public function testRetryAfterIsMinimumWaitCappedAtMax(): void
    {
        $t = new FakeTransport(new Response(429, '', '1'), new Response(429, '', '3600'), new Response(200, '', null));
        $c = $this->client($t, ['retry_base_ms' => 1, 'retry_max_ms' => 2000, 'flush_budget' => 100.0]);
        $c->log('info', 'x');
        $c->flush();
        $this->assertSame([1_000_000, 2_000_000], $this->sleeps);
    }

    public function testRetryAfterHttpDate(): void
    {
        $t = new FakeTransport(new Response(429, '', gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'), new Response(200, '', null));
        $c = $this->client($t, ['retry_base_ms' => 1, 'retry_max_ms' => 60000, 'flush_budget' => 100.0]);
        $c->log('info', 'x');
        $c->flush();
        $this->assertGreaterThanOrEqual(28_000_000, $this->sleeps[0]);
        $this->assertLessThanOrEqual(30_000_000, $this->sleeps[0]);
    }

    public function testBackoffWithinBounds(): void
    {
        $t = FakeTransport::always(new Response(503, '', null));
        $c = $this->client($t, ['max_attempts' => 5]);
        for ($round = 0; $round < 20; $round++) {
            $this->sleeps = [];
            $c->log('info', 'x');
            $c->flush();
            foreach ($this->sleeps as $n => $us) {
                $this->assertGreaterThanOrEqual(0, $us);
                $this->assertLessThanOrEqual(min(1000, 100 * 2 ** $n) * 1000, $us);
            }
        }
    }

    public function testErrorsNeverContainKey(): void
    {
        foreach ([new Response(401, '{"error":"bad key"}', null), new TransportException('connect failed')] as $answer) {
            $this->errors = [];
            $c = $this->client(FakeTransport::always($answer));
            $c->log('info', 'x');
            $c->flush();
            $this->assertNotEmpty($this->errors);
            foreach ($this->errors as $e) {
                $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testDefaultOnErrorWritesAtMostOncePer10Seconds(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cleq');
        $old = ini_set('error_log', $file);
        try {
            $c = new Client([
                'url' => 'http://gw.test', 'key' => self::KEY, 'dataset' => 'app', 'env' => [], 'max_attempts' => 1,
                'clock' => fn () => $this->now,
            ], FakeTransport::always(new Response(400, '', null)));
            foreach ([0.0, 5.0, 11.0] as $dt) {
                $this->now = 1000.0 + $dt;
                $c->log('info', 'x');
                $c->flush();
            }
        } finally {
            ini_set('error_log', $old === false ? '' : $old);
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($file)));
        unlink($file);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('cleq: gateway answered 400', reset($lines));
        $this->assertStringNotContainsString(self::KEY, implode("\n", $lines));
    }

    public function testInvalidUtf8ContextIsSentNotThrown(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', "bad \xff message", ['k' => "v\xfe"]);
        $c->flush();
        $this->assertSame([], $this->errors);
        $e = $t->body()['entries'][0];
        $this->assertStringContainsString('message', $e['message']);
        $this->assertArrayHasKey('k', $e['context']);
    }

    public function testUnserializableContextKeepsTheLine(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', 'kept', ['nan' => NAN]);
        $c->flush();
        $this->assertSame('kept', $t->body()['entries'][0]['message']);
    }

    public function testLogAndFlushNeverThrow(): void
    {
        $c = $this->client(FakeTransport::always(new \Error('kaboom')), [
            'on_error' => function () { throw new \RuntimeException('handler broke'); },
        ]);
        $c->log('info', 'x', ['o' => new class implements \JsonSerializable {
            public function jsonSerialize(): never { throw new \Exception('no'); }
        }]);
        $c->flush();
        $c->close();
        $this->addToAssertionCount(1);
    }

    public function testCloseFlushesAndDestructorFlushes(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $c->log('info', 'a');
        $c->close();
        $this->assertCount(1, $t->calls);
        $c->log('info', 'ignored');
        $c->flush();
        $this->assertCount(1, $t->calls);

        $t2 = new FakeTransport();
        $c2 = $this->client($t2);
        $c2->log('info', 'b');
        unset($c2);
        $this->assertCount(1, $t2->calls);
    }

    public function testFlushStopsAtBudgetAndCountsDropped(): void
    {
        $t = FakeTransport::always(new Response(503, '', null));
        $t->onSend = function () { $this->now += 1.0; };
        $c = $this->client($t, ['max_batch_bytes' => 3000, 'retry_base_ms' => 0, 'retry_max_ms' => 0, 'flush_budget' => 3.0]);
        for ($i = 0; $i < 6; $i++) {
            $c->log('info', str_repeat('x', 900));
        }
        $start = $this->now;
        $c->flush();
        $this->assertLessThanOrEqual(3.0, $this->now - $start);
        $this->assertSame(6, $c->dropped());
        $this->assertCount(1, $this->errors);
        $this->assertSame('flush timed out, 6 entries dropped', $this->errors[0]->getMessage());
        $this->assertSame(6, $this->errors[0]->dropped);
    }

    public function testCooldownSkipsTriggeredFlushes(): void
    {
        $t = FakeTransport::always(new Response(500, '', null));
        $c = $this->client($t, ['max_attempts' => 1]);
        $c->log('info', 'x');
        $c->flush();
        $this->assertCount(1, $t->calls);
        for ($i = 0; $i < 1000; $i++) {
            $c->log('info', "m$i");
        }
        $this->now += 1.1;
        $c->log('info', 'late');
        $this->assertCount(1, $t->calls);
        $this->now += 10.0;
        $c->log('info', 'after');
        $this->assertCount(2, $t->calls);
    }

    public function testExplicitFlushDuringCooldownMakesOneBudgetedAttempt(): void
    {
        $t = FakeTransport::always(new Response(500, '', null));
        $c = $this->client($t, ['max_attempts' => 1, 'timeout' => 5.0, 'flush_budget' => 3.0]);
        $c->log('info', 'a');
        $c->flush();
        $c->log('info', 'b');
        $c->flush();
        $this->assertCount(2, $t->calls);
        $this->assertSame(3.0, $t->calls[1]['timeout']);
    }

    public function testTransportMessageIsRedactedAndTruncated(): void
    {
        $t = FakeTransport::always(new TransportException(str_repeat('a', 190) . self::KEY . str_repeat('b', 300)));
        $c = $this->client($t, ['max_attempts' => 1]);
        $c->log('info', 'x');
        $c->flush();
        $m = $this->errors[0]->getMessage();
        $this->assertStringNotContainsString(self::KEY, $m);
        $this->assertStringNotContainsString('SECRET', $m);
        $this->assertStringContainsString('[redacted]', $m);
        $this->assertLessThanOrEqual(strlen('request failed: ') + 200, strlen($m));
    }

    public function testInvalidUtf8DatasetStillProducesValidJson(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t, ['dataset' => "ap\xffp", 'project' => "pr\xfe"]);
        $c->log('info', 'x');
        $c->flush();
        $this->assertSame(1, count($t->body()['entries']));
    }
}
