<?php

namespace DigisysAlpha\WebhookIdempotency;

use Closure;
use Illuminate\Http\Request;

/**
 * Optional per-provider key resolvers, for when the global
 * payload_id_field/header_keys config isn't precise enough — e.g. two
 * different providers that both use a top-level "id" field for unrelated
 * things, or a provider whose event id lives at a nested payload path.
 */
class KeyResolvers
{
    /** @var array<string, Closure> */
    private array $resolvers = [];

    public function register(string $provider, Closure $resolver): void
    {
        $this->resolvers[$provider] = $resolver;
    }

    public function has(string $provider): bool
    {
        return isset($this->resolvers[$provider]);
    }

    public function resolve(string $provider, Request $request): ?string
    {
        $value = ($this->resolvers[$provider])($request);

        return $value === null ? null : (string) $value;
    }
}
