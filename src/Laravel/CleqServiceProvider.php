<?php

declare(strict_types=1);

namespace Cleq\Laravel;

use Cleq\Client;
use Illuminate\Support\ServiceProvider;

/** Binds one shared client per process and flushes it after the response. Only Laravel loads this class. */
final class CleqServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Client::class, fn ($app) => new Client($app['config']->get('logging.channels.cleq.options', [])));
    }

    public function boot(): void
    {
        $this->app->terminating(fn () => $this->app->make(Client::class)->flush());
    }
}
