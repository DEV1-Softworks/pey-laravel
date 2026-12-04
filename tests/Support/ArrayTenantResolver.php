<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Support;

use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Dev1\Pey\Security\Secret;

/**
 * A resolver with fixed tenants, which records every tenant it is asked for.
 */
final class ArrayTenantResolver implements TenantCredentialsResolver
{
    /**
     * Every tenant resolve() was called with, in order.
     *
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @param array<string, TenantCredentials> $tenants
     */
    public function __construct(private array $tenants = []) {}

    /**
     * Tenants with the test API key and webhook secrets of their name.
     */
    public static function withTenants(string ...$tenants): self
    {
        $resolver = new self();
        foreach ($tenants as $tenant) {
            $resolver->add($tenant, new TenantCredentials(
                new Secret(TestSecrets::tenantApiKey($tenant)),
                [new Secret(TestSecrets::tenantWebhookSecret($tenant)), new Secret(TestSecrets::previousTenantWebhookSecret($tenant))],
            ));
        }

        return $resolver;
    }

    public function add(string $tenant, TenantCredentials $credentials): self
    {
        $this->tenants[$tenant] = $credentials;

        return $this;
    }

    public function resolve(string $tenant): ?TenantCredentials
    {
        $this->calls[] = $tenant;

        return $this->tenants[$tenant] ?? null;
    }
}
