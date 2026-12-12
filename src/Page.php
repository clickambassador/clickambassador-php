<?php

declare(strict_types=1);

namespace ClickAmbassador;

/**
 * One page of a list. Iterating it gives its own items; autoPagingIterator() walks every following page too.
 *
 * @template T
 *
 * @extends Envelope<list<T>>
 *
 * @implements \IteratorAggregate<int, T>
 */
final class Page extends Envelope implements \IteratorAggregate, \Countable
{
    /**
     * @param list<T> $data
     * @param array<string, mixed> $params
     * @param array<string, mixed> $options
     */
    public function __construct(
        array $data,
        Response $response,
        private readonly Client $client,
        private readonly string $operationId,
        private readonly array $params,
        private readonly array $options,
    ) {
        parent::__construct($data, $response);
    }

    /**
     * `{limit, offset, total}`, `{limit, offset, hasMore}`, `{page, pageSize, hasMore}` or, for disputes.list,
     * only `{limit, offset}`.
     *
     * @return array<string, mixed>
     */
    public function pagination(): array
    {
        $pagination = $this->toArray()['pagination'] ?? [];

        return \is_array($pagination) ? $pagination : [];
    }

    /** Total number of items when the API counts them, else null. */
    public function total(): ?int
    {
        $total = $this->pagination()['total'] ?? null;

        return \is_int($total) ? $total : null;
    }

    public function count(): int
    {
        return \count($this->data);
    }

    /**
     * @return \ArrayIterator<int, T>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->data);
    }

    public function hasNextPage(): bool
    {
        return $this->nextPageParams() !== null;
    }

    /**
     * The following page, or null after the last one.
     *
     * @return self<T>|null
     */
    public function nextPage(): ?self
    {
        $step = $this->nextPageParams();
        if ($step === null) {
            return null;
        }
        $next = $this->client->request($this->operationId, $step + $this->params, $this->options);

        return $next instanceof self ? $next : null;
    }

    /**
     * Every item from this page to the last, fetching pages as needed.
     *
     * @return \Generator<int, T>
     */
    public function autoPagingIterator(): \Generator
    {
        for ($page = $this; $page !== null; $page = $page->nextPage()) {
            foreach ($page->data as $item) {
                yield $item;
            }
        }
    }

    /**
     * @return array<string, int>|null
     */
    private function nextPageParams(): ?array
    {
        $p = $this->pagination();
        if ($this->data === []) {
            return null;
        }
        if (isset($p['page'])) {
            return ($p['hasMore'] ?? false) === true ? ['page' => (int) $p['page'] + 1] : null;
        }
        if (!isset($p['offset'])) {
            return null;
        }
        $following = (int) $p['offset'] + \count($this->data);
        $more = match (true) {
            \array_key_exists('hasMore', $p) => $p['hasMore'] === true,
            isset($p['total']) => $following < (int) $p['total'],
            // No count at all (disputes.list): a full page may have a successor.
            default => \count($this->data) >= (int) ($p['limit'] ?? \PHP_INT_MAX),
        };

        return $more ? ['offset' => $following] : null;
    }
}
