<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

use ClickAmbassador\Client;
use ClickAmbassador\Exception\UnauthorizedException;
use PHPUnit\Framework\TestCase;

/**
 * Runs examples/public.php against the live API: public reads only, no token. Skipped when offline.
 */
final class LiveTest extends TestCase
{
    protected function setUp(): void
    {
        $socket = @fsockopen('ssl://clickambassador.com', 443, $errno, $error, 5.0);
        if ($socket === false) {
            self::markTestSkipped('offline');
        }
        fclose($socket);
    }

    public function testThePublicExampleRuns(): void
    {
        $command = 'env -u CLICKAMBASSADOR_API_KEY -u CLICKAMBASSADOR_BASE_URL ' . escapeshellarg(\PHP_BINARY) . ' '
            . escapeshellarg(__DIR__ . '/../examples/public.php') . ' 2>&1';
        exec($command, $output, $exit);
        $text = implode("\n", $output);

        self::assertSame(0, $exit, $text);
        self::assertStringContainsString('Creator categories:', $text);
        self::assertStringContainsString('Creator levels:', $text);
    }

    public function testAMissingTokenIsAnUnauthorizedException(): void
    {
        $client = new Client(apiKey: null, baseUrl: Client::DEFAULT_BASE_URL);
        try {
            $client->me->get(['apiKey' => null]);
            self::fail('Expected an UnauthorizedException');
        } catch (UnauthorizedException $e) {
            self::assertSame(401, $e->status);
        }
    }
}
