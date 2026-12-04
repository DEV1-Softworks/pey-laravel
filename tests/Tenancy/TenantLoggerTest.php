<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Tenancy;

use Dev1\Pey\Laravel\Tenancy\TenantLogger;
use Dev1\Pey\Laravel\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantLogger::class)]
final class TenantLoggerTest extends TestCase
{
    public function testItAddsTheTenantToEveryRecord(): void
    {
        $records = new RecordingLogger();
        $logger = new TenantLogger($records, 'worker-a');

        $logger->warning('Pey request failed: {reason}.', ['reason' => 'timeout']);
        $logger->debug('Pey request sent.');

        self::assertSame([
            ['level' => 'warning', 'message' => 'Pey request failed: {reason}.', 'context' => ['tenant' => 'worker-a', 'reason' => 'timeout']],
            ['level' => 'debug', 'message' => 'Pey request sent.', 'context' => ['tenant' => 'worker-a']],
        ], $records->records);
    }

    public function testTheTenantCannotBeOverriddenByTheContext(): void
    {
        $records = new RecordingLogger();

        (new TenantLogger($records, 'worker-a'))->error('Failed.', ['tenant' => 'worker-b']);

        self::assertSame('worker-a', $records->records[0]['context']['tenant'] ?? null);
    }
}
