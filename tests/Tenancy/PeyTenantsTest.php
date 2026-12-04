<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Tenancy;

use Dev1\Pey\Config;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Exception\NetworkException;
use Dev1\Pey\Exception\NotFoundException;
use Dev1\Pey\Idempotency\IdempotentRequests;
use Dev1\Pey\Laravel\Clock\LaravelClock;
use Dev1\Pey\Laravel\Facades\Pey;
use Dev1\Pey\Laravel\Idempotency\CacheIdempotencyStore;
use Dev1\Pey\Laravel\Idempotency\TenantIdempotencyStore;
use Dev1\Pey\Laravel\PeyServiceProvider;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tenancy\FakeTenantClients;
use Dev1\Pey\Laravel\Tenancy\PeyTenants;
use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Dev1\Pey\Laravel\Tenancy\TenantLogger;
use Dev1\Pey\Laravel\Tests\Support\ArrayTenantResolver;
use Dev1\Pey\Laravel\Tests\Support\RecordingHttpClient;
use Dev1\Pey\Laravel\Tests\Support\RecordingLogger;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\PeyClient;
use Dev1\Pey\PeyClientInterface;
use Dev1\Pey\Security\Secret;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;

#[CoversClass(PeyTenants::class)]
#[UsesClass(Pey::class)]
#[UsesClass(TenantCredentials::class)]
#[UsesClass(TenantLogger::class)]
#[UsesClass(TenantIdempotencyStore::class)]
#[UsesClass(FakeTenantClients::class)]
#[UsesClass(CacheIdempotencyStore::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
final class PeyTenantsTest extends TestCase
{
    private const TRANSACTION_ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private ArrayTenantResolver $resolver;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = ArrayTenantResolver::withTenants('worker-a', 'worker-b');
        $this->logger = new RecordingLogger();
        $this->application()->instance(TenantCredentialsResolver::class, $this->resolver);
        $this->application()->instance(PeyServiceProvider::LOGGER, $this->logger);
    }

    // ------------------------------------------------------------ resolver

    /**
     * @param \Closure(PeyTenants, string=): mixed $use
     */
    #[DataProvider('provideTenantFeatures')]
    public function testWithoutAResolverEveryTenantFeatureNamesWhatToBind(\Closure $use): void
    {
        $this->application()->offsetUnset(TenantCredentialsResolver::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Bind Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver in a service provider');

        $use($this->tenants());
    }

    public function testABindingThatIsNotAResolverIsRefused(): void
    {
        $this->application()->bind(TenantCredentialsResolver::class, static fn(): object => new \stdClass());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('must resolve to an implementation of that interface');

        $this->tenants()->resolver();
    }

    /**
     * @param \Closure(PeyTenants, string=): mixed $use
     */
    #[DataProvider('provideTenantFeatures')]
    public function testAnUnknownTenantIsRefusedWithoutBeingNamed(\Closure $use): void
    {
        try {
            $use(new PeyTenants($this->application(), $this->logger), 'worker-unknown');
            self::fail('Expected a ConfigurationException.');
        } catch (ConfigurationException $e) {
            self::assertStringContainsString('returned no credentials for this tenant', $e->getMessage());
            self::assertStringNotContainsString('worker-unknown', $e->getMessage());
        }

        self::assertSame(['worker-unknown'], $this->resolver->calls);
    }

    public function testAnEmptyTenantIsRefusedBeforeTheResolverIsAsked(): void
    {
        try {
            Pey::forTenant('');
            self::fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The Pey tenant must be a non-empty string.', $e->getMessage());
        }

        self::assertSame([], $this->resolver->calls);
    }

    public function testTheCredentialsOfAnUnknownTenantAreNull(): void
    {
        self::assertNull($this->tenants()->credentials('worker-unknown'));
        self::assertSame(TestSecrets::tenantApiKey('worker-a'), $this->tenants()->credentials('worker-a')?->apiKey->reveal());
    }

    // -------------------------------------------------------------- clients

    public function testEachTenantsClientCallsPeyWithItsOwnKey(): void
    {
        config()->set('pey.api_key', TestSecrets::API_KEY);
        config()->set('pey.base_url', 'https://pey.example.test');
        config()->set('pey.retry.max_retries', 0);
        $http = $this->recordRequests();

        foreach (['worker-a', 'worker-b'] as $tenant) {
            try {
                Pey::forTenant($tenant)->transactions()->get(self::TRANSACTION_ID);
                self::fail('Expected a NetworkException.');
            } catch (NetworkException) {
                // The recording client never answers.
            }
        }

        self::assertCount(2, $http->requests);
        [$a, $b] = $http->requests;
        self::assertSame('Bearer ' . TestSecrets::tenantApiKey('worker-a'), $a->getHeaderLine('Authorization'));
        self::assertSame('Bearer ' . TestSecrets::tenantApiKey('worker-b'), $b->getHeaderLine('Authorization'));
        self::assertSame('pey.example.test', $a->getUri()->getHost());
    }

    public function testATenantsClientUsesTheGlobalSettingsAndNeverTheGlobalKey(): void
    {
        config()->set('pey.api_key', TestSecrets::API_KEY);
        config()->set('pey.base_url', 'https://pey.example.test');
        config()->set('pey.connect_timeout', 2);
        config()->set('pey.timeout', 9);
        config()->set('pey.retry.max_retries', 4);
        config()->set('pey.allowed_clabes', TestSecrets::CLABE);
        $configs = [];
        $logger = $this->logger;
        $this->application()->bind(PeyTenants::class, static function (Container $app) use ($logger, &$configs): PeyTenants {
            return new PeyTenants($app, $logger, static function (Config $config) use (&$configs): PeyClientInterface {
                $configs[] = $config;

                return PeyClient::create($config);
            });
        });

        Pey::forTenant('worker-a');

        self::assertCount(1, $configs);
        [$config] = $configs;
        self::assertSame(TestSecrets::tenantApiKey('worker-a'), $config->apiKey()->reveal());
        self::assertSame('https://pey.example.test', $config->baseUrl());
        self::assertSame(2.0, $config->connectTimeout());
        self::assertSame(9.0, $config->timeout());
        self::assertSame([TestSecrets::CLABE], $config->allowedClabes());
        self::assertSame(4, $config->retryPolicy()->maxRetries);
    }

    public function testATenantNeedsNoGlobalApiKey(): void
    {
        config()->set('pey.api_key', null);

        self::assertInstanceOf(PeyClient::class, Pey::forTenant('worker-a'));
    }

    public function testNothingIsKeptBetweenCalls(): void
    {
        $first = Pey::forTenant('worker-a');
        $second = Pey::forTenant('worker-a');

        self::assertNotSame($first, $second);
        self::assertSame(['worker-a', 'worker-a'], $this->resolver->calls);
        self::assertFalse($this->application()->resolved(PeyClientInterface::class));
    }

    public function testAnInvalidTenantKeyFailsWithoutBeingEchoed(): void
    {
        $this->resolver->add('worker-c', new TenantCredentials(new Secret('not a valid key')));

        try {
            Pey::forTenant('worker-c');
            self::fail('Expected a ConfigurationException.');
        } catch (ConfigurationException $e) {
            self::assertStringNotContainsString('not a valid key', $e->getMessage());
        }
    }

    public function testATenantsLogsNameTheTenantAndNeverItsKey(): void
    {
        config()->set('pey.retry.max_retries', 0);
        $this->recordRequests();

        try {
            Pey::forTenant('worker-a')->transactions()->get(self::TRANSACTION_ID);
        } catch (NetworkException) {
            // Logged by the SDK.
        }

        self::assertNotSame([], $this->logger->records);
        foreach ($this->logger->records as $record) {
            self::assertSame('worker-a', $record['context']['tenant'] ?? null);
        }
        self::assertStringNotContainsString(TestSecrets::tenantApiKey('worker-a'), $this->logger->dump());
    }

    // ----------------------------------------------------- idempotent requests

    public function testIdempotentRequestsKeepEachTenantsChargesApart(): void
    {
        Pey::fake();
        $request = new CreateQrRequest('150.00', concept: 'Order 1');

        $first = Pey::idempotentFor('worker-a')->createQr('order-1:qr', $request);
        $replayed = Pey::idempotentFor('worker-a')->createQr('order-1:qr', $request);
        Pey::idempotentFor('worker-b')->createQr('order-1:qr', $request);
        $this->application()->make(IdempotentRequests::class)->createQr('order-1:qr', $request);

        self::assertEquals($first, $replayed);
        self::assertCount(1, Pey::tenantFake('worker-a')->callsTo('codi.createQr'));
        self::assertCount(1, Pey::tenantFake('worker-b')->callsTo('codi.createQr'));
        self::assertCount(1, Pey::callsTo('codi.createQr'));
    }

    public function testIdempotentRequestsAreBuiltForEachCall(): void
    {
        self::assertNotSame(Pey::idempotentFor('worker-a'), Pey::idempotentFor('worker-a'));
    }

    // ---------------------------------------------------------------- fakes

    public function testATenantsFakeNeedsPeyFakeFirst(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Call Pey::fake() before Pey::tenantFake().');

        Pey::tenantFake('worker-a');
    }

    public function testAfterPeyFakeEachTenantGetsItsOwnFake(): void
    {
        $global = Pey::fake();

        $a = Pey::tenantFake('worker-a');

        self::assertSame($a, Pey::forTenant('worker-a'));
        self::assertNotSame($a, Pey::tenantFake('worker-b'));
        self::assertNotSame($global, $a);
    }

    public function testOneTenantCannotReadAnotherTenantsTransaction(): void
    {
        $global = Pey::fake();
        $qr = Pey::forTenant('worker-a')->codi()->createQr(new CreateQrRequest('150.00'));
        $id = Pey::tenantFake('worker-a')->simulateQrPayment($qr->id)->transaction->id;

        self::assertTrue(Pey::forTenant('worker-a')->transactions()->get($id)->isPaid());

        foreach (['worker-b' => Pey::forTenant('worker-b'), 'the global client' => $global] as $reader => $client) {
            try {
                $client->transactions()->get($id);
                self::fail(\sprintf('%s read worker-a\'s transaction.', $reader));
            } catch (NotFoundException) {
                // As Pey answers a key that does not own the transaction.
            }
        }
    }

    public function testAnUnknownTenantFailsUnderTheFakeAsInProduction(): void
    {
        Pey::fake();

        $this->expectException(ConfigurationException::class);

        Pey::tenantFake('worker-unknown');
    }

    /**
     * @return iterable<string, array{\Closure(PeyTenants, string=): mixed}>
     */
    public static function provideTenantFeatures(): iterable
    {
        yield 'client' => [static fn(PeyTenants $tenants, string $tenant = 'worker-a'): mixed => $tenants->client($tenant)];
        yield 'idempotent requests' => [static fn(PeyTenants $tenants, string $tenant = 'worker-a'): mixed => $tenants->idempotentRequests($tenant)];
    }

    private function recordRequests(): RecordingHttpClient
    {
        $http = new RecordingHttpClient();
        $this->application()->bind(PeyTenants::class, fn(Container $app): PeyTenants => new PeyTenants(
            $app,
            $this->logger,
            static fn(Config $config, LoggerInterface $logger): PeyClientInterface => PeyClient::create($config, $http, $logger),
        ));

        return $http;
    }

    private function tenants(): PeyTenants
    {
        return $this->application()->make(PeyTenants::class);
    }

    private function application(): Application
    {
        $app = $this->app;
        self::assertNotNull($app);

        return $app;
    }
}
