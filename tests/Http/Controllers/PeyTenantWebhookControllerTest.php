<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Http\Controllers;

use Dev1\Pey\Laravel\Clock\LaravelClock;
use Dev1\Pey\Laravel\Events\BankAccountUpdated;
use Dev1\Pey\Laravel\Events\CodiPushNotificationPaymentReceived;
use Dev1\Pey\Laravel\Events\CodiQrPaymentReceived;
use Dev1\Pey\Laravel\Events\PaymentLinkStatusUpdated;
use Dev1\Pey\Laravel\Events\PeyWebhookReceived;
use Dev1\Pey\Laravel\Events\UnknownPeyEvent;
use Dev1\Pey\Laravel\Http\Controllers\PeyWebhookController;
use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyTenantWebhook;
use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyWebhook;
use Dev1\Pey\Laravel\Http\Middleware\WebhookVerification;
use Dev1\Pey\Laravel\PeyServiceProvider;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tenancy\PeyTenants;
use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Dev1\Pey\Laravel\Tenancy\TenantLogger;
use Dev1\Pey\Laravel\Tests\Support\ArrayTenantResolver;
use Dev1\Pey\Laravel\Tests\Support\PostsPeyWebhooks;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Laravel\Tests\Support\WebhookBodies;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\Laravel\Webhooks\WebhookDeduplicator;
use Dev1\Pey\Laravel\Webhooks\WebhookEvents;
use Dev1\Pey\Testing\SignedWebhook;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * The webhook controller behind `Route::peyTenantWebhooks()`.
 */
#[CoversClass(PeyWebhookController::class)]
#[UsesClass(VerifyPeyTenantWebhook::class)]
#[UsesClass(VerifyPeyWebhook::class)]
#[UsesClass(WebhookVerification::class)]
#[UsesClass(WebhookDeduplicator::class)]
#[UsesClass(WebhookEvents::class)]
#[UsesClass(PeyTenants::class)]
#[UsesClass(TenantCredentials::class)]
#[UsesClass(TenantLogger::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
#[UsesClass(PeyWebhookReceived::class)]
#[UsesClass(CodiQrPaymentReceived::class)]
#[UsesClass(CodiPushNotificationPaymentReceived::class)]
#[UsesClass(PaymentLinkStatusUpdated::class)]
#[UsesClass(BankAccountUpdated::class)]
#[UsesClass(UnknownPeyEvent::class)]
final class PeyTenantWebhookControllerTest extends TestCase
{
    use PostsPeyWebhooks;

    /**
     * @var list<object>
     */
    private array $dispatched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->configureWebhookSecrets();
        $app = $this->application();
        $app->instance(TenantCredentialsResolver::class, ArrayTenantResolver::withTenants('worker-a', 'worker-b'));

        EventFacade::listen('Dev1\Pey\Laravel\Events\*', function (string $name, array $payload): void {
            $event = $payload[0] ?? null;
            self::assertIsObject($event);
            $this->dispatched[] = $event;
        });
    }

    public function testEveryEventCarriesTheTenant(): void
    {
        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::qrPayment(), 'msg_tenant'))
            ->assertOk()->assertExactJson(['status' => 'received']);

        self::assertCount(2, $this->dispatched);
        [$generic, $typed] = $this->dispatched;
        self::assertInstanceOf(PeyWebhookReceived::class, $generic);
        self::assertInstanceOf(CodiQrPaymentReceived::class, $typed);
        self::assertSame('worker-a', $generic->tenant);
        self::assertSame('worker-a', $typed->tenant);
        self::assertSame('msg_tenant', $typed->webhook->id);
    }

    public function testEachTenantHasItsOwnDuplicates(): void
    {
        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN, 'msg_shared'))->assertExactJson(['status' => 'received']);
        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN, 'msg_shared'))->assertExactJson(['status' => 'duplicate']);

        // Tenant A cannot pre-claim an id that tenant B or the global route receives.
        $this->postTo('worker-b', self::signFor('worker-b', WebhookBodies::UNKNOWN, 'msg_shared'))->assertExactJson(['status' => 'received']);
        $this->postWebhook(self::sign(WebhookBodies::UNKNOWN, 'msg_shared'))->assertExactJson(['status' => 'received']);

        self::assertSame(['worker-a', 'worker-a', 'worker-b', 'worker-b', null, null], array_map(
            static fn(object $event): ?string => property_exists($event, 'tenant') && \is_string($event->tenant) ? $event->tenant : null,
            $this->dispatched,
        ));
    }

    public function testAFailingListenerReleasesTheTenantsIdOnly(): void
    {
        $calls = 0;
        EventFacade::listen(UnknownPeyEvent::class, static function (UnknownPeyEvent $event) use (&$calls): void {
            if ($event->tenant === 'worker-a' && ++$calls === 1) {
                throw new \RuntimeException('The listener failed.');
            }
        });

        $this->postTo('worker-b', self::signFor('worker-b', WebhookBodies::UNKNOWN, 'msg_retry'))->assertOk();
        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN, 'msg_retry'))->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);

        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN, 'msg_retry'))->assertExactJson(['status' => 'received']);
        $this->postTo('worker-b', self::signFor('worker-b', WebhookBodies::UNKNOWN, 'msg_retry'))->assertExactJson(['status' => 'duplicate']);
        self::assertSame(2, $calls);
    }

    public function testTheRouteTakesAnyUriWithATenant(): void
    {
        $this->postWebhook(self::signFor('worker-b', WebhookBodies::UNKNOWN), uri: '/hooks/workers/worker-b/pey')
            ->assertOk()->assertExactJson(['status' => 'received']);
    }

    /**
     * The web group encrypts cookies, so it needs an application key. A
     * random one, so the repository holds no key-shaped literal.
     *
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $app->make('config')->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    }

    /**
     * Inside the web group, as in an application's routes/web.php, next to
     * the global route.
     *
     * @param \Illuminate\Routing\Router $router
     */
    protected function defineWebRoutes($router): void
    {
        Route::peyWebhooks();
        Route::peyTenantWebhooks();
        Route::peyTenantWebhooks('/hooks/workers/{tenant}/pey')->name('pey-laravel-test.custom');
    }

    private static function signFor(string $tenant, string $body, ?string $id = null): SignedWebhook
    {
        return self::sign($body, $id, TestSecrets::tenantWebhookSecret($tenant));
    }

    /**
     * @return TestResponse<Response>
     */
    private function postTo(string $tenant, SignedWebhook $signed): TestResponse
    {
        return $this->postWebhook($signed, uri: '/webhooks/pey/' . $tenant);
    }

    private function application(): Application
    {
        $app = $this->app;
        self::assertNotNull($app);

        return $app;
    }
}
