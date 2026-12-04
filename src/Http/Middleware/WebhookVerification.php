<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Http\Middleware;

use Dev1\Pey\Exception\UnexpectedResponseException;
use Dev1\Pey\Exception\WebhookVerificationException;
use Dev1\Pey\Webhooks\VerifiedWebhook;
use Dev1\Pey\Webhooks\WebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The verification both webhook middlewares share, so they reject the same
 * requests in the same way.
 *
 * It hands the raw body (`$request->getContent()`) and the headers to the
 * SDK's WebhookVerifier, and never reads the request input. A failure is
 * answered `400 {"error":"invalid_webhook"}`, and only the reason is logged:
 * never the body, the headers or the secret.
 *
 * @internal
 */
final class WebhookVerification
{
    /**
     * The verified webhook, or the response that rejects the request.
     */
    public static function verify(Request $request, WebhookVerifier $verifier, LoggerInterface $logger): VerifiedWebhook|JsonResponse
    {
        try {
            return $verifier->verify($request->getContent(), $request->headers->all());
        } catch (WebhookVerificationException $e) {
            $logger->warning('Pey webhook rejected: {reason}.', ['reason' => $e->failure()->value]);

            return self::rejected();
        } catch (UnexpectedResponseException $e) {
            // The signature is valid, but the SDK cannot read the event. The
            // message names the field, never its value. Pey retries it, so an
            // SDK upgrade can still process it.
            $logger->error('A verified Pey webhook could not be read: {error}', ['reason' => 'invalid_event', 'error' => $e->getMessage()]);

            return self::rejected();
        }
    }

    private static function rejected(): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_webhook'], Response::HTTP_BAD_REQUEST);
    }
}
