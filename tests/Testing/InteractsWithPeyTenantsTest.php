<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Testing;

use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Exception\NotFoundException;
use Dev1\Pey\Laravel\Clock\LaravelClock;
use Dev1\Pey\Laravel\Events\CodiQrPaymentReceived;
use Dev1\Pey\Laravel\Events\PeyWebhookReceived;
use Dev1\Pey\Laravel\Events\UnknownPeyEvent;
use Dev1\Pey\Laravel\Facades\Pey;
use Dev1\Pey\Laravel\Http\Controllers\PeyWebhookController;
use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyTenantWebhook;
use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyWebhook;
use Dev1\Pey\Laravel\Http\Middleware\WebhookVerification;
use Dev1\Pey\Laravel\PeyServiceProvider;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tenancy\FakeTenantClients;
use Dev1\Pey\Laravel\Tenancy\PeyTenants;
use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Dev1\Pey\Laravel\Tenancy\TenantLogger;
use Dev1\Pey\Laravel\Testing\InteractsWithPey;
use Dev1\Pey\Laravel\Tests\Support\ArrayTenantResolver;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Laravel\Tests\Support\WebhookBodies;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\Laravel\Webhooks\WebhookDeduplicator;
use Dev1\Pey\Laravel\Webhooks\WebhookEvents;
use Dev1\Pey\Security\Secret;
use Dev1\Pey\Testing\SimulatedPayment;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * `postPeyWebhook(tenant: …)` and `Pey::tenantFake()`, as an application with
 * tenants uses them.
 */
#[CoversTrait(InteractsWithPey::class)]
#[UsesClass(Pey::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
#[UsesClass(PeyTenants::class)]
#[UsesClass(TenantCredentials::class)]
#[UsesClass(TenantLogger::class)]
#[UsesClass(FakeTenantClients::class)]
#[UsesClass(VerifyPeyTenantWebhook::class)]
#[UsesClass(WebhookVerification::class)]
#[UsesClass(PeyWebhookController::class)]
#[UsesClass(WebhookDeduplicator::class)]
#[UsesClass(WebhookEvents::class)]
#[UsesClass(PeyWebhookReceived::class)]
#[UsesClass(CodiQrPaymentReceived::class)]
#[UsesClass(UnknownPeyEvent::class)]
#[UsesClass(VerifyPeyWebhook::class)]
final class InteractsWithPeyTenantsTest extends TestCase
{
    use InteractsWithPey;

    private ArrayTenantResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = ArrayTenantResolver::withTenants('worker-a', 'worker-b', 'acme corp');
        $this->application()->instance(TenantCredentialsResolver::class, $this->resolver);
    }

    public function testATenantsPaymentReachesTheListenersThatConfirmItWithThatTenantsClient(): void
    {
        $confirmed = [];
        Event::listen(CodiQrPaymentReceived::class, static function (CodiQrPaymentReceived $received) use (&$confirmed): void {
            self::assertNotNull($received->tenant);
            $confirmed[] = Pey::forTenant($received->tenant)->transactions()->get($received->event->transactionId)->isPaid();
        });
        $this->fakePey();
        $payment = self::paidQr('worker-a');

        $this->postPeyWebhook($payment, tenant: 'worker-a')->assertOk()->assertExactJson(['status' => 'received']);

        self::assertSame([true], $confirmed);
        $this->assertPeyWebhookDispatched(CodiQrPaymentReceived::class, static fn(object $event): bool => $event instanceof CodiQrPaymentReceived && $event->tenant === 'worker-a');
        $this->assertPeyWebhookDispatched(PeyWebhookReceived::class, static fn(object $event): bool => $event instanceof PeyWebhookReceived && $event->tenant === 'worker-a');
    }

    public function testItSignsWithTheTenantsSecretAndNotTheGlobalOne(): void
    {
        config()->set('pey.webhooks.secrets', [TestSecrets::webhookSecret()]);

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'worker-a')->assertOk();
        // Signed for worker-a, posted to worker-b: rejected.
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, '/webhooks/pey/worker-b', tenant: 'worker-a')->assertBadRequest();
        // Signed with the global secret, posted to worker-a: rejected.
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, '/webhooks/pey/worker-a')->assertBadRequest();

        $this->assertPeyWebhookDispatched(UnknownPeyEvent::class);
        self::assertSame([TestSecrets::webhookSecret()], config('pey.webhooks.secrets'));
    }

    public function testItSignsWithTheTenantsCurrentSecret(): void
    {
        $this->resolver->add('worker-c', new TenantCredentials(
            new Secret(TestSecrets::tenantApiKey('worker-c')),
            [new Secret(TestSecrets::tenantWebhookSecret('worker-c'))],
        ));

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'worker-c')->assertOk();
    }

    public function testItPostsToTheTenantsUrlWithTheTenantEncoded(): void
    {
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'acme corp')->assertOk();

        $this->assertPeyWebhookDispatched(UnknownPeyEvent::class, static fn(object $event): bool => $event instanceof UnknownPeyEvent && $event->tenant === 'acme corp');
        // Once to sign, once to verify.
        self::assertSame(['acme corp', 'acme corp'], $this->resolver->calls);
    }

    public function testTheSameTenantWebhookSentTwiceIsDispatchedOnce(): void
    {
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, id: 'msg_twice', tenant: 'worker-a')->assertExactJson(['status' => 'received']);
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, id: 'msg_twice', tenant: 'worker-a')->assertExactJson(['status' => 'duplicate']);
        $this->postPeyWebhook(WebhookBodies::UNKNOWN, id: 'msg_twice', tenant: 'worker-b')->assertExactJson(['status' => 'received']);

        $this->assertPeyWebhookDispatched(UnknownPeyEvent::class, times: 2);
    }

    public function testItRefusesAnUnknownTenant(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The TenantCredentialsResolver returned no credentials for the tenant "worker-z".');

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'worker-z');
    }

    public function testItRefusesATenantWithoutAWebhookSecret(): void
    {
        $this->resolver->add('worker-c', new TenantCredentials(new Secret(TestSecrets::tenantApiKey('worker-c'))));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The tenant "worker-c" has no webhook secret to sign with.');

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'worker-c');
    }

    public function testItNeedsAResolver(): void
    {
        $this->application()->offsetUnset(TenantCredentialsResolver::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('No Pey tenant resolver is bound.');

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'worker-a');
    }

    public function testEachTenantHasItsOwnFake(): void
    {
        $fake = $this->fakePey();

        $payment = self::paidQr('worker-a');

        self::assertSame(Pey::tenantFake('worker-a'), Pey::forTenant('worker-a'));
        self::assertNotSame(Pey::tenantFake('worker-a'), Pey::tenantFake('worker-b'));
        self::assertCount(1, Pey::tenantFake('worker-a')->callsTo('codi.createQr'));
        self::assertSame([], Pey::tenantFake('worker-b')->recordedCalls());
        self::assertSame([], $fake->recordedCalls());
        self::assertTrue(Pey::forTenant('worker-a')->transactions()->get($payment->transaction->id)->isPaid());
    }

    public function testNeitherTenantNorTheGlobalFakeReadsAnotherOnesTransaction(): void
    {
        $global = $this->fakePey();
        $globalQr = $global->codi()->createQr(new CreateQrRequest('150.00'));
        $clients = [
            'worker-a' => Pey::forTenant('worker-a'),
            'worker-b' => Pey::forTenant('worker-b'),
            'global' => $global,
        ];
        $transactions = [
            'worker-a' => self::paidQr('worker-a')->transaction->id,
            'worker-b' => self::paidQr('worker-b')->transaction->id,
            'global' => $global->simulateQrPayment($globalQr->id)->transaction->id,
        ];

        foreach ($clients as $reader => $client) {
            foreach ($transactions as $owner => $id) {
                if ($reader === $owner) {
                    self::assertTrue($client->transactions()->get($id)->isPaid());

                    continue;
                }
                try {
                    $client->transactions()->get($id);
                    self::fail(\sprintf('%s read the transaction of %s.', $reader, $owner));
                } catch (NotFoundException) {
                }
            }
        }
    }

    /**
     * @param \Illuminate\Routing\Router $router
     */
    protected function defineRoutes($router): void
    {
        Route::peyWebhooks();
        Route::peyTenantWebhooks();
    }

    private static function paidQr(string $tenant): SimulatedPayment
    {
        $qr = Pey::forTenant($tenant)->codi()->createQr(new CreateQrRequest('150.00', concept: 'Order 1'));

        return Pey::tenantFake($tenant)->simulateQrPayment($qr->id);
    }

    private function application(): Application
    {
        $app = $this->app;
        self::assertNotNull($app);

        return $app;
    }
}
