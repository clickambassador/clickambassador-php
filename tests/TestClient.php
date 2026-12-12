<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

use ClickAmbassador\Client;

/**
 * A client that records its waits between retries and does not actually wait.
 */
final class TestClient extends Client
{
    /** @var list<float> */
    public array $slept = [];

    public static function with(FakeHttpClient $http, int $maxRetries = 2): self
    {
        return new self(apiKey: 'ca_org_test', baseUrl: 'https://clickambassador.com', maxRetries: $maxRetries, httpClient: $http);
    }

    protected function sleep(float $seconds): void
    {
        $this->slept[] = $seconds;
    }
}
