<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Tenancy;

use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Security\Secret;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantCredentials::class)]
final class TenantCredentialsTest extends TestCase
{
    public function testItHoldsTheKeyAndTheWebhookSecretsInOrder(): void
    {
        $key = new Secret(TestSecrets::tenantApiKey('worker-a'));
        $current = new Secret(TestSecrets::tenantWebhookSecret('worker-a'));
        $previous = new Secret(TestSecrets::previousTenantWebhookSecret('worker-a'));

        $credentials = new TenantCredentials($key, [$current, $previous]);

        self::assertSame($key, $credentials->apiKey);
        self::assertSame([$current, $previous], $credentials->webhookSecrets);
    }

    public function testATenantMayReceiveNoWebhooks(): void
    {
        self::assertSame([], (new TenantCredentials(new Secret(TestSecrets::tenantApiKey('worker-a'))))->webhookSecrets);
    }

    public function testTheWebhookSecretsBecomeAList(): void
    {
        $current = new Secret(TestSecrets::tenantWebhookSecret('worker-a'));
        $previous = new Secret(TestSecrets::previousTenantWebhookSecret('worker-a'));

        $credentials = self::credentials(new Secret(TestSecrets::tenantApiKey('worker-a')), ['current' => $current, 'previous' => $previous]);

        self::assertSame([$current, $previous], $credentials->webhookSecrets);
    }

    public function testAWebhookSecretMustBeASecretAndIsNeverEchoed(): void
    {
        $plain = TestSecrets::tenantWebhookSecret('worker-a');

        try {
            self::credentials(new Secret(TestSecrets::tenantApiKey('worker-a')), [$plain]);
            self::fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString(Secret::class, $e->getMessage());
            self::assertStringNotContainsString($plain, $e->getMessage());
        }
    }

    public function testItNeverExposesTheSecrets(): void
    {
        $credentials = new TenantCredentials(
            new Secret(TestSecrets::tenantApiKey('worker-a')),
            [new Secret(TestSecrets::tenantWebhookSecret('worker-a')), new Secret(TestSecrets::previousTenantWebhookSecret('worker-a'))],
        );

        ob_start();
        var_dump($credentials);
        $dumps = (string) ob_get_clean() . var_export($credentials, true) . print_r($credentials, true) . json_encode($credentials);

        foreach ([TestSecrets::tenantApiKey('worker-a'), TestSecrets::tenantWebhookSecret('worker-a'), TestSecrets::previousTenantWebhookSecret('worker-a')] as $secret) {
            self::assertStringNotContainsString($secret, $dumps);
        }
    }

    public function testItCannotBeSerialized(): void
    {
        $this->expectException(\Throwable::class);

        serialize(new TenantCredentials(new Secret(TestSecrets::tenantApiKey('worker-a'))));
    }

    /**
     * Built through reflection, to pass what the constructor's types forbid.
     */
    private static function credentials(Secret $apiKey, mixed $webhookSecrets): TenantCredentials
    {
        return (new \ReflectionClass(TenantCredentials::class))->newInstance($apiKey, $webhookSecrets);
    }
}
