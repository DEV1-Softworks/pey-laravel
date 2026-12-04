<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tenancy;

use Dev1\Pey\Security\Secret;

/**
 * One tenant's Pey credentials, as a TenantCredentialsResolver returns them.
 *
 * Every value is a `Secret`, so it never appears in dumps, logs or
 * exceptions, and serializing this object throws. The SDK validates the
 * formats when it uses them: the API key when the tenant's client is built,
 * and the `whsec_` secrets when one of the tenant's webhooks arrives.
 */
final readonly class TenantCredentials
{
    /**
     * The secrets the tenant's webhooks are verified with: the current one
     * first, then the previous one while it is rotated. Empty when the tenant
     * receives no webhooks.
     *
     * @var list<Secret>
     */
    public array $webhookSecrets;

    /**
     * @param list<Secret> $webhookSecrets the current secret first, then the previous one during a rotation
     *
     * @throws \InvalidArgumentException when $webhookSecrets holds anything other than Secret objects
     */
    public function __construct(
        #[\SensitiveParameter]
        public Secret $apiKey,
        #[\SensitiveParameter]
        array $webhookSecrets = [],
    ) {
        $this->webhookSecrets = self::secrets($webhookSecrets);
    }

    /**
     * @return list<Secret>
     */
    private static function secrets(#[\SensitiveParameter] mixed $value): array
    {
        $secrets = [];
        foreach (\is_array($value) ? $value : [] as $secret) {
            $secrets[] = $secret instanceof Secret
                ? $secret
                : throw new \InvalidArgumentException(\sprintf('Each tenant webhook secret must be a %s.', Secret::class));
        }

        return $secrets;
    }
}
