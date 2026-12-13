<?php

return [
    // Checked in order; the first header present on the request is used
    // as the idempotency key. Covers the common provider conventions.
    'header_keys' => [
        'Stripe-Signature',
        'X-Idempotency-Key',
        'Idempotency-Key',
        'X-Request-Id',
    ],

    // If no header matches, look for this field in the JSON body before
    // falling back to a hash of the raw payload.
    'payload_id_field' => 'id',

    // How long a claimed key blocks a retried duplicate.
    'ttl_seconds' => 86400,

    // Status code returned to the provider for a duplicate delivery.
    // 200 tells most providers "received, do not retry again".
    'duplicate_status' => 200,
];
