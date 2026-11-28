<?php

declare(strict_types=1);

namespace Cleq\Tests\Monolog;

use Cleq\CleqException;
use Cleq\Client;
use Cleq\Monolog\CleqHandler;
use Cleq\Response;
use Cleq\Tests\FakeTransport;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

final class CleqHandlerTest extends TestCase
{
    private function client(FakeTransport $t): Client
    {
        return new Client(['url' => 'http://gw.test', 'key' => 'k', 'dataset' => 'app', 'env' => [], 'on_error' => static function (CleqException $e): void {}, 'sleep' => static function (int $us): void {}], $t);
    }

    public function testMapsRecordsToEntries(): void
    {
        $t = new FakeTransport();
        $log = new Logger('app', [new CleqHandler($this->client($t))]);
        $log->pushProcessor(static fn ($r) => $r->with(extra: $r->message === 'careful' ? ['req' => 'abc'] : []));
        $log->info('order created', ['order' => 8811]);
        $log->warning('careful');
        $log->debug('d');
        $log->critical('c');
        $log->error('charge failed', ['exception' => new \RuntimeException('charge failed', 7)]);
        $log->close();

        $this->assertCount(1, $t->calls);
        $e = $t->body()['entries'];
        $this->assertSame(['INFO', 'WARNING', 'DEBUG', 'CRITICAL', 'ERROR'], array_column($e, 'level'));
        $this->assertSame(['order' => 8811], $e[0]['context']);
        $this->assertSame(['extra' => ['req' => 'abc']], $e[1]['context']);
        $this->assertArrayNotHasKey('extra', $e[0]['context']);
        $ex = $e[4]['context']['exception'];
        $this->assertSame(['class', 'message', 'code', 'file', 'trace'], array_keys($ex));
        $this->assertSame(\RuntimeException::class, $ex['class']);
        $this->assertSame(7, $ex['code']);
        $this->assertMatchesRegularExpression('/CleqHandlerTest\.php:\d+$/', $ex['file']);
        $this->assertIsString($ex['trace']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $e[0]['time']);
    }

    public function testHandlerLevelFilters(): void
    {
        $t = new FakeTransport();
        $log = new Logger('app', [new CleqHandler($this->client($t), Level::Warning)]);
        $log->info('nope');
        $log->close();
        $this->assertCount(0, $t->calls);
    }

    public function testHandlerNeverThrowsWhenGatewayFails(): void
    {
        $t = FakeTransport::always(new Response(500, '', null));
        $h = new CleqHandler($this->client($t));
        $log = new Logger('app', [$h]);
        $log->error('x', ['exception' => new \LogicException('y')]);
        $log->close();
        $this->assertSame(1, $h->client()->dropped());
    }

    public function testEmptyMessageFallsBackToExceptionMessage(): void
    {
        $t = new FakeTransport();
        $log = new Logger('app', [new CleqHandler($this->client($t))]);
        $log->error('', ['exception' => new \LogicException('boom')]);
        $log->close();
        $this->assertSame('boom', $t->body()['entries'][0]['message']);
    }

    public function testEmptyMessageWithoutExceptionIsCounted(): void
    {
        $t = new FakeTransport();
        $h = new CleqHandler($this->client($t));
        (new Logger('app', [$h]))->error('');
        $h->close();
        $this->assertCount(0, $t->calls);
        $this->assertSame(1, $h->client()->dropped());
    }
}
