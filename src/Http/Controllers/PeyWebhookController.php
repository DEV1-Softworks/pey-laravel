<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Http\Controllers;

use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyTenantWebhook;
use Dev1\Pey\Laravel\Http\Middleware\VerifyPeyWebhook;
use Dev1\Pey\Laravel\Webhooks\WebhookDeduplicator;
use Dev1\Pey\Laravel\Webhooks\WebhookEvents;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives a webhook that VerifyPeyWebhook or VerifyPeyTenantWebhook verified,
 * and dispatches its events once per webhook id (per tenant and webhook id on
 * a tenant route). The events carry the tenant, or null.
 *
 * - A new id dispatches PeyWebhookReceived and then the typed event, and is
 *   answered `200 {"status":"received"}`.
 * - An id already seen within `pey.webhooks.dedup_ttl` dispatches nothing and
 *   is answered `200 {"status":"duplicate"}`, so Pey stops retrying.
 * - If a listener throws, the id is forgotten and the error propagates (500),
 *   so Pey delivers the webhook again.
 *
 * Queue the listeners, so the answer is quick.
 */
final class PeyWebhookController
{
    public function __construct(
        private readonly WebhookDeduplicator $deduplicator,
        private readonly Dispatcher $events,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $webhook = VerifyPeyWebhook::verifiedWebhook($request);
        $tenant = self::tenant($request);

        if (!$this->deduplicator->claim($webhook->id, $tenant)) {
            return new JsonResponse(['status' => 'duplicate']);
        }

        try {
            foreach (WebhookEvents::for($webhook, $tenant) as $event) {
                $this->events->dispatch($event);
            }
        } catch (\Throwable $e) {
            $this->deduplicator->release($webhook->id, $tenant);

            throw $e;
        }

        return new JsonResponse(['status' => 'received']);
    }

    /**
     * The tenant VerifyPeyTenantWebhook verified, or null behind VerifyPeyWebhook.
     */
    private static function tenant(Request $request): ?string
    {
        $tenant = $request->attributes->get(VerifyPeyTenantWebhook::ATTRIBUTE);

        return \is_string($tenant) ? $tenant : null;
    }
}
