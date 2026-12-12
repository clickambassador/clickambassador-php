<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * 429: too many requests this minute.
 */
final class RateLimitedException extends ApiException
{
    /** Seconds the API asked to wait, when it said. */
    public function retryAfter(): ?float
    {
        return \ClickAmbassador\Client::retryAfter($this->headers);
    }
}
