<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Testing;

use Dev1\Pey\Dto\Request\CreateQrRequest;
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
use Dev1\Pey\Laravel\Tests\Support\WebhookBodies;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\Laravel\Webhooks\WebhookDeduplicator;
use Dev1\Pey\Laravel\Webhooks\WebhookEvents;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * An application that routes Pey to the controller itself, without the
 * pey.webhooks and pey.tenant-webhooks route names: webhooks go to
 * /webhooks/pey and /webhooks/pey/{tenant}.
 */
#[CoversTrait(InteractsWithPey::class)]
#[UsesClass(Pey::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
#[UsesClass(VerifyPeyWebhook::class)]
#[UsesClass(VerifyPeyTenantWebhook::class)]
#[UsesClass(WebhookVerification::class)]
#[UsesClass(PeyTenants::class)]
#[UsesClass(TenantCredentials::class)]
#[UsesClass(TenantLogger::class)]
#[UsesClass(UnknownPeyEvent::class)]
#[UsesClass(PeyWebhookController::class)]
#[UsesClass(WebhookDeduplicator::class)]
#[UsesClass(WebhookEvents::class)]
#[UsesClass(PeyWebhookReceived::class)]
#[UsesClass(CodiQrPaymentReceived::class)]
#[UsesClass(FakeTenantClients::class)]
final class InteractsWithPeyWithoutNamedRouteTest extends TestCase
{
    use InteractsWithPey;

    public function testItPostsToTheDefaultUri(): void
    {
        $fake = $this->fakePey();
        $payment = $fake->simulateQrPayment(Pey::codi()->createQr(new CreateQrRequest('150.00'))->id);

        $this->postPeyWebhook($payment)->assertOk();

        $this->assertPeyWebhookDispatched(CodiQrPaymentReceived::class);
    }

    public function testItPostsATenantsWebhookToTheDefaultTenantUri(): void
    {
        $resolver = ArrayTenantResolver::withTenants('acme corp');
        $app = $this->app;
        self::assertNotNull($app);
        $app->instance(TenantCredentialsResolver::class, $resolver);

        $this->postPeyWebhook(WebhookBodies::UNKNOWN, tenant: 'acme corp')->assertOk();

        $this->assertPeyWebhookDispatched(UnknownPeyEvent::class, static fn(object $event): bool => $event instanceof UnknownPeyEvent && $event->tenant === 'acme corp');
    }

    /**
     * @param \Illuminate\Routing\Router $router
     */
    protected function defineRoutes($router): void
    {
        $router->post(PeyServiceProvider::WEBHOOK_URI, PeyWebhookController::class)->middleware(VerifyPeyWebhook::class);
        $router->post(PeyServiceProvider::TENANT_WEBHOOK_URI, PeyWebhookController::class)->middleware(VerifyPeyTenantWebhook::class);
    }
}
