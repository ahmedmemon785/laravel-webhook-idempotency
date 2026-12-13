<?php

namespace DigisysAlpha\WebhookIdempotency;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dedupes webhook deliveries that a provider retries after a slow or
 * dropped response. Keys on the provider's own event/delivery id when
 * present, falling back to a hash of the raw payload.
 */
class EnsureWebhookIsIdempotent
{
    public function __construct(private Cache $cache)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->resolveKey($request);
        $cacheKey = 'webhook-idempotency:' . $key;
        $ttl = (int) config('webhook-idempotency.ttl_seconds', 86400);

        // Atomically claim the key. If another request (or a retried
        // delivery) already claimed it, short-circuit with the provider's
        // expected "already handled" status instead of reprocessing.
        $claimed = $this->cache->add($cacheKey, true, $ttl);

        if (! $claimed) {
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
        }

        return $response;
    }

    private function resolveKey(Request $request): string
    {
        // Checked first: most providers (Stripe included) put a stable event
        // id in the body that is identical across every delivery attempt of
        // the same event. A signature header is NOT a safe fallback before
        // this — providers commonly recompute the signature per attempt
        // (Stripe embeds the delivery timestamp in Stripe-Signature), so the
        // header value differs between the original delivery and its retry
        // even though it is the same event.
        $idField = config('webhook-idempotency.payload_id_field');

        if ($idField && $request->filled($idField)) {
            return 'payload-id:' . $request->input($idField);
        }

        $headerKeys = config('webhook-idempotency.header_keys', []);

        foreach ($headerKeys as $header) {
            if ($request->hasHeader($header)) {
                return $header . ':' . $request->header($header);
            }
        }

        return 'payload-hash:' . hash('sha256', $request->getContent());
    }
}
