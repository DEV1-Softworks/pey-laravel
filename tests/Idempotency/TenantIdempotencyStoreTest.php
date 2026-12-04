<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Idempotency;

use Dev1\Pey\Idempotency\IdempotencyStore;
use Dev1\Pey\Laravel\Clock\LaravelClock;
use Dev1\Pey\Laravel\Idempotency\CacheIdempotencyStore;
use Dev1\Pey\Laravel\Idempotency\TenantIdempotencyStore;
use Dev1\Pey\Laravel\PeyServiceProvider;
use Dev1\Pey\Laravel\Support\CoreFactory;
use Dev1\Pey\Laravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(TenantIdempotencyStore::class)]
#[UsesClass(CacheIdempotencyStore::class)]
#[UsesClass(CoreFactory::class)]
#[UsesClass(PeyServiceProvider::class)]
#[UsesClass(LaravelClock::class)]
final class TenantIdempotencyStoreTest extends TestCase
{
    /**
     * The longest key the SDK builds: its prefix, the longest operation and a
     * SHA-256.
     */
    private const LONGEST_SDK_KEY = 'pey:idempotency:payment-link.create:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testEveryCallReachesTheStoreUnderTheTenantsKey(): void
    {
        $inner = self::recordingStore();
        $store = new TenantIdempotencyStore($inner, 'worker-a');
        $expected = 'pey:tenant:' . hash('sha256', '8:worker-a' . 'order-1');

        self::assertTrue($store->acquire('order-1', 'record', 60));
        $store->remember('order-1', 'completed', 120);
        self::assertSame('completed', $store->recall('order-1'));
        $store->release('order-1');

        self::assertSame([
            ['acquire', $expected, 'record', 60],
            ['remember', $expected, 'completed', 120],
            ['recall', $expected],
            ['release', $expected],
        ], $inner->calls);
    }

    public function testTheKeyFitsTheStoreContract(): void
    {
        $inner = self::recordingStore();

        (new TenantIdempotencyStore($inner, str_repeat('t', 1000)))->recall(self::LONGEST_SDK_KEY);

        $key = $inner->calls[0][1] ?? null;
        self::assertIsString($key);
        self::assertSame(75, \strlen($key));
        self::assertMatchesRegularExpression('/^pey:tenant:[0-9a-f]{64}$/D', $key);
    }

    public function testNoTenantAndKeyCanBeChosenToCollideWithAnotherPair(): void
    {
        $inner = self::recordingStore();

        (new TenantIdempotencyStore($inner, 'a'))->recall('bc');
        (new TenantIdempotencyStore($inner, 'ab'))->recall('c');
        (new TenantIdempotencyStore($inner, 'b'))->recall('bc');

        $keys = array_column($inner->calls, 1);
        self::assertCount(3, array_unique($keys));
        self::assertNotContains('bc', $keys);
    }

    public function testTenantsNeverShareARecordOnTheCacheStore(): void
    {
        $cache = $this->cacheStore();
        $a = new TenantIdempotencyStore($cache, 'worker-a');
        $b = new TenantIdempotencyStore($cache, 'worker-b');

        self::assertTrue($a->acquire(self::LONGEST_SDK_KEY, 'a', 60));
        self::assertFalse($a->acquire(self::LONGEST_SDK_KEY, 'a again', 60));
        self::assertTrue($b->acquire(self::LONGEST_SDK_KEY, 'b', 60));
        self::assertTrue($cache->acquire(self::LONGEST_SDK_KEY, 'global', 60));

        $b->release(self::LONGEST_SDK_KEY);

        self::assertSame('a', $a->recall(self::LONGEST_SDK_KEY));
        self::assertNull($b->recall(self::LONGEST_SDK_KEY));
        self::assertSame('global', $cache->recall(self::LONGEST_SDK_KEY));
    }

    private function cacheStore(): IdempotencyStore
    {
        $app = $this->app;
        self::assertNotNull($app);

        return $app->make(IdempotencyStore::class);
    }

    /**
     * @return IdempotencyStore&object{calls: list<list<int|string>>}
     */
    private static function recordingStore(): IdempotencyStore
    {
        return new class implements IdempotencyStore {
            /**
             * @var list<list<int|string>>
             */
            public array $calls = [];

            /**
             * @var array<string, string>
             */
            private array $records = [];

            public function acquire(string $key, string $record, int $ttlSeconds): bool
            {
                $this->calls[] = ['acquire', $key, $record, $ttlSeconds];
                $this->records[$key] = $record;

                return true;
            }

            public function remember(string $key, string $record, int $ttlSeconds): void
            {
                $this->calls[] = ['remember', $key, $record, $ttlSeconds];
                $this->records[$key] = $record;
            }

            public function release(string $key): void
            {
                $this->calls[] = ['release', $key];
                unset($this->records[$key]);
            }

            public function recall(string $key): ?string
            {
                $this->calls[] = ['recall', $key];

                return $this->records[$key] ?? null;
            }
        };
    }
}
