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

## Requirements

- PHP ^8.1
- Laravel / Illuminate ^10, ^11, ^12 or ^13

## Why this exists

Built by [Digisys Alpha](https://digisysalpha.com) out of recurring webhook
reliability work for payment integrations. Not tied to any one client or
gateway — it's a standalone guard any Laravel app accepting webhooks can use.

## License

MIT
