<?php

declare(strict_types=1);

namespace Cleq\Tests;

use Cleq\CurlTransport;
use Cleq\TransportException;
use PHPUnit\Framework\TestCase;

final class CurlTransportTest extends TestCase
{
    private static $proc;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/gateway.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        // Wait for the server, but never forever.
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', self::$port, $e, $s, 0.1);
            if ($c) {
                fclose($c);
                return;
            }
            usleep(100000);
        }
        self::tearDownAfterClass();
        self::fail('fixture server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$proc)) {
            proc_terminate(self::$proc, 9);
            proc_close(self::$proc);
            self::$proc = null;
        }
    }

    public function testSendsAndReadsStatusBodyRetryAfter(): void
    {
        $url = 'http://127.0.0.1:' . self::$port . '/v1/logs?status=429&retry_after=7';
        $res = (new CurlTransport())->send($url, ['Authorization: Bearer k', 'Content-Type: application/json'], '{"a":1}', 2.0);
        $this->assertSame(429, $res->status);
        $this->assertSame('7', $res->retryAfter);
        $echo = json_decode($res->body, true);
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('/v1/logs', $echo['path']);
        $this->assertSame('Bearer k', $echo['auth']);
        $this->assertSame('application/json', $echo['content_type']);
        $this->assertSame('{"a":1}', $echo['body']);
    }

    public function testNoRetryAfterIsNull(): void
    {
        $res = (new CurlTransport())->send('http://127.0.0.1:' . self::$port . '/v1/logs', [], '{}', 2.0);
        $this->assertSame(200, $res->status);
        $this->assertNull($res->retryAfter);
    }

    public function testConnectionErrorThrowsTransportException(): void
    {
        $this->expectException(TransportException::class);
        (new CurlTransport())->send('http://127.0.0.1:1/v1/logs', [], '{}', 1.0);
    }
}
