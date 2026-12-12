<?php

declare(strict_types=1);

namespace ClickAmbassador;

/**
 * The HTTP answer behind a result.
 */
final class Response
{
    /**
     * @param array<string, string> $headers names in lower case
     * @param mixed $body the parsed JSON (an array), or the text when the answer is not JSON (CSV)
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly mixed $body,
    ) {}

    /** The request id header when the API sends one; otherwise the edge's ray id. */
    public function requestId(): ?string
    {
        return $this->headers['x-request-id'] ?? $this->headers['request-id'] ?? $this->headers['cf-ray'] ?? null;
    }

    /** True when the call was a dry run: validated and answered, nothing changed. */
    public function isDryRun(): bool
    {
        return ($this->headers['x-dry-run'] ?? '') === 'true';
    }

    /** True when the API replayed the stored result of an earlier call with the same Idempotency-Key. */
    public function isIdempotencyReplayed(): bool
    {
        return ($this->headers['idempotency-replayed'] ?? '') === 'true';
    }
}
