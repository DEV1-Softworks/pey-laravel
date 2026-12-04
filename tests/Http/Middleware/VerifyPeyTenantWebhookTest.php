<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Http\Middleware;

use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Laravel\Clock\LaravelClock;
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
use Dev1\Pey\Laravel\Tests\Support\InputTrapRequest;
use Dev1\Pey\Laravel\Tests\Support\PostsPeyWebhooks;
use Dev1\Pey\Laravel\Tests\Support\RecordingLogger;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Laravel\Tests\Support\WebhookBodies;
use Dev1\Pey\Laravel\Tests\TestCase;
use Dev1\Pey\Security\Secret;
use Dev1\Pey\Testing\SignedWebhook;
use Dev1\Pey\Webhooks\VerificationFailure;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(VerifyPeyTenantWebhook::class)]
#[CoversClass(WebhookVerification::class)]
#[UsesClass(VerifyPeyWebhook::class)]
#[UsesClass(PeyTenants::class)]
#[UsesClass(TenantCredentials::class)]
#[UsesClass(TenantLogger::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
final class VerifyPeyTenantWebhookTest extends TestCase
{
    use PostsPeyWebhooks;

    /**
     * A route behind the middleware that echoes what it verified.
     */
    private const URI = '/pey-laravel-test/tenants/%s/verified';

    private ArrayTenantResolver $resolver;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->resolver = ArrayTenantResolver::withTenants('worker-a', 'worker-b');
        $this->resolver->add('worker-no-webhooks', new TenantCredentials(new Secret(TestSecrets::tenantApiKey('worker-no-webhooks'))));
        $this->logger = new RecordingLogger();
        $this->application()->instance(TenantCredentialsResolver::class, $this->resolver);
        $this->application()->instance(PeyServiceProvider::LOGGER, $this->logger);
    }

    // ------------------------------------------------------------- accepted

    public function testItPassesTheVerifiedWebhookAndTheTenantOn(): void
    {
        $response = $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::qrPayment(), 'msg_accepted'));

        $response->assertOk()->assertExactJson(['tenant' => 'worker-a', 'id' => 'msg_accepted', 'type' => 'codi.qr.payment_received']);
        self::assertSame([], $this->logger->records);
        self::assertSame(['worker-a'], $this->resolver->calls);
    }

    public function testItAcceptsTheTenantsPreviousSecretDuringARotation(): void
    {
        $signed = self::sign(WebhookBodies::UNKNOWN, 'msg_rotation', TestSecrets::previousTenantWebhookSecret('worker-a'));

        $this->postTo('worker-a', $signed)->assertOk()->assertJson(['tenant' => 'worker-a', 'id' => 'msg_rotation']);
    }

    public function testANewSecretAppliesToTheNextWebhook(): void
    {
        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN))->assertOk();

        $this->resolver->add('worker-a', new TenantCredentials(new Secret(TestSecrets::tenantApiKey('worker-a')), [new Secret(TestSecrets::tenantWebhookSecret('worker-a-rotated'))]));

        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::UNKNOWN))->assertStatus(Response::HTTP_BAD_REQUEST);
        $this->postTo('worker-a', self::signFor('worker-a-rotated', WebhookBodies::UNKNOWN))->assertOk();
    }

    public function testItReadsTheTenantAsWrittenInTheUrl(): void
    {
        $this->application()->make('router')->bind('tenant', static fn(string $value): object => (object) ['bound' => $value]);

        $response = $this->postWebhook(self::signFor('worker-a', WebhookBodies::UNKNOWN), uri: '/pey-laravel-test/bound/worker-a');

        $response->assertOk()->assertJson(['tenant' => 'worker-a']);
        self::assertSame(['worker-a'], $this->resolver->calls);
    }

    // ------------------------------------------------------------- unknown

    public function testAnUnknownTenantIsNotFoundWithoutReadingTheBody(): void
    {
        $signed = self::signFor('worker-a', WebhookBodies::qrPayment());
        $next = static fn(): Response => new Response('passed');

        $response = $this->middleware()->handle(self::trapRequest('worker-unknown', $signed->headers, $signed->body), $next);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('{"error":"unknown_tenant"}', $response->getContent());
        self::assertSame([], $this->logger->records);
    }

    public function testATenantWithoutAWebhookSecretIsNotFoundAndLogged(): void
    {
        $response = $this->postTo('worker-no-webhooks', self::signFor('worker-a', WebhookBodies::qrPayment()));

        $response->assertNotFound()->assertExactJson(['error' => 'unknown_tenant']);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Pey webhook rejected: the tenant has no webhook secret.',
            'context' => ['tenant' => 'worker-no-webhooks', 'reason' => 'no_webhook_secret'],
        ]], $this->logger->records);
    }

    // ------------------------------------------------------------- rejected

    public function testAnotherTenantsSignatureIsRejected(): void
    {
        $response = $this->postTo('worker-b', self::signFor('worker-a', WebhookBodies::qrPayment()));

        $this->assertRejected($response, 'worker-b', VerificationFailure::InvalidSignature);
    }

    public function testTheGlobalSecretDoesNotVerifyATenantsWebhook(): void
    {
        config()->set('pey.webhooks.secrets', [TestSecrets::webhookSecret()]);

        $response = $this->postTo('worker-a', self::sign(WebhookBodies::qrPayment(), secret: TestSecrets::webhookSecret()));

        $this->assertRejected($response, 'worker-a', VerificationFailure::InvalidSignature);
    }

    public function testATamperedBodyIsRejectedBeforeItIsRead(): void
    {
        $signed = self::signFor('worker-a', WebhookBodies::qrPayment());

        $response = $this->postWebhook($signed, body: str_replace('150', '151', $signed->body), uri: \sprintf(self::URI, 'worker-a'));
        $this->assertRejected($response, 'worker-a', VerificationFailure::InvalidSignature);

        $trapped = $this->middleware()->handle(self::trapRequest('worker-a', $signed->headers, $signed->body . ' '), static fn(): Response => new Response('passed'));
        self::assertSame(Response::HTTP_BAD_REQUEST, $trapped->getStatusCode());
    }

    #[DataProvider('provideStaleTimestamps')]
    public function testAStaleOrFutureTimestampIsRejected(int $offset, VerificationFailure $failure): void
    {
        $signed = self::sign(WebhookBodies::qrPayment(), secret: TestSecrets::tenantWebhookSecret('worker-a'), timestamp: Date::now()->getTimestamp() + $offset);

        $this->assertRejected($this->postTo('worker-a', $signed), 'worker-a', $failure);
    }

    #[DataProvider('provideHeaderNames')]
    public function testAMissingHeaderIsRejected(string $header): void
    {
        $signed = self::signFor('worker-a', WebhookBodies::qrPayment());
        $headers = $signed->headers;
        unset($headers[$header]);

        $response = $this->postWebhook($signed, $headers, uri: \sprintf(self::URI, 'worker-a'));

        $this->assertRejected($response, 'worker-a', VerificationFailure::MissingHeader);
    }

    public function testAVerifiedBodyTheSdkCannotReadIsRejected(): void
    {
        $response = $this->postTo('worker-a', self::signFor('worker-a', '{"type":"codi.qr.payment_received"}'));

        $response->assertStatus(Response::HTTP_BAD_REQUEST)->assertExactJson(['error' => 'invalid_webhook']);
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['tenant' => 'worker-a', 'reason' => 'invalid_event'], array_intersect_key($this->logger->records[0]['context'], ['tenant' => true, 'reason' => true]));
    }

    public function testItNeverLogsTheBodyTheHeadersOrTheTenantsSecrets(): void
    {
        $signed = self::signFor('worker-a', WebhookBodies::qrPayment(), 'msg_never_logged');
        $this->postWebhook($signed, body: $signed->body . ' ', uri: \sprintf(self::URI, 'worker-a'));
        $this->postTo('worker-b', $signed);
        $this->postTo('worker-a', self::signFor('worker-a', '{"type":"codi.qr.payment_received","transactionId":"tx_never_logged"}', 'msg_never_logged'));

        self::assertCount(3, $this->logger->records);
        $dump = $this->logger->dump();
        foreach ([$signed->body, 'tx_never_logged', 'msg_never_logged', $signed->headers['webhook-signature'], TestSecrets::tenantApiKey('worker-a'), TestSecrets::tenantWebhookSecret('worker-a'), TestSecrets::tenantWebhookSecret('worker-b')] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }
    }

    // --------------------------------------------------------- configuration

    public function testWithoutAResolverAWebhookFailsWithAClearError(): void
    {
        $this->application()->offsetUnset(TenantCredentialsResolver::class);
        $this->withoutExceptionHandling();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Bind Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver');

        $this->postTo('worker-a', self::signFor('worker-a', WebhookBodies::qrPayment()));
    }

    public function testARouteWithoutATenantParameterFailsWithAClearError(): void
    {
        $this->withoutExceptionHandling();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('whose URI must contain {tenant}');

        $this->postWebhook(self::signFor('worker-a', WebhookBodies::qrPayment()), uri: '/pey-laravel-test/no-tenant');
    }

    public function testAControllerOutsideTheMiddlewareGetsNoTenant(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Put the route behind the VerifyPeyTenantWebhook middleware.');

        VerifyPeyTenantWebhook::tenant(Request::create('/', 'POST'));
    }

    /**
     * @return iterable<string, array{int, VerificationFailure}>
     */
    public static function provideStaleTimestamps(): iterable
    {
        yield 'stale' => [-301, VerificationFailure::TimestampTooOld];
        yield 'future' => [301, VerificationFailure::TimestampTooNew];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHeaderNames(): iterable
    {
        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $header) {
            yield $header => [$header];
        }
    }

    /**
     * @param \Illuminate\Routing\Router $router
     */
    protected function defineRoutes($router): void
    {
        $echo = static function (Request $request): array {
            $webhook = VerifyPeyWebhook::verifiedWebhook($request);

            return ['tenant' => VerifyPeyTenantWebhook::tenant($request), 'id' => $webhook->id, 'type' => $webhook->event->type()];
        };

        $router->post(\sprintf(self::URI, '{tenant}'), $echo)->middleware(VerifyPeyTenantWebhook::class);
        $router->post('/pey-laravel-test/bound/{tenant}', $echo)->middleware([SubstituteBindings::class, VerifyPeyTenantWebhook::class]);
        $router->post('/pey-laravel-test/no-tenant', $echo)->middleware(VerifyPeyTenantWebhook::class);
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
        return $this->postWebhook($signed, uri: \sprintf(self::URI, $tenant));
    }

    /**
     * @param TestResponse<Response> $response
     */
    private function assertRejected(TestResponse $response, string $tenant, VerificationFailure $failure): void
    {
        $response->assertStatus(Response::HTTP_BAD_REQUEST)->assertExactJson(['error' => 'invalid_webhook']);

        self::assertSame([[
            'level' => 'warning',
            'message' => 'Pey webhook rejected: {reason}.',
            'context' => ['tenant' => $tenant, 'reason' => $failure->value],
        ]], $this->logger->records);
    }

    private function middleware(): VerifyPeyTenantWebhook
    {
        return $this->application()->make(VerifyPeyTenantWebhook::class);
    }

    /**
     * A request on the tenant's URL whose input throws if anything reads it.
     *
     * @param array<string, string> $headers
     */
    private static function trapRequest(string $tenant, array $headers, string $body): InputTrapRequest
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = InputTrapRequest::create(\sprintf(self::URI, $tenant), 'POST', [], [], [], $server, $body);
        $route = (new Route('POST', \sprintf(self::URI, '{tenant}'), static fn(): null => null))->bind($request);
        $request->setRouteResolver(static fn(): Route => $route);

        return $request;
    }

    private function application(): Application
    {
        $app = $this->app;
        self::assertNotNull($app);

        return $app;
    }
}
