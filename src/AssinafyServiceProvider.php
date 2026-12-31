<?php

declare(strict_types=1);

namespace Assinafy\Laravel;

use Assinafy\SDK\AssinafyClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class AssinafyServiceProvider extends ServiceProvider
{
    /** Bind the manager and the configured workspace client; no request is made. */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/assinafy.php', 'assinafy');

        $this->app->singleton(Assinafy::class);
        $this->app->bind(AssinafyClient::class, fn (Application $app) => $app->make(Assinafy::class)->client());
    }

    /** Register the webhook route and the publishable config and migration. */
    public function boot(): void
    {
        if (filled(config('assinafy.webhook.path'))) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/webhook.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/assinafy.php' => config_path('assinafy.php')], 'assinafy-config');
            $this->publishesMigrations(
                [__DIR__ . '/../database/migrations' => database_path('migrations')],
                'assinafy-migrations',
            );
        }
    }
}
