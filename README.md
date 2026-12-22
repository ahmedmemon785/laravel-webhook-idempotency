# Laravel Webhook Idempotency

Payment providers (Stripe, PayPal, Mercado Pago, local gateways) retry a webhook
whenever your endpoint is slow or drops the connection, even after your app
already processed the event. Without a guard, that retry can double-charge a
ledger, send a duplicate notification, or re-run a side effect that was never
meant to run twice.

This package adds one middleware that claims an idempotency key (from the
provider's own header, a payload id, or a hash of the body) before your route
handler runs, and short-circuits any retry that shares that key.

## Install

```bash
composer require digisysalpha/laravel-webhook-idempotency
php artisan vendor:publish --tag=webhook-idempotency-config
```

## Use

```php
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent');
```

That's it. The middleware reads `config/webhook-idempotency.php` for which
headers to check, how long a key blocks a retry, and what status to return
for a duplicate. A handler that fails (4xx/5xx) releases its claim, so a
genuine retry after a real failure is still processed — only a true
duplicate of a successful delivery is swallowed.

The dedup key is resolved from `config('webhook-idempotency.payload_id_field')`
(the body's own event id, checked first) and then `header_keys`, in that
order — see the config file comments. Deliberately NOT in the default
`header_keys` list: a provider's signature header (e.g. Stripe-Signature).
Most providers, Stripe included, recompute that signature on every
delivery attempt, so it differs between the original delivery and a retry
of the exact same event — using it as the dedup key would silently defeat
the whole point of this package.

## Duplicate deliveries get the real response back

A retried delivery isn't just blocked — it gets back the actual response
your handler produced the first time (status code, body, and whichever
headers `replay_headers` in the config allows through, `Content-Type` by
default), with an `X-Webhook-Idempotency-Replay: true` header added. If a
true concurrent duplicate races in before the first delivery has finished
(so there's nothing to replay yet), it gets `duplicate_status` (200 by
default) with `{"status": "duplicate_ignored"}` instead.

## Per-provider key resolvers

The global `payload_id_field`/`header_keys` config is one rule for every
route. If you run webhooks from more than one provider and they don't
agree on where the event id lives, register a resolver per provider name
and pass that name to the middleware:

```php
// In a service provider's boot():
app(\DigisysAlpha\WebhookIdempotency\KeyResolvers::class)
    ->register('stripe', fn ($request) => $request->input('id'));
```

Return the id of the **event**, not of the object inside it. One Stripe
payment produces several events that share the same `data.object.id`, so
keying on that would drop the later ones as duplicates.

```php
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:stripe');
```

If no resolver is registered for the name you pass (or it returns null),
the middleware falls back to the global config, just namespaced under that
provider name so two providers can't accidentally collide on the same key.

## Requirements

- PHP ^8.1
- Laravel / Illuminate ^10, ^11, ^12 or ^13

## When to reach for something heavier

This package is deliberately small: it stores a claim (and, on success, a
response snapshot) in whatever cache store your app already has configured
— Redis, database, file, array, anything `Illuminate\Contracts\Cache\Repository`
supports — through its normal TTL. No migrations, no new tables, no
Redis-specific code path to maintain, and entries clean themselves up when
the TTL expires. If you need a durable audit trail of every webhook
receipt independent of cache eviction, or built-in retention pruning, a
dedicated webhook-receipts table is a better fit than this package.

## Why this exists

Built by [Digisys Alpha](https://digisysalpha.com) out of recurring webhook
reliability work for payment integrations. Not tied to any one client or
gateway — it's a standalone guard any Laravel app accepting webhooks can use.

## Need a hand with failing webhooks or checkout?

Digisys Alpha offers a Webhook Health Check: a fixed $450, written findings 3 business days from access, read-only access to your code and payment dashboard. If you want the problems fixed, you get a written price before any work starts. Details: [digisysalpha.com/services](https://digisysalpha.com/services).

## License

MIT
