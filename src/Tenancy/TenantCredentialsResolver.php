<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tenancy;

/**
 * Finds the Pey credentials of one tenant, for applications where each tenant
 * connects its own Pey account. Implement it and bind it in a service
 * provider's register() method:
 *
 * ```php
 * $this->app->bind(TenantCredentialsResolver::class, WorkerPeyCredentials::class);
 * ```
 *
 * The package calls it on every `Pey::forTenant()`, `Pey::idempotentFor()`
 * and tenant webhook, and keeps nothing it returns. Read the credentials from
 * encrypted storage, and wrap each value in a `Secret` as soon as it is read.
 *
 * The tenant is the opaque string your application chose. On the tenant
 * webhook route it comes from the URL, before the webhook is verified, so
 * treat it as untrusted input: return null for any tenant you do not know.
 */
interface TenantCredentialsResolver
{
    /**
     * The tenant's credentials, or null when the tenant is unknown or has not
     * connected a Pey account.
     */
    public function resolve(string $tenant): ?TenantCredentials;
}
