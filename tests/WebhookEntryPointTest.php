<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Only the SDK parses webhook bodies, and only after verifying them. The
 * package reads nothing from a request but its raw body, its headers, the
 * attributes the middleware sets and, for the tenant route, the `{tenant}`
 * segment of the URL.
 */
#[CoversNothing]
final class WebhookEntryPointTest extends PHPUnitTestCase
{
    /**
     * `route` is there for `VerifyPeyTenantWebhook` only, which reads the
     * tenant from the URL before verifying; the body stays unread until then.
     * The second test keeps it to that one parameter.
     */
    private const ALLOWED = ['getContent', 'headers->all', 'attributes->get', 'attributes->set', 'route'];

    public function testThePackageReadsOnlyTheRawBodyAndTheHeadersOfARequest(): void
    {
        $uses = [];
        foreach (self::sources() as $file => $source) {
            preg_match_all('/\$request->(\w+)(?:->(\w+))?/', $source, $matches, \PREG_SET_ORDER);

            foreach ($matches as $match) {
                $use = isset($match[2]) ? $match[1] . '->' . $match[2] : $match[1];
                self::assertContains($use, self::ALLOWED, \sprintf('%s reads $request->%s.', $file, $use));
                $uses[$use] = true;
            }
        }

        self::assertArrayHasKey('getContent', $uses);
    }

    public function testTheRouteIsReadForTheTenantParameterOnly(): void
    {
        $readers = [];
        foreach (self::sources() as $file => $source) {
            if (preg_match('/\$request->route\(/', $source) === 1) {
                $readers[] = basename($file);
                self::assertSame(1, preg_match_all('/\$request->route\(\)/', $source), $file);
                self::assertSame(1, preg_match_all('/->originalParameter\(self::PARAMETER\)/', $source), $file);
                self::assertSame(0, preg_match('/->(?:parameter|parameters|parametersWithoutNulls|originalParameters)\(/', $source), $file);
            }
        }

        self::assertSame(['VerifyPeyTenantWebhook.php'], $readers);
    }

    public function testThePackageNeverDecodesJson(): void
    {
        foreach (self::sources() as $file => $source) {
            self::assertStringNotContainsString('json_decode', $source, $file);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function sources(): array
    {
        $sources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() === 'php') {
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                $sources[$file->getPathname()] = $source;
            }
        }

        self::assertNotSame([], $sources);

        return $sources;
    }
}
