<?php

return [
    // Checked first: this field in the JSON body is used as the
    // idempotency key when present, before any header. Stripe (and most
    // providers) repeat the same event id across every retry of that
    // event, which is exactly what a stable dedup key needs.
    'payload_id_field' => 'id',

    // If the payload id field above is absent, checked in order: the
    // first header present on the request is used as the idempotency key.
    // Do NOT put a signature header here (e.g. Stripe-Signature) — most
    // providers recompute the signature on every delivery attempt (Stripe
    // embeds the delivery timestamp in it), so it is a different value on
    // a retry of the very same event and will not dedupe anything. Only
    // list headers the provider documents as a stable, repeat-safe
    // delivery/request id.
    'header_keys' => [
        'X-Idempotency-Key',
        'Idempotency-Key',
        'X-Request-Id',
    ],

    // How long a claimed key blocks a retried duplicate.
    'ttl_seconds' => 86400,

    // Status code returned to the provider for a duplicate delivery.
    // 200 tells most providers "received, do not retry again".
    'duplicate_status' => 200,
];
