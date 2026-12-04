<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Webhooks;

use Illuminate\Contracts\Cache\Repository;

/**
 * Remembers verified webhook ids, so a delivery Pey repeats is dispatched
 * once. It relies on the cache store's add(), which is atomic on shared stores
 * (redis, memcached, database, dynamodb). A storage error is thrown, so the
 * webhook is answered with an error and Pey delivers it again.
 *
 * @internal
 */
final class WebhookDeduplicator
{
    /**
     * 72 hours. Pey does not document how long it retries a delivery.
     */
    public const DEFAULT_TTL_SECONDS = 259_200;

    private const PREFIX = 'pey:webhook:';

    /**
     * @param int $ttlSeconds how long an id is remembered
     */
    public function __construct(
        private readonly Repository $store,
        private readonly int $ttlSeconds,
    ) {}

    /**
     * True the first time the id is seen within the TTL, for the tenant when
     * one is given. Each tenant has its own ids, so one tenant can never make
     * another tenant's delivery look like a duplicate.
     */
    public function claim(string $webhookId, ?string $tenant = null): bool
    {
        return $this->store->add(self::key($webhookId, $tenant), true, $this->ttlSeconds);
    }

    /**
     * Forgets the id, so the next delivery of it is dispatched again.
     */
    public function release(string $webhookId, ?string $tenant = null): void
    {
        $this->store->forget(self::key($webhookId, $tenant));
    }

    /**
     * Hashed, so every driver accepts the key whatever the id contains.
     *
     * - Without a tenant, the key is the one 0.1.0 used, so ids remembered
     *   before an upgrade still count.
     * - With one, the tenant's length is hashed too, so no tenant and id can be
     *   chosen to collide with another pair.
     */
    private static function key(string $webhookId, ?string $tenant): string
    {
        return $tenant === null
            ? self::PREFIX . hash('sha256', $webhookId)
            : self::PREFIX . 'tenant:' . hash('sha256', \strlen($tenant) . ':' . $tenant . $webhookId);
    }
}
