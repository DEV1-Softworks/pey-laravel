<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tenancy;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * The Pey log channel, with the tenant added to every record's context, so a
 * failure can be traced to the tenant whose key was used. A decorator rather
 * than Laravel's withContext(), which would change the shared channel for
 * every later record.
 *
 * @internal
 */
final class TenantLogger extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $tenant,
    ) {}

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->logger->log($level, $message, ['tenant' => $this->tenant] + $context);
    }
}
