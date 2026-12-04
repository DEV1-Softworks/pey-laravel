<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Facades;

use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Idempotency\IdempotentRequests;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tenancy\FakeTenantClients;
use Dev1\Pey\Laravel\Tenancy\PeyTenants;
use Dev1\Pey\PeyClientInterface;
use Dev1\Pey\Resources\BankAccountsInterface;
use Dev1\Pey\Resources\CodiInterface;
use Dev1\Pey\Resources\PaymentLinksInterface;
use Dev1\Pey\Resources\TransactionsInterface;
use Dev1\Pey\Testing\FakePeyClient;
use Dev1\Pey\Testing\RecordedCall;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Psr\Clock\ClockInterface;

/**
 * The client of the unofficial Pey PHP SDK, as bound to PeyClientInterface.
 *
 * ```php
 * $qr = Pey::codi()->createQr(new CreateQrRequest('150.00', concept: 'Order 1042'));
 * ```
 *
 * Before fulfilling an order, confirm its payment with
 * `Pey::transactions()->get($id)`. A webhook alone is not proof of payment.
 *
 * When each tenant connects its own Pey account, `Pey::forTenant($tenant)`
 * and `Pey::idempotentFor($tenant)` use that tenant's API key instead.
 *
 * @method static CodiInterface         codi()
 * @method static BankAccountsInterface bankAccounts()
 * @method static PaymentLinksInterface paymentLinks()
 * @method static TransactionsInterface transactions()
 *
 * @see PeyClientInterface
 */
final class Pey extends Facade
{
    /**
     * Replaces the client with the SDK's FakePeyClient and returns it, like
     * `Http::fake()`. The fake never talks to the network.
     *
     * - It replaces the PeyClientInterface binding and this facade's root.
     *   Code that type-hints the concrete PeyClient still gets the real one.
     * - IdempotentRequests resolved after faking wraps the fake, with the
     *   configured idempotency store. Services you resolved before faking
     *   keep the client they were given.
     * - Bank account registration is guarded by `pey.allowed_clabes`, as in
     *   production, unless you pass a list.
     * - It uses the container's clock, so `$this->travelTo()` moves its
     *   timestamps.
     * - Every call returns a new, empty fake.
     * - Tenants get fakes too: from now on, `Pey::forTenant($tenant)` returns
     *   the tenant's own FakePeyClient (see tenantFake()), with its own state.
     *   The TenantCredentialsResolver is still asked, so an unknown tenant
     *   fails as in production.
     *
     * The fake records every call (see recordedCalls() and callsTo()) and
     * simulates payments and failures: `simulateQrPayment()`,
     * `failNextAfterProcessing()`, and so on.
     *
     * @param list<string>|null $allowedClabes the CLABEs the fake lets you register; null for `pey.allowed_clabes`
     *
     * @throws ConfigurationException when an allowlisted CLABE is invalid
     */
    public static function fake(?array $allowedClabes = null): FakePeyClient
    {
        $app = self::application();
        $fake = CoreFactory::fakeClient($app->make(Repository::class), $app->make(ClockInterface::class), $allowedClabes);
        $tenantFakes = CoreFactory::tenantFakes($app->make(Repository::class), $app->make(ClockInterface::class), $allowedClabes);

        self::swap($fake);
        $app->instance(FakeTenantClients::class, $tenantFakes);

        return $fake;
    }

    /**
     * A client that calls Pey with the tenant's own API key, from the bound
     * TenantCredentialsResolver. After fake(), the tenant's FakePeyClient.
     *
     * Each call asks the resolver again and builds a new client: keep it in a
     * variable for a batch of calls. See PeyTenants.
     *
     * @throws ConfigurationException when no resolver is bound, the tenant is unknown, or a setting or the tenant's key is invalid
     * @throws \InvalidArgumentException when the tenant is an empty string
     */
    public static function forTenant(string $tenant): PeyClientInterface
    {
        return self::tenants()->client($tenant);
    }

    /**
     * The SDK's IdempotentRequests on the tenant's client, with records kept
     * apart from every other tenant's. Create a tenant's charges through it.
     *
     * @throws ConfigurationException when no resolver is bound, the tenant is unknown, or a setting or the tenant's key is invalid
     * @throws \InvalidArgumentException when the tenant is an empty string
     */
    public static function idempotentFor(string $tenant): IdempotentRequests
    {
        return self::tenants()->idempotentRequests($tenant);
    }

    /**
     * The tenant's FakePeyClient, to simulate its payments and read its
     * recorded calls. Call fake() first. It is the client that
     * `Pey::forTenant($tenant)` returns until the next fake().
     *
     * @throws \LogicException        when the client is not faked
     * @throws ConfigurationException when no resolver is bound or the tenant is unknown
     */
    public static function tenantFake(string $tenant): FakePeyClient
    {
        return self::tenants()->fake($tenant);
    }

    /**
     * Every call made through the fake, in order. Call fake() first.
     *
     * @return list<RecordedCall>
     *
     * @throws \LogicException when the client is not faked
     */
    public static function recordedCalls(): array
    {
        return self::faked()->recordedCalls();
    }

    /**
     * The calls made through the fake to one method. Call fake() first.
     *
     * @param string $method for example "codi.createQr" or "transactions.get"
     *
     * @return list<RecordedCall>
     *
     * @throws \LogicException when the client is not faked
     */
    public static function callsTo(string $method): array
    {
        return self::faked()->callsTo($method);
    }

    protected static function getFacadeAccessor(): string
    {
        return PeyClientInterface::class;
    }

    private static function faked(): FakePeyClient
    {
        $app = self::application();

        // Only an instance that already exists is inspected: when the client
        // is not faked, building the real one here would be a side effect.
        $client = $app->resolved(PeyClientInterface::class) ? $app->make(PeyClientInterface::class) : null;

        return $client instanceof FakePeyClient
            ? $client
            : throw new \LogicException('The Pey client is not faked. Call Pey::fake() before reading its recorded calls.');
    }

    private static function tenants(): PeyTenants
    {
        return self::application()->make(PeyTenants::class);
    }

    private static function application(): Application
    {
        return self::getFacadeApplication()
            ?? throw new \LogicException('The Pey facade has no application. Use it inside a booted Laravel application.');
    }
}
