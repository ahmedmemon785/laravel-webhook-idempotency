<?php

namespace DigisysAlpha\WebhookIdempotency\Tests;

use DigisysAlpha\WebhookIdempotency\EnsureWebhookIsIdempotent;
use DigisysAlpha\WebhookIdempotency\IdempotencyServiceProvider;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;

class EnsureWebhookIsIdempotentTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [IdempotencyServiceProvider::class];
    }

    public function test_first_delivery_is_processed(): void
    {
        $request = Request::create('/webhook', 'POST', [], [], [], [], '{"id":"evt_1"}');
        $request->headers->set('X-Idempotency-Key', 'evt_1');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);

        $response = $middleware->handle($request, fn () => response()->json(['status' => 'ok']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getData(true)['status']);
    }

    public function test_retried_delivery_with_same_key_is_short_circuited(): void
    {
        $request = Request::create('/webhook', 'POST', [], [], [], [], '{"id":"evt_2"}');
        $request->headers->set('X-Idempotency-Key', 'evt_2');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $handlerCalls = 0;
        $next = function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        };

        $middleware->handle($request, $next);
        $second = $middleware->handle($request, $next);

        $this->assertSame(1, $handlerCalls);
        $this->assertSame('duplicate_ignored', $second->getData(true)['status']);
    }

    public function test_failed_handler_releases_the_claim_so_retry_is_processed(): void
    {
        $request = Request::create('/webhook', 'POST', [], [], [], [], '{"id":"evt_3"}');
        $request->headers->set('X-Idempotency-Key', 'evt_3');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);

        $middleware->handle($request, fn () => response()->json(['status' => 'error'], 500));
        $handlerCalls = 0;
        $retry = $middleware->handle($request, function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        });

        $this->assertSame(1, $handlerCalls);
        $this->assertSame('ok', $retry->getData(true)['status']);
    }
}
