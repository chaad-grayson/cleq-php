<?php

declare(strict_types=1);

namespace Cleq\Laravel;

use Cleq\Client;
use Cleq\Monolog\CleqHandler;
use Monolog\Logger;

/** Laravel `custom` channel factory: `['driver' => 'custom', 'via' => CreateCleqLogger::class]`. */
final class CreateCleqLogger
{
    /** @param array<string, mixed> $config */
    public function __invoke(array $config): Logger
    {
        // Inside Laravel the provider's shared client is reused; elsewhere the channel builds its own.
        $client = function_exists('app') && app()->bound(Client::class)
            ? app(Client::class)
            : new Client($config['options'] ?? []);
        return new Logger($config['name'] ?? 'cleq', [new CleqHandler($client, $config['level'] ?? 'debug')]);
    }
}
