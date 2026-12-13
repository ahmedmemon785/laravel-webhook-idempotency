<?php

namespace DigisysAlpha\WebhookIdempotency;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

class IdempotencyServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->aliasMiddleware('webhook.idempotent', EnsureWebhookIsIdempotent::class);

        $this->publishes([
            __DIR__ . '/../config/webhook-idempotency.php' => config_path('webhook-idempotency.php'),
        ], 'config');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/webhook-idempotency.php', 'webhook-idempotency');

        $this->app->singleton(KeyResolvers::class);
    }
}
