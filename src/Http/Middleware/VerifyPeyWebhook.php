<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Http\Middleware;

use Dev1\Pey\Webhooks\VerifiedWebhook;
use Dev1\Pey\Webhooks\WebhookVerifier;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies a Pey webhook with the SDK's WebhookVerifier before anything else
 * reads it, and passes the verified webhook on in the request attributes.
 *
 * It verifies the raw body (`$request->getContent()`) and the headers, and
 * never reads the request input, so nothing acts on an unverified body. A
 * request that fails is answered `400 {"error":"invalid_webhook"}`, and only
 * the reason is logged: never the body, the headers or the secret.
 *
 * The verifier is resolved per request, so a missing PEY_WEBHOOK_SECRET
 * surfaces as a ConfigurationException when a webhook arrives, not at boot.
 */
final class VerifyPeyWebhook
{
    /**
     * The request attribute that holds the VerifiedWebhook.
     */
    public const ATTRIBUTE = 'pey.webhook';

    public function __construct(
        private readonly WebhookVerifier $verifier,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param \Closure(Request): Response $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $webhook = WebhookVerification::verify($request, $this->verifier, $this->logger);
        if (!$webhook instanceof VerifiedWebhook) {
            return $webhook;
        }

        $request->attributes->set(self::ATTRIBUTE, $webhook);

        return $next($request);
    }

    /**
     * The webhook this middleware (or VerifyPeyTenantWebhook) verified, for a
     * controller behind it.
     *
     * @throws \LogicException when the request did not pass through either middleware
     */
    public static function verifiedWebhook(Request $request): VerifiedWebhook
    {
        $webhook = $request->attributes->get(self::ATTRIBUTE);

        return $webhook instanceof VerifiedWebhook
            ? $webhook
            : throw new \LogicException('This request has no verified Pey webhook. Put the route behind the VerifyPeyWebhook middleware.');
    }
}
