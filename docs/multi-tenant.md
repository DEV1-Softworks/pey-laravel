---
title: Multi-tenant
description: Connect many Pey accounts to one Laravel application, each with its own API key and webhook secrets resolved at runtime, without a platform key.
---

# Multi-tenant

Some applications act for many Pey accounts. In a marketplace or a platform for independent workers, each tenant connects their own Pey account, so every charge uses that tenant's API key and the money lands in that tenant's account. The application needs no Pey key of its own.

This works alongside the single-account setup. An application that never binds a tenant resolver behaves exactly as before.

## What each tenant brings

A tenant is an opaque string your application chooses, such as a worker's public id. For each tenant, your application stores:
- its Pey **API key**;
- its **webhook secrets**: the current one, plus the previous one while you rotate it.

Every tenant shares everything else, read from [the configuration](configuration.md):

| Shared by every tenant | Settings |
|---|---|
| Base URL, timeouts and GET retries | `PEY_BASE_URL`, `PEY_CONNECT_TIMEOUT`, `PEY_TIMEOUT`, `PEY_MAX_RETRIES` |
| CLABE allowlist | `PEY_ALLOWED_CLABES` |
| Webhook tolerance and dedup store | `PEY_WEBHOOK_TOLERANCE`, `PEY_WEBHOOK_DEDUP_STORE`, `PEY_WEBHOOK_DEDUP_TTL` |
| Idempotency store | `PEY_IDEMPOTENCY_STORE` |
| Log channel | `PEY_LOG_CHANNEL` |

`PEY_API_KEY` and `PEY_WEBHOOK_SECRET` are never used for a tenant. Set them only if the application also has an account of its own.

The CLABE allowlist applies to every tenant's client. With an empty `PEY_ALLOWED_CLABES`, no tenant can register a bank account through the API. Tenants then register their accounts in the Pey portal.

## Bind a resolver

Implement `TenantCredentialsResolver`. It returns a tenant's credentials, or `null` for a tenant you don't know:

```php
namespace App\Pey;

use App\Models\PeyAccount;
use Dev1\Pey\Laravel\Tenancy\TenantCredentials;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Dev1\Pey\Security\Secret;

final class PeyAccountResolver implements TenantCredentialsResolver
{
    public function resolve(string $tenant): ?TenantCredentials
    {
        // On the webhook route the tenant comes from the URL: untrusted input.
        $account = PeyAccount::query()->where('public_id', $tenant)->first();

        if ($account === null) {
            return null;
        }

        // `encrypted` casts. The previous secret is set only during a rotation.
        $secrets = array_filter([$account->webhook_secret, $account->previous_webhook_secret]);

        return new TenantCredentials(
            new Secret($account->api_key),
            array_map(static fn (string $secret): Secret => new Secret($secret), array_values($secrets)),
        );
    }
}
```

Bind it in a service provider's `register()` method:

```php
namespace App\Providers;

use App\Pey\PeyAccountResolver;
use Dev1\Pey\Laravel\Tenancy\TenantCredentialsResolver;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TenantCredentialsResolver::class, PeyAccountResolver::class);
    }
}
```

The package calls the resolver on every `Pey::forTenant()`, `Pey::idempotentFor()` and tenant webhook, and keeps nothing it returns. In long-running workers (Octane, queues), no tenant's client or secret outlives the call that used it. Keep the lookup cheap, for example a single query on an indexed column.

Store the credentials encrypted, and wrap each one in a `Secret` as soon as you read it. `TenantCredentials` holds only `Secret` objects, so dumps, logs and exceptions never show them, and serializing it throws.

### Choosing the tenant id

The tenant id appears in the webhook URL and in log records, and an unknown tenant answers `404`. Use a random public id, such as a ULID. Don't use a sequential id, which anyone can enumerate, or anything personal, such as an email address.

## Call Pey for a tenant

`Pey::forTenant()` returns a client that uses the tenant's API key:

```php
namespace App\Actions;

use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Laravel\Facades\Pey;

final class ShowPayment
{
    public function __invoke(string $tenant, string $transactionId): Transaction
    {
        return Pey::forTenant($tenant)->transactions()->get($transactionId);
    }
}
```

Create charges through `Pey::idempotentFor()`, the SDK's `IdempotentRequests` on the tenant's client (see [Idempotency](idempotency.md)):

```php
namespace App\Actions;

use App\Models\Order;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Laravel\Facades\Pey;

final class ChargeOrder
{
    public function byQr(Order $order): string
    {
        $pey = Pey::idempotentFor($order->worker->pey_tenant);

        return $pey->createQr("order-{$order->id}:qr", new CreateQrRequest($order->total, concept: "Order {$order->id}"))->qrString;
    }
}
```

- **Idempotency records are kept per tenant.** The same key used by two tenants creates two separate records, both in `PEY_IDEMPOTENCY_STORE`. The `IdempotentRequests` you inject from the container belongs to the application's own account. Use `Pey::idempotentFor()` for tenants, including to `release()` a key.
- **Each call builds a new client.** For a batch of calls to one tenant, keep the client in a variable.
- **Injection:** `Dev1\Pey\Laravel\Tenancy\PeyTenants` offers the same methods for constructor injection: `client($tenant)` and `idempotentRequests($tenant)`.

| When | Exception |
|---|---|
| No resolver is bound | `ConfigurationException`, naming `TenantCredentialsResolver` |
| The resolver returns `null` | `ConfigurationException`, without naming the tenant |
| The tenant's key, or a shared setting, is invalid | `ConfigurationException`, never echoing the value |
| The tenant is an empty string | `InvalidArgumentException` |

## Webhooks

Register the tenant route next to, or instead of, `Route::peyWebhooks()`:

```php
use Illuminate\Support\Facades\Route;

Route::peyTenantWebhooks();                              // POST /webhooks/pey/{tenant}, named pey.tenant-webhooks
Route::peyTenantWebhooks('/hooks/workers/{tenant}/pey'); // or any URI with a {tenant} segment
```

Each tenant sets its own URL, such as `https://app.example/webhooks/pey/01JD8X5Q7R2M4N6P8S0T2V4W6Y`, in the Pey portal. Your application then stores the `whsec_…` secret that Pey shows. Like the single-account route, this one excludes itself from CSRF verification and returns the `Route` for chaining.

The `VerifyPeyTenantWebhook` middleware reads the tenant from the URL as it was written, before any route binding. It then verifies the webhook with **that tenant's** secrets:

| Request | Answer | Logged |
|---|---|---|
| Unknown tenant | `404 {"error":"unknown_tenant"}` | nothing |
| Known tenant without a webhook secret | `404 {"error":"unknown_tenant"}` | `warning`, reason `no_webhook_secret` |
| Wrong signature (including another tenant's or the global secret), stale timestamp, missing header | `400 {"error":"invalid_webhook"}` | `warning`, with the reason |
| A new, valid webhook | `200 {"status":"received"}`, after dispatching its events | |
| The same `webhook-id` again, for the same tenant | `200 {"status":"duplicate"}`; nothing is dispatched | |

- **Logging:** log records name the tenant (context key `tenant`), never its secrets, the body or the headers. A resolver that throws, for example while the database is down, causes a `500`, so Pey retries.
- **Duplicates:** they are tracked per tenant, in the same dedup store. One tenant can never make another tenant's webhook, or the global route's, look like a duplicate.
- **Rotation:** the tenant's previous secret keeps working while you rotate. Return it after the current one, and remove it once Pey signs with the new secret.

### Events

Tenant webhooks dispatch the same [events](webhooks.md#events). Each event also has a `$tenant` property: the tenant on this route, and `null` on `Route::peyWebhooks()`. Confirm each payment with **that tenant's** client, and look up the order within that tenant:

```php
namespace App\Listeners;

use App\Models\Order;
use Dev1\Pey\Enum\PayableType;
use Dev1\Pey\Laravel\Events\CodiQrPaymentReceived;
use Dev1\Pey\Laravel\Facades\Pey;
use Dev1\Pey\Money\Amount;
use Illuminate\Contracts\Queue\ShouldQueue;

final class FulfilPaidQr implements ShouldQueue
{
    public function handle(CodiQrPaymentReceived $received): void
    {
        if ($received->tenant === null) {
            return;   // the application's own account, on Route::peyWebhooks()
        }

        $order = Order::query()
            ->whereRelation('worker', 'pey_tenant', $received->tenant)
            ->where('codi_qr_id', $received->event->codiQrId)
            ->firstOrFail();
        $transaction = Pey::forTenant($received->tenant)->transactions()->get($received->event->transactionId);

        $paid = $transaction->isPaid()
            && $transaction->payableType === PayableType::CodiQr
            && $transaction->payableId === $order->codi_qr_id
            && $transaction->amountBreakdown?->base->equals(Amount::fromString($order->total)) === true;

        if ($paid) {
            $order->fulfilOnce($transaction->id);
        }
    }
}
```

The tenant id travels with the event into the queue. Secrets never do.

## Testing

`Pey::fake()` also fakes every tenant: each tenant gets its own `FakePeyClient`, with its own calls and transactions. `Pey::tenantFake($tenant)` returns a tenant's fake, to simulate its payments, and `postPeyWebhook()` takes a `tenant:`:

```php
namespace Tests\Feature;

use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Laravel\Events\CodiQrPaymentReceived;
use Dev1\Pey\Laravel\Facades\Pey;
use Dev1\Pey\Laravel\Testing\InteractsWithPey;
use Tests\TestCase;

final class WorkerPaymentTest extends TestCase
{
    use InteractsWithPey;

    public function test_a_workers_payment_reaches_the_workers_listeners(): void
    {
        $this->fakePey();
        $qr = Pey::forTenant('worker-42')->codi()->createQr(new CreateQrRequest('150.00'));
        $payment = Pey::tenantFake('worker-42')->simulateQrPayment($qr->id);

        $this->postPeyWebhook($payment, tenant: 'worker-42')->assertOk();

        $this->assertPeyWebhookDispatched(
            CodiQrPaymentReceived::class,
            fn (CodiQrPaymentReceived $received): bool => $received->tenant === 'worker-42',
        );
        $this->assertSame([], Pey::tenantFake('worker-7')->recordedCalls());
    }
}
```

- **Your resolver runs as in production.** Seed the tenant with obviously fake credentials: a key such as `pey_test_not_a_real_value`, and a webhook secret built with `'whsec_' . base64_encode(random_bytes(32))`. `postPeyWebhook()` signs with the tenant's first secret, and throws a `LogicException` for an unknown tenant or one without a secret.
- **Isolation:** one tenant's fake cannot read another tenant's transactions, just as Pey refuses another account's key. Tenant fakes use random ids that no other fake generates, so an id from one tenant is never found through another tenant's client. Read ids from the results (`$qr->id`), never hard-code them. The global fake keeps ids numbered from 1.
- **Order:** call `Pey::fake()` first. `Pey::tenantFake()` throws a `LogicException` before it, and every later `Pey::fake()` gives each tenant a new, empty fake.

See [Testing](testing.md) for the rest of the helpers.

## Checking the setup

- **`php artisan about`** shows `Tenant resolver: bound` or `not bound`.
- **`php artisan pey:check`** resolves the bound resolver without asking it for any tenant.
  - Without `PEY_API_KEY`, it reports the application's own client as "not configured" and skips the API call. The check still passes.
  - Without `PEY_WEBHOOK_SECRET`, it still checks the dedup store, because tenant webhooks use it.
- **Boot warning:** once a resolver is bound, the package warns at boot about a dedup store that cannot recognize a repeat, as it does when `PEY_WEBHOOK_SECRET` is set (see [Webhooks](webhooks.md#duplicates)).

## Upgrading from 0.1.0

The only change to existing code is that every event gains a last, nullable `$tenant` property, which is `null` on `Route::peyWebhooks()`. Events that 0.1.0 put on the queue are still read after the upgrade, with a `null` tenant.
