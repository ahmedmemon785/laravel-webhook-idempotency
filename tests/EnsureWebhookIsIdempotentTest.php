<?php

namespace DigisysAlpha\WebhookIdempotency\Tests;

use DigisysAlpha\WebhookIdempotency\EnsureWebhookIsIdempotent;
use DigisysAlpha\WebhookIdempotency\IdempotencyServiceProvider;
use DigisysAlpha\WebhookIdempotency\KeyResolvers;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;

class EnsureWebhookIsIdempotentTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [IdempotencyServiceProvider::class];
    }

    private function jsonRequest(string $body): Request
    {
        $request = Request::create('/webhook', 'POST', [], [], [], [], $body);
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }

    private function decode($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    public function test_first_delivery_is_processed(): void
    {
        $request = $this->jsonRequest('{"id":"evt_1"}');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);

        $response = $middleware->handle($request, fn () => response()->json(['status' => 'ok']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $this->decode($response)['status']);
    }

    public function test_retried_delivery_with_same_key_gets_the_real_response_back(): void
    {
        $request = $this->jsonRequest('{"id":"evt_2"}');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $handlerCalls = 0;
        $next = function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        };

        $middleware->handle($request, $next);
        $second = $middleware->handle($request, $next);

        $this->assertSame(1, $handlerCalls);
        $this->assertSame('ok', $this->decode($second)['status']);
        $this->assertSame('true', $second->headers->get('X-Webhook-Idempotency-Replay'));
    }

    public function test_duplicate_delivery_gets_the_real_cached_response_back_not_a_generic_stub(): void
    {
        $request = $this->jsonRequest('{"id":"evt_replay"}');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $next = fn () => response()->json(['status' => 'ok', 'processed' => 'order_123'], 201);

        $first = $middleware->handle($request, $next);
        $second = $middleware->handle($request, fn () => response()->json(['status' => 'should_not_run']));

        $this->assertSame(201, $first->getStatusCode());
        $this->assertSame(201, $second->getStatusCode());
        $this->assertSame('order_123', $this->decode($second)['processed']);
        $this->assertSame('true', $second->headers->get('X-Webhook-Idempotency-Replay'));
    }

    public function test_concurrent_in_flight_duplicate_with_no_cached_response_yet_gets_a_generic_stub(): void
    {
        // No $next ever runs here for the real first delivery, so the claim
        // is taken but no response snapshot is ever stored — simulating a
        // second delivery that races in while the first is still being
        // processed.
        $request = $this->jsonRequest('{"id":"evt_in_flight"}');

        $cache = $this->app->make(Cache::class);
        $cache->add('webhook-idempotency:payload-id:evt_in_flight', true, 86400);

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $response = $middleware->handle($request, fn () => response()->json(['status' => 'should_not_run']));

        $this->assertSame('duplicate_ignored', $this->decode($response)['status']);
    }

    public function test_failed_handler_releases_the_claim_so_retry_is_processed(): void
    {
        $request = $this->jsonRequest('{"id":"evt_3"}');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);

        $middleware->handle($request, fn () => response()->json(['status' => 'error'], 500));
        $handlerCalls = 0;
        $retry = $middleware->handle($request, function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        });

        $this->assertSame(1, $handlerCalls);
        $this->assertSame('ok', $this->decode($retry)['status']);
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

        $first = $this->jsonRequest($body);
        $first->headers->set('Stripe-Signature', 't=1700000000,v1=' . hash('sha256', 'attempt-1'));

        $second = $this->jsonRequest($body);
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
        $this->assertSame('ok', $this->decode($retry)['status']);
        $this->assertSame('true', $retry->headers->get('X-Webhook-Idempotency-Replay'));
    }

    public function test_per_provider_key_resolver_is_used_when_registered(): void
    {
        $resolvers = $this->app->make(KeyResolvers::class);
        $resolvers->register('stripe', fn (Request $request) => $request->input('data.object.id'));

        // Two different top-level "id" values (so the global payload_id_field
        // fallback would treat these as different events), but the same
        // nested id the custom resolver is told to look at instead.
        $first = $this->jsonRequest(json_encode([
            'id' => 'evt_outer_1',
            'data' => ['object' => ['id' => 'cs_same_session']],
        ]));
        $second = $this->jsonRequest(json_encode([
            'id' => 'evt_outer_2',
            'data' => ['object' => ['id' => 'cs_same_session']],
        ]));

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $handlerCalls = 0;
        $next = function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        };

        $middleware->handle($first, $next, 'stripe');
        $middleware->handle($second, $next, 'stripe');

        $this->assertSame(1, $handlerCalls);
    }

    public function test_without_a_registered_resolver_the_provider_name_still_namespaces_the_default_key(): void
    {
        // Same payload id, but different provider name param -> different
        // cache key, so they must not cross-dedupe.
        $request = $this->jsonRequest('{"id":"evt_shared"}');

        $middleware = $this->app->make(EnsureWebhookIsIdempotent::class);
        $handlerCalls = 0;
        $next = function () use (&$handlerCalls) {
            $handlerCalls++;

            return response()->json(['status' => 'ok']);
        };

        $middleware->handle($request, $next, 'stripe');
        $middleware->handle($request, $next, 'paypal');

        $this->assertSame(2, $handlerCalls);
    }
}
