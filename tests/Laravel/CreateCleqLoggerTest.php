<?php

declare(strict_types=1);

namespace Cleq\Tests\Laravel;

use Cleq\Laravel\CreateCleqLogger;
use Cleq\Monolog\CleqHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

final class CreateCleqLoggerTest extends TestCase
{
    public function testBuildsLoggerWithoutLaravel(): void
    {
        $this->assertFalse(class_exists(\Illuminate\Support\ServiceProvider::class, false));
        $logger = (new CreateCleqLogger())(['options' => ['url' => 'http://gw.test', 'key' => 'k', 'dataset' => 'app', 'env' => []], 'level' => 'warning']);
        $this->assertSame('cleq', $logger->getName());
        $handlers = $logger->getHandlers();
        $this->assertCount(1, $handlers);
        $this->assertInstanceOf(CleqHandler::class, $handlers[0]);
        $this->assertSame(Level::Warning, $handlers[0]->getLevel());
    }
}
