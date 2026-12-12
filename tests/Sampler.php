<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

/**
 * Builds an example value for a schema of the OpenAPI document: the offline fixture for every operation.
 */
final class Sampler
{
    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    /**
     * @return array<string, mixed>
     */
    public static function spec(): array
    {
        return self::$spec ??= json_decode((string) file_get_contents(__DIR__ . '/../openapi/openapi.json'), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>|null $schema
     */
    public static function sample(?array $schema): mixed
    {
        if ($schema === null || $schema === []) {
            return null;
        }
        if (isset($schema['$ref'])) {
            return self::sample(self::spec()['components']['schemas'][basename($schema['$ref'])]);
        }
        foreach ($schema['anyOf'] ?? $schema['oneOf'] ?? [] as $variant) {
            if (($variant['type'] ?? null) !== 'null') {
                return self::sample($variant);
            }
        }
        if (\array_key_exists('const', $schema)) {
            return $schema['const'];
        }
        if (isset($schema['enum'])) {
            return $schema['enum'][0];
        }
        $type = array_values(array_diff((array) ($schema['type'] ?? []), ['null']))[0] ?? null;

        return match ($type) {
            'object' => array_map(self::sample(...), $schema['properties'] ?? []),
            'array' => [self::sample($schema['items'] ?? null)],
            'string' => match ($schema['format'] ?? null) {
                'uuid' => '00000000-0000-4000-8000-000000000000',
                'date-time' => '2026-01-01T00:00:00.000Z',
                'date' => '2026-01-01',
                'uri' => 'https://example.com/x',
                'email' => 'someone@example.com',
                default => 'text',
            },
            'integer' => max(1, (int) ($schema['minimum'] ?? 1)),
            'number' => 1.5,
            'boolean' => true,
            default => null,
        };
    }
}
