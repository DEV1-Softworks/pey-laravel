<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Http\Middleware;

use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tenancy\PeyTenants;
use Dev1\Pey\Webhooks\VerifiedWebhook;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies a webhook sent to one tenant's URL with that tenant's own secrets,
 * before anything else reads it. `Route::peyTenantWebhooks()` puts it in front
 * of the webhook controller.
 *
 * 1. It takes the tenant from the route's `{tenant}` parameter, as written in
 *    the URL (a route binding on the parameter does not change it).
 * 2. It asks the bound TenantCredentialsResolver for the tenant's credentials.
 *    An unknown tenant, or one with no webhook secret, is answered
 *    `404 {"error":"unknown_tenant"}` without reading the body. Only a known
 *    tenant without a secret is logged.
 * 3. It verifies the raw body and the headers with the SDK's WebhookVerifier,
 *    on the tenant's secrets (current and previous) and the global tolerance.
 *    A failure is answered `400 {"error":"invalid_webhook"}`, exactly as on
 *    `Route::peyWebhooks()`, and logged with the reason and the tenant.
 *
 * It passes the verified webhook and the tenant on in the request attributes.
 * Nothing is cached: a secret the application rotates applies to the next
 * webhook.
 */
final class VerifyPeyTenantWebhook
{
    /**
     * The request attribute that holds the tenant.
     */
    public const ATTRIBUTE = 'pey.tenant';

    /**
     * The route parameter that names the tenant.
     */
    public const PARAMETER = 'tenant';

    public function __construct(
        private readonly PeyTenants $tenants,
        #[\SensitiveParameter]
        private readonly Repository $config,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @param \Closure(Request): Response $next
     *
     * @throws ConfigurationException when no TenantCredentialsResolver is bound, or a tenant's secret or a setting is invalid
     * @throws \LogicException        when the route has no {tenant} parameter
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $tenant = self::routeTenant($request);
        $credentials = $this->tenants->credentials($tenant);

        if ($credentials === null) {
            return self::unknownTenant();
        }

        $logger = $this->tenants->logger($tenant);

        if ($credentials->webhookSecrets === []) {
            $logger->warning('Pey webhook rejected: the tenant has no webhook secret.', ['reason' => 'no_webhook_secret']);

            return self::unknownTenant();
        }

        $verifier = CoreFactory::tenantWebhookVerifier($this->config, $credentials->webhookSecrets, $this->clock);
        $webhook = WebhookVerification::verify($request, $verifier, $logger);
        if (!$webhook instanceof VerifiedWebhook) {
            return $webhook;
        }

        $request->attributes->set(VerifyPeyWebhook::ATTRIBUTE, $webhook);
        $request->attributes->set(self::ATTRIBUTE, $tenant);

        return $next($request);
    }

    /**
     * The tenant whose webhook this middleware verified, for a controller
     * behind it. The webhook itself is `VerifyPeyWebhook::verifiedWebhook()`.
     *
     * @throws \LogicException when the request did not pass through this middleware
     */
    public static function tenant(Request $request): string
    {
        $tenant = $request->attributes->get(self::ATTRIBUTE);

        return \is_string($tenant)
            ? $tenant
            : throw new \LogicException('This request has no verified Pey tenant. Put the route behind the VerifyPeyTenantWebhook middleware.');
    }

    /**
     * @throws \LogicException
     */
    private static function routeTenant(Request $request): string
    {
        $route = $request->route();
        $tenant = $route instanceof Route ? $route->originalParameter(self::PARAMETER) : null;

        return \is_string($tenant) && $tenant !== ''
            ? $tenant
            : throw new \LogicException('The Pey tenant webhook route has no {tenant} parameter. Register it with Route::peyTenantWebhooks(), whose URI must contain {tenant}.');
    }

    private static function unknownTenant(): JsonResponse
    {
        return new JsonResponse(['error' => 'unknown_tenant'], Response::HTTP_NOT_FOUND);
    }
}
