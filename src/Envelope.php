<?php

declare(strict_types=1);

namespace ClickAmbassador;

/**
 * A result whose body has more than `data` (totals, counters). Read the other fields with get().
 *
 * @template T
 */
class Envelope
{
    /**
     * @param T $data
     */
    public function __construct(
        public readonly mixed $data,
        public readonly Response $response,
    ) {}

    /** A top-level field of the body by its API name ("unreadCount"), as parsed JSON. */
    public function get(string $key): mixed
    {
        return $this->toArray()[$key] ?? null;
    }

    /**
     * The whole parsed body.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return \is_array($this->response->body) ? $this->response->body : [];
    }
}
