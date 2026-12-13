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

    public function test_stripe_style_retry_is_deduped_even_though_the_signature_header_differs(): void
    {
        // This is what a REAL Stripe retry looks like: the event id in the
        // body is identical, but Stripe-Signature carries a fresh timestamp
        // (and therefore a different value) on every delivery attempt. If
        // the signature header were ever checked before the payload id,
        // this would NOT dedupe — that was the bug this test guards
        // against.
        $body = '{"id":"evt_stripe_retry","type":"checkout.session.completed"}';

        $first = Request::create('/webhook', 'POST', [], [], [], [], $body);
        $first->headers->set('Stripe-Signature', 't=1700000000,v1=' . hash('sha256', 'attempt-1'));

        $second = Request::create('/webhook', 'POST', [], [], [], [], $body);
        $second->headers->set('Stripe-Signature', 't=1700000120,v1=' . hash('sha256', 'attempt-2'));

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $handlerCalls = 0;
        $next = function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        };

        $middleware->handle($first, $next);
        $retry = $middleware->handle($second, $next);

        $this->assertSame(1, $handlerCalls);
        $this->assertSame('duplicate_ignored', $retry->getData(true)['status']);
    }
}
