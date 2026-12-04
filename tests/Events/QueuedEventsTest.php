<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Events;

use Dev1\Pey\Laravel\Clock\LaravelClock;
use Dev1\Pey\Laravel\Events\BankAccountUpdated;
use Dev1\Pey\Laravel\Events\CodiPushNotificationPaymentReceived;
use Dev1\Pey\Laravel\Events\CodiQrPaymentReceived;
use Dev1\Pey\Laravel\Events\PaymentLinkStatusUpdated;
use Dev1\Pey\Laravel\Events\PeyWebhookReceived;
use Dev1\Pey\Laravel\Events\UnknownPeyEvent;
use Dev1\Pey\Laravel\PeyServiceProvider;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tests\Support\QueuedListener;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Laravel\Tests\Support\VerifiedWebhooks;
use Dev1\Pey\Laravel\Tests\Support\WebhookBodies;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\Laravel\Webhooks\WebhookEvents;
use Illuminate\Events\CallQueuedListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Every event is serialized as Laravel's queue does for a queued listener,
 * and must carry no secret, no raw body and no header.
 */
#[CoversClass(PeyWebhookReceived::class)]
#[CoversClass(CodiQrPaymentReceived::class)]
#[CoversClass(CodiPushNotificationPaymentReceived::class)]
#[CoversClass(PaymentLinkStatusUpdated::class)]
#[CoversClass(BankAccountUpdated::class)]
#[CoversClass(UnknownPeyEvent::class)]
#[UsesClass(WebhookEvents::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
#[UsesClass(CoreFactory::class)]
final class QueuedEventsTest extends TestCase
{
    #[DataProvider('provideBodies')]
    public function testQueuedEventsCarryNoSecretRawBodyOrHeader(string $body): void
    {
        config()->set('pey.api_key', TestSecrets::API_KEY);
        config()->set('pey.webhooks.secrets', [TestSecrets::webhookSecret(), TestSecrets::previousWebhookSecret()]);
        [$webhook, $signed] = VerifiedWebhooks::verify($body, 'msg_queued');

        $events = WebhookEvents::for($webhook);
        self::assertCount(2, $events);

        foreach ($events as $event) {
            $payload = serialize(new CallQueuedListener(QueuedListener::class, 'handle', [$event]));

            foreach ([$signed->body, $signed->headers['webhook-signature'], TestSecrets::API_KEY, TestSecrets::webhookSecret(), TestSecrets::previousWebhookSecret()] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $payload, $event::class . ' must not carry it.');
            }

            $job = unserialize($payload);
            self::assertInstanceOf(CallQueuedListener::class, $job);
            self::assertEquals([$event], $job->data);
        }
    }

    #[DataProvider('provideBodies')]
    public function testQueuedEventsKeepTheTenantAndCarryNoTenantSecret(string $body): void
    {
        [$webhook, $signed] = VerifiedWebhooks::verify($body, 'msg_queued');

        foreach (WebhookEvents::for($webhook, 'worker-a') as $event) {
            $payload = serialize(new CallQueuedListener(QueuedListener::class, 'handle', [$event]));

            foreach ([$signed->body, $signed->headers['webhook-signature'], TestSecrets::tenantApiKey('worker-a'), TestSecrets::tenantWebhookSecret('worker-a')] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $payload, $event::class . ' must not carry it.');
            }

            $job = unserialize($payload);
            self::assertInstanceOf(CallQueuedListener::class, $job);
            self::assertEquals([$event], $job->data);
            $restored = $job->data[0] ?? null;
            self::assertIsObject($restored);
            self::assertTrue(property_exists($restored, 'tenant'));
            self::assertSame('worker-a', $restored->tenant);
        }
    }

    /**
     * A listener job that 0.1.0 queued, before events carried a tenant, is
     * handled after an upgrade with a null tenant, not an Error.
     */
    #[DataProvider('provideBodies')]
    public function testAnEventQueuedByVersion010IsRestoredWithoutATenant(string $body): void
    {
        [$webhook] = VerifiedWebhooks::verify($body, 'msg_queued');

        foreach (WebhookEvents::for($webhook) as $event) {
            $restored = unserialize(self::asQueuedByVersion010(serialize($event)));

            self::assertIsObject($restored);
            self::assertSame($event::class, $restored::class);
            self::assertTrue(property_exists($restored, 'tenant') && property_exists($restored, 'webhook'));
            self::assertNull($restored->tenant);
            self::assertEquals($event, $restored);
        }
    }

    /**
     * Documented on the event: queued listeners receive the full CLABE. If the
     * SDK starts masking it, update the docs and this test.
     */
    public function testBankAccountUpdatedCarriesTheFullClabeAsDocumented(): void
    {
        [$webhook] = VerifiedWebhooks::verify(WebhookBodies::bankAccountActivated());
        $event = WebhookEvents::for($webhook)[1] ?? null;
        self::assertInstanceOf(BankAccountUpdated::class, $event);

        self::assertStringContainsString(TestSecrets::CLABE, serialize(new CallQueuedListener(QueuedListener::class, 'handle', [$event])));
    }

    /**
     * The same event as 0.1.0 serialized it: without the trailing tenant.
     */
    private static function asQueuedByVersion010(string $serialized): string
    {
        $withoutTenant = preg_replace('/^(O:\d+:"[^"]+":)(\d+)(:\{.*)s:6:"tenant";N;\}$/sD', '$1$2$3}', $serialized, 1, $count);
        self::assertSame(1, $count, 'The tenant must be the last property.');
        self::assertIsString($withoutTenant);

        // One property fewer.
        return (string) preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', static fn(array $m): string => $m[1] . ((int) $m[2] - 1), $withoutTenant, 1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBodies(): iterable
    {
        yield 'QR payment' => [WebhookBodies::qrPayment()];
        yield 'push notification payment' => [WebhookBodies::pushNotificationPayment()];
        yield 'payment link paid' => [WebhookBodies::paymentLinkPaid()];
        yield 'bank account activated' => [WebhookBodies::bankAccountActivated()];
        yield 'unknown type' => [WebhookBodies::UNKNOWN];
    }
}
