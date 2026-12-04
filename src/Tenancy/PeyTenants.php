<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tenancy;

use Dev1\Pey\Config;
use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Idempotency\IdempotencyStore;
use Dev1\Pey\Idempotency\IdempotentRequests;
use Dev1\Pey\Laravel\Idempotency\TenantIdempotencyStore;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\PeyClient;
use Dev1\Pey\PeyClientInterface;
use Dev1\Pey\Testing\FakePeyClient;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The Pey clients of an application's tenants, each with the tenant's own API
 * key. `Pey::forTenant()` and `Pey::idempotentFor()` call it; inject it where
 * a facade does not fit.
 *
 * ```php
 * $qr = $tenants->idempotentRequests($worker->pey_tenant)
 *     ->createQr("order-{$order->id}:qr", new CreateQrRequest($order->total));
 * ```
 *
 * - Every call asks the bound TenantCredentialsResolver again and builds a new
 *   client. Nothing is cached, so a key the application revokes is never used
 *   again. Keep the client in a variable for a batch of calls.
 * - A tenant's client uses the global base URL, timeouts, retry policy and
 *   CLABE allowlist. `PEY_API_KEY` is not needed.
 * - Its logs go to the Pey log channel, with the tenant in the context.
 * - After `Pey::fake()`, each tenant gets its own FakePeyClient instead.
 *
 * Resolve it from the container: its constructor is not part of the public
 * API.
 */
final class PeyTenants
{
    /**
     * @var \Closure(Config, LoggerInterface): PeyClientInterface
     */
    private readonly \Closure $createClient;

    /**
     * @internal
     *
     * @param LoggerInterface                                              $logger       the Pey log channel
     * @param (\Closure(Config, LoggerInterface): PeyClientInterface)|null $createClient for tests only; the default passes no HTTP client, so the SDK builds its own
     */
    public function __construct(
        private readonly Container $container,
        private readonly LoggerInterface $logger,
        ?\Closure $createClient = null,
    ) {
        $this->createClient = $createClient ?? static fn(Config $config, LoggerInterface $logger): PeyClientInterface => PeyClient::create($config, logger: $logger);
    }

    /**
     * A client that calls Pey with the tenant's API key.
     *
     * @throws ConfigurationException when no resolver is bound, the tenant is unknown, or a setting or the tenant's key is invalid
     * @throws \InvalidArgumentException when the tenant is an empty string
     */
    public function client(string $tenant): PeyClientInterface
    {
        // Built in tests too, so an unknown tenant or an invalid key fails
        // there as it would in production.
        $config = $this->config($tenant);

        // Pey::fake() binds it; production never does.
        if ($this->container->bound(FakeTenantClients::class)) {
            return $this->container->make(FakeTenantClients::class)->for($tenant);
        }

        return ($this->createClient)($config, $this->logger($tenant));
    }

    /**
     * The SDK's IdempotentRequests on the tenant's client. Its records are kept
     * apart from every other tenant's, on the application's IdempotencyStore,
     * so the same idempotency key in two tenants is two charges, never one
     * tenant's charge replayed for another.
     *
     * @throws ConfigurationException when no resolver is bound, the tenant is unknown, or a setting or the tenant's key is invalid
     * @throws \InvalidArgumentException when the tenant is an empty string
     */
    public function idempotentRequests(string $tenant): IdempotentRequests
    {
        $client = $this->client($tenant);

        return new IdempotentRequests(
            $client,
            new TenantIdempotencyStore($this->container->make(IdempotencyStore::class), $tenant),
            staleAfterSeconds: CoreFactory::idempotencyStaleAfter($this->container->make(Repository::class)),
            clock: $this->container->make(ClockInterface::class),
            logger: $this->logger($tenant),
        );
    }

    /**
     * The tenant's credentials from the bound resolver, or null when the
     * resolver does not know the tenant.
     *
     * @internal for the tenant webhook middleware and the test helpers
     *
     * @throws ConfigurationException when no resolver is bound
     * @throws \InvalidArgumentException when the tenant is an empty string
     */
    public function credentials(string $tenant): ?TenantCredentials
    {
        if ($tenant === '') {
            throw new \InvalidArgumentException('The Pey tenant must be a non-empty string.');
        }

        return $this->resolver()->resolve($tenant);
    }

    /**
     * The application's TenantCredentialsResolver.
     *
     * @internal for the tenant webhook middleware and `pey:check`
     *
     * @throws ConfigurationException when none is bound, or the binding is not one
     */
    public function resolver(): TenantCredentialsResolver
    {
        if (!$this->container->bound(TenantCredentialsResolver::class)) {
            throw ConfigurationException::because(\sprintf('No Pey tenant resolver is bound. Bind %s in a service provider to use Pey::forTenant(), Pey::idempotentFor() or Route::peyTenantWebhooks().', TenantCredentialsResolver::class));
        }

        return self::asResolver($this->container->make(TenantCredentialsResolver::class));
    }

    /**
     * The tenant's FakePeyClient, after `Pey::fake()`.
     *
     * @internal for `Pey::tenantFake()`
     *
     * @throws \LogicException        when the client is not faked
     * @throws ConfigurationException when no resolver is bound, the tenant is unknown, or its key is invalid
     */
    public function fake(string $tenant): FakePeyClient
    {
        if (!$this->container->bound(FakeTenantClients::class)) {
            throw new \LogicException('The Pey client is not faked. Call Pey::fake() before Pey::tenantFake().');
        }

        $this->config($tenant);

        return $this->container->make(FakeTenantClients::class)->for($tenant);
    }

    /**
     * The Pey log channel, with the tenant in every record's context.
     *
     * @internal for the tenant webhook middleware
     */
    public function logger(string $tenant): LoggerInterface
    {
        return new TenantLogger($this->logger, $tenant);
    }

    /**
     * @throws ConfigurationException
     */
    private function config(string $tenant): Config
    {
        $credentials = $this->credentials($tenant)
            ?? throw ConfigurationException::because('The Pey TenantCredentialsResolver returned no credentials for this tenant. Check that the tenant has connected its Pey account before calling Pey::forTenant() or Pey::idempotentFor().');

        return CoreFactory::tenantConfig($this->container->make(Repository::class), $credentials->apiKey);
    }

    private static function asResolver(mixed $resolver): TenantCredentialsResolver
    {
        return $resolver instanceof TenantCredentialsResolver
            ? $resolver
            : throw ConfigurationException::because(\sprintf('The %s binding must resolve to an implementation of that interface.', TenantCredentialsResolver::class));
    }
}
