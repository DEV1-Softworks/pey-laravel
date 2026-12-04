<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Idempotency;

use Dev1\Pey\Idempotency\IdempotencyStore;

/**
 * Keeps one tenant's idempotency records apart from every other tenant's, on
 * the application's IdempotencyStore. The same idempotency key used by two
 * tenants is then two records, so one tenant can never replay, block or
 * release another tenant's charge.
 *
 * Each key becomes `pey:tenant:` and the SHA-256 of the tenant and the key: 75
 * ASCII characters, within the store contract's 120. The tenant's length is
 * hashed too, so no tenant and key can be chosen to collide with another
 * pair. It only maps keys: atomicity and storage stay with the store.
 *
 * @internal
 */
final class TenantIdempotencyStore implements IdempotencyStore
{
    private const PREFIX = 'pey:tenant:';

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly string $tenant,
    ) {}

    public function acquire(string $key, string $record, int $ttlSeconds): bool
    {
        return $this->store->acquire($this->key($key), $record, $ttlSeconds);
    }

    public function remember(string $key, string $record, int $ttlSeconds): void
    {
        $this->store->remember($this->key($key), $record, $ttlSeconds);
    }

    public function release(string $key): void
    {
        $this->store->release($this->key($key));
    }

    public function recall(string $key): ?string
    {
        return $this->store->recall($this->key($key));
    }

    private function key(string $key): string
    {
        return self::PREFIX . hash('sha256', \strlen($this->tenant) . ':' . $this->tenant . $key);
    }
}
