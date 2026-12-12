<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

use ClickAmbassador\Envelope;
use ClickAmbassador\Generated\Operations;
use ClickAmbassador\Generated\Spec;
use ClickAmbassador\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every operation of the vendored OpenAPI document, called through its generated method against an answer
 * built from its own response schema.
 */
final class GeneratedTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function operations(): iterable
    {
        foreach (Sampler::spec()['paths'] as $path => $item) {
            foreach ($item as $verb => $op) {
                if (\is_array($op) && isset($op['operationId'])) {
                    yield $op['operationId'] => [strtoupper($verb), $path, $op];
                }
            }
        }
    }

    public function testTheTableCoversEveryOperationOfTheDocument(): void
    {
        self::assertEqualsCanonicalizing(array_keys([...self::operations()]), array_keys(Operations::ALL));
        self::assertSame(Sampler::spec()['info']['version'], Spec::API_VERSION);
    }

    /**
     * @param array<string, mixed> $op
     */
    #[DataProvider('operations')]
    public function testOperationSendsTheDocumentedRequestAndUnderstandsTheAnswer(string $verb, string $path, array $op): void
    {
        $id = $op['operationId'];
        preg_match_all('/\{(\w+)\}/', $path, $matches);
        $pathArguments = array_fill(0, \count($matches[1]), 'x-1');

        $params = [];
        foreach ($op['parameters'] ?? [] as $parameter) {
            if (($parameter['in'] ?? null) === 'query' && ($parameter['required'] ?? false)) {
                $params[$parameter['name']] = Sampler::sample($parameter['schema']);
            }
        }
        $bodySchema = $op['requestBody']['content']['application/json']['schema'] ?? null;
        $variant = $bodySchema['oneOf'][0] ?? $bodySchema;
        $requiredBody = $variant === null ? [] : array_intersect_key(Sampler::sample($variant), array_flip($variant['required'] ?? []));
        $params += $requiredBody;

        $status = 0;
        $answer = null;
        foreach ($op['responses'] as $code => $response) {
            if (str_starts_with((string) $code, '2')) {
                $status = (int) $code;
                $answer = Sampler::sample($response['content']['application/json']['schema']);
                break;
            }
        }
        $http = new FakeHttpClient([$status, $answer]);
        $client = TestClient::with($http);

        // $client->campaigns->program->importPartners(...): namespaces are properties, the verb is the method.
        $segments = array_map(static fn (string $s): string => lcfirst(str_replace('_', '', ucwords($s, '_'))), explode('.', $id));
        $method = array_pop($segments);
        $resource = $client;
        foreach ($segments as $segment) {
            $resource = $resource->{$segment};
        }
        $reflection = new \ReflectionMethod($resource, $method);
        $takesParams = \in_array('params', array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $reflection->getParameters()), true);
        self::assertTrue($takesParams || $params === [], "$id has parameters but its method takes none");
        $result = $resource->{$method}(...[...$pathArguments, ...($takesParams ? [$params] : [])]);

        $sent = $http->requests[0];
        self::assertSame($verb, $sent->getMethod());
        self::assertSame(preg_replace('/\{\w+\}/', 'x-1', $path), $sent->getUri()->getPath());
        self::assertEquals($requiredBody, json_decode((string) $sent->getBody() ?: '{}', true));
        self::assertSame($op['x-ca-flags']['mutates'], $sent->hasHeader('Idempotency-Key'));

        [$kind, $type] = Operations::ALL[$id]['returns'];
        match (true) {
            $kind === 'page' => self::assertInstanceOf(Page::class, $result),
            $kind === 'envelope' => self::assertInstanceOf(Envelope::class, $result),
            \is_string($type) => self::assertInstanceOf($type, $result),
            \is_array($type) => self::assertContainsOnlyInstancesOf($type[1], $result),
            default => self::assertSame($answer['data'], $result),
        };
    }
}
