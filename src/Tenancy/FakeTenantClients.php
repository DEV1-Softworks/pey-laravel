<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tenancy;

use Dev1\Pey\Testing\FakePeyClient;
use Psr\Clock\ClockInterface;

/**
 * The fakes `Pey::fake()` gives tenants: one FakePeyClient per tenant, created
 * on first use and kept until the next `Pey::fake()`. Each one has its own
 * state, so one tenant's client never sees another tenant's records.
 *
 * They use the core's uniqueIds option: their ids are random, and no other
 * fake generates them, the global one included. An id from one tenant is
 * therefore not found through another tenant's client, as with Pey.
 *
 * It exists only in tests: `Pey::fake()` puts it in the container.
 *
 * @internal
 */
final class FakeTenantClients
{
    /**
     * @var array<string, FakePeyClient>
     */
    private array $fakes = [];

    /**
     * @param list<string> $allowedClabes
     */
    public function __construct(
        private readonly array $allowedClabes,
        private readonly ClockInterface $clock,
    ) {}

    public function for(string $tenant): FakePeyClient
    {
        return $this->fakes[$tenant] ??= new FakePeyClient($this->allowedClabes, $this->clock, uniqueIds: true);
    }
}
