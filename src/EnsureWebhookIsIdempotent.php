<?php

namespace DigisysAlpha\WebhookIdempotency;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dedupes webhook deliveries that a provider retries after a slow or
 * dropped response. Keys on the provider's own event/delivery id when
 * present, falling back to a hash of the raw payload. A retried delivery
 * of an already-completed request gets back the real original response
 * (status, whitelisted headers, body), not a generic stub — so a provider
 * that inspects the response body on a "duplicate" still sees what it
 * expects.
 */
class EnsureWebhookIsIdempotent
{
    public function __construct(private Cache $cache, private KeyResolvers $resolvers)
    {
    }

    public function handle(Request $request, Closure $next, ?string $provider = null): Response
    {
        $key = $this->resolveKey($request, $provider);
        $cacheKey = 'webhook-idempotency:' . $key;
        $ttl = (int) config('webhook-idempotency.ttl_seconds', 86400);

        // Atomically claim the key. If another request (or a retried
        // delivery) already claimed it, short-circuit instead of
        // reprocessing.
        $claimed = $this->cache->add($cacheKey, true, $ttl);

        if (! $claimed) {
            $stored = $this->cache->get($cacheKey);

            // $stored is an array once the first delivery has finished
            // successfully — replay its real response. If it is still the
            // boolean claim sentinel, the first delivery is still being
            // processed (a genuine concurrent retry, not a snapshot yet);
            // in that case there's nothing to replay, so tell the provider
            // this is a duplicate being handled rather than guessing at a
            // response body.
            if (is_array($stored)) {
                return $this->replay($stored);
            }

            return response()->json(
                ['status' => 'duplicate_ignored'],
                (int) config('webhook-idempotency.duplicate_status', 200)
            );
        }

        $response = $next($request);

        // Only keep the claim if the handler actually succeeded. A 4xx/5xx
        // means the provider will retry, and that retry should be allowed
        // through, not swallowed as a duplicate.
        if ($response->getStatusCode() >= 400) {
            $this->cache->forget($cacheKey);
        } else {
            $this->cache->put($cacheKey, $this->snapshot($response), $ttl);
        }

        return $response;
    }

    private function resolveKey(Request $request, ?string $provider): string
    {
        $prefix = $provider ? $provider . ':' : '';

        // A registered per-provider resolver wins when it returns a value —
        // this is for the cases the global config can't express, e.g. the
        // event id living at a nested payload path for one provider only.
        if ($provider && $this->resolvers->has($provider)) {
            $resolved = $this->resolvers->resolve($provider, $request);

            if ($resolved !== null && $resolved !== '') {
                return $prefix . 'resolved:' . $resolved;
            }
        }

        // Checked next: this field in the body is used as the idempotency
        // key when present. Most providers (Stripe included) repeat the
        // same event id across every retry of that event, which is
        // exactly what a stable dedup key needs.
        $idField = config('webhook-idempotency.payload_id_field');

        if ($idField && $request->filled($idField)) {
            return $prefix . 'payload-id:' . $request->input($idField);
        }

        // Checked last, in order: the first header present on the request.
        // A signature header (e.g. Stripe-Signature) must NOT be in this
        // list by default — most providers recompute the signature on
        // every delivery attempt (Stripe embeds the delivery timestamp in
        // it), so it differs between the original delivery and its retry
        // even though it is the same event. Only list headers the provider
        // documents as a stable, repeat-safe delivery/request id.
        $headerKeys = config('webhook-idempotency.header_keys', []);

        foreach ($headerKeys as $header) {
            if ($request->hasHeader($header)) {
                return $prefix . $header . ':' . $request->header($header);
            }
        }

        return $prefix . 'payload-hash:' . hash('sha256', $request->getContent());
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function snapshot(Response $response): array
    {
        $allowedHeaders = config('webhook-idempotency.replay_headers', ['Content-Type']);
        $headers = [];

        foreach ($allowedHeaders as $header) {
            if ($response->headers->has($header)) {
                $headers[$header] = $response->headers->get($header);
            }
        }

        return [
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'body' => (string) $response->getContent(),
        ];
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $stored
     */
    private function replay(array $stored): Response
    {
        return response($stored['body'], $stored['status'], $stored['headers'])
            ->header('X-Webhook-Idempotency-Replay', 'true');
    }
}
