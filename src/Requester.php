<?php

declare(strict_types=1);

namespace ClickAmbassador;

/**
 * What the generated resources need from the client: run one operation by id.
 */
interface Requester
{
    /**
     * @param array<string, mixed> $params path, query and body parameters in one array, by their API names
     * @param array<string, mixed> $options
     */
    public function request(string $operationId, array $params = [], array $options = []): mixed;
}
