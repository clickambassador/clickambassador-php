<?php

declare(strict_types=1);

namespace ClickAmbassador;

use ClickAmbassador\Exception\ApiException;
use ClickAmbassador\Exception\ConnectionException;
use ClickAmbassador\Exception\TimeoutException;
use ClickAmbassador\Generated\Operations;
use ClickAmbassador\Generated\Resources;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The API client. One instance acts as whoever its token is: an organization token (`ca_org_...`) for the
 * business operations, a personal creator token (`ca_cre_...`) for the creator operations, or no token at all
 * for the public marketplace reads under `$client->public`.
 *
 *     $client = new Client();                       // token from CLICKAMBASSADOR_API_KEY
 *     foreach ($client->campaigns->list(['status' => 'active'])->autoPagingIterator() as $campaign) { ... }
 *
 * @phpstan-type RequestOptions array{
 *     idempotencyKey?: string,
 *     dryRun?: bool,
 *     apiKey?: string|null,
 *     timeout?: float|int,
 *     maxRetries?: int,
 *     headers?: array<string, string>,
 *     accept?: string
 * }
 */
class Client extends Resources
{
    public const DEFAULT_BASE_URL = 'https://clickambassador.com';

    private const RETRY_STATUSES = [429, 500, 502, 503, 504];
    private const MAX_RETRY_DELAY = 8.0;
    private const MAX_RETRY_AFTER = 60.0;
    private const OPTION_KEYS = ['idempotencyKey', 'dryRun', 'apiKey', 'timeout', 'maxRetries', 'headers', 'accept'];

    private readonly ?string $apiKey;
    private readonly string $baseUrl;
    private readonly ClientInterface $httpClient;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;

    /**
     * @param string|null $apiKey the token; defaults to the environment variable CLICKAMBASSADOR_API_KEY. Not needed for public operations
     * @param string|null $baseUrl defaults to CLICKAMBASSADOR_BASE_URL, then https://clickambassador.com
     * @param float $timeout seconds, for connecting and for the whole answer (applied when the HTTP client is Guzzle)
     * @param int $maxRetries how many times a safe request is sent again after a 429, a 5xx or a network failure
     * @param ClientInterface|null $httpClient any PSR-18 client; Guzzle by default
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        private readonly float $timeout = 30.0,
        private readonly int $maxRetries = 2,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->apiKey = $apiKey ?? self::env('CLICKAMBASSADOR_API_KEY');
        $this->baseUrl = rtrim($baseUrl ?? self::env('CLICKAMBASSADOR_BASE_URL') ?? self::DEFAULT_BASE_URL, '/');
        $this->httpClient = $httpClient ?? new \GuzzleHttp\Client();
        $this->requestFactory = $requestFactory ?? new HttpFactory();
        $this->streamFactory = $streamFactory ?? new HttpFactory();
        parent::__construct();
    }

    /**
     * Runs any operation by its id ("campaigns.create") and returns what the resource method would: the `data`
     * as a model (or a list of them), a Page for paginated lists, an Envelope when the body has more fields.
     *
     * @param array<string, mixed> $params path, query and body parameters in one array, by their API names
     * @param RequestOptions $options
     */
    public function request(string $operationId, array $params = [], array $options = []): mixed
    {
        $response = $this->rawRequest($operationId, $params, $options);
        $body = $response->body;
        if (!\is_array($body) || !\array_key_exists('data', $body)) {
            return $body;
        }
        [$kind, $type] = Operations::ALL[$operationId]['returns'];
        $data = self::cast($type, $body['data']);

        return match ($kind) {
            'page' => new Page(\is_array($data) ? array_values($data) : [], $response, $this, $operationId, $params, $options),
            'envelope' => new Envelope($data, $response),
            default => $data,
        };
    }

    /**
     * Like request(), but returns the Response (status, headers, parsed body) without building models.
     *
     * @param array<string, mixed> $params
     * @param RequestOptions $options
     */
    public function rawRequest(string $operationId, array $params = [], array $options = []): Response
    {
        $op = Operations::ALL[$operationId]
            ?? throw new \InvalidArgumentException("Unknown operation \"$operationId\"; see " . Operations::class . '::ALL');
        if ($unknown = array_diff(array_keys($options), self::OPTION_KEYS)) {
            throw new \InvalidArgumentException('Unknown request option: ' . implode(', ', $unknown));
        }
        $dryRun = ($options['dryRun'] ?? false) === true;
        if ($dryRun && !$op['dryRun']) {
            throw new \InvalidArgumentException("$operationId does not support dryRun");
        }

        [$path, $query, $body] = $this->split($operationId, $op, $params);
        if ($dryRun) {
            $query['dry_run'] = 'true';
        }
        $url = $this->baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986));

        $headers = [
            'Accept' => $options['accept'] ?? 'application/json',
            'User-Agent' => 'clickambassador-php/' . Version::SDK,
        ];
        $apiKey = \array_key_exists('apiKey', $options) ? $options['apiKey'] : $this->apiKey;
        if ($apiKey !== null) {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }
        if ($op['mutates']) {
            $headers['Idempotency-Key'] = $options['idempotencyKey'] ?? self::uuid();
        }
        $headers = ($options['headers'] ?? []) + $headers;

        $request = $this->requestFactory->createRequest($op['method'], $url);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $json = json_encode((object) $body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            $request = $request->withHeader('Content-Type', 'application/json')->withBody($this->streamFactory->createStream($json));
        }

        // Sending again is safe only when the operation is idempotent or the API can recognise the repeat by its key.
        $retryable = $op['idempotent'] || isset($headers['Idempotency-Key']);
        $retries = $retryable ? ($options['maxRetries'] ?? $this->maxRetries) : 0;

        return $this->sendWithRetries($request, (float) ($options['timeout'] ?? $this->timeout), $retries);
    }

    /**
     * Seconds from a Retry-After header (a number or an HTTP date), or null.
     *
     * @param array<string, string> $headers names in lower case
     */
    public static function retryAfter(array $headers): ?float
    {
        $raw = $headers['retry-after'] ?? '';
        if (is_numeric($raw)) {
            return (float) $raw;
        }
        $time = $raw === '' ? false : strtotime($raw);

        return $time === false ? null : max(0.0, (float) ($time - time()));
    }

    /** Waits between attempts. Protected so that a subclass (a test) can skip the wait. */
    protected function sleep(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    private function sendWithRetries(RequestInterface $request, float $timeout, int $retries): Response
    {
        for ($attempt = 0; ; ++$attempt) {
            try {
                $response = $this->toResponse($this->send($request, $timeout));
                if ($response->status < 400) {
                    return $response;
                }
                if (!\in_array($response->status, self::RETRY_STATUSES, true) || $attempt >= $retries) {
                    throw ApiException::fromResponse($response);
                }
                $delay = min(self::retryAfter($response->headers) ?? self::backoff($attempt), self::MAX_RETRY_AFTER);
            } catch (ConnectionException $e) {
                if ($attempt >= $retries) {
                    throw $e;
                }
                $delay = self::backoff($attempt);
            }
            $this->sleep($delay);
        }
    }

    private function send(RequestInterface $request, float $timeout): ResponseInterface
    {
        try {
            if ($this->httpClient instanceof \GuzzleHttp\ClientInterface) {
                return $this->httpClient->send($request, ['timeout' => $timeout, 'connect_timeout' => $timeout, 'http_errors' => false]);
            }

            return $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $what = $request->getMethod() . ' ' . $request->getUri()->getPath();
            if (preg_match('/cURL error 28\b|timed out/i', $e->getMessage()) === 1) {
                throw new TimeoutException("$what timed out after {$timeout}s", 0, $e);
            }

            throw new ConnectionException("$what failed: " . $e->getMessage(), 0, $e);
        }
    }

    private function toResponse(ResponseInterface $response): Response
    {
        $headers = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            $headers[strtolower((string) $name)] = $response->getHeaderLine((string) $name);
        }
        $raw = (string) $response->getBody();
        $body = $raw;
        if (str_contains($headers['content-type'] ?? '', 'json')) {
            $decoded = json_decode($raw, true);
            $body = json_last_error() === \JSON_ERROR_NONE ? $decoded : $raw;
        }

        return new Response($response->getStatusCode(), $headers, $body);
    }

    /**
     * Sorts the flat parameters into the path, the query string and the JSON body.
     *
     * @param array<string, mixed> $op
     * @param array<string, mixed> $params
     *
     * @return array{string, array<string, string>, array<string, mixed>|null}
     */
    private function split(string $id, array $op, array $params): array
    {
        $path = preg_replace_callback('/\{(\w+)\}/', static function (array $match) use ($id, $op, &$params): string {
            $value = $params[$match[1]] ?? null;
            unset($params[$match[1]]);
            if (!\is_scalar($value) || (string) $value === '') {
                throw new \InvalidArgumentException("$id needs \"{$match[1]}\" (the {{$match[1]}} in {$op['path']})");
            }

            return rawurlencode((string) $value);
        }, $op['path']);

        $query = [];
        foreach ($op['query'] as $name) {
            if (isset($params[$name])) {
                $query[$name] = \is_bool($params[$name]) ? ($params[$name] ? 'true' : 'false') : (string) $params[$name];
            }
            unset($params[$name]);
        }
        $unknown = array_diff(array_keys($params), $op['body'] ?? []);
        if ($unknown !== []) {
            $allowed = implode(', ', [...$op['pathParams'], ...$op['query'], ...($op['body'] ?? [])]);

            throw new \InvalidArgumentException("$id does not take " . implode(', ', $unknown) . "; it takes: $allowed");
        }

        return [(string) $path, $query, $op['body'] === null ? null : $params];
    }

    /** Exponential backoff with jitter: 0.25-0.5s, 0.5-1s, 1-2s ... capped. */
    private static function backoff(int $attempt): float
    {
        return min(0.5 * (2 ** $attempt), self::MAX_RETRY_DELAY) * (0.5 + mt_rand() / mt_getrandmax() / 2);
    }

    /**
     * @param mixed $type null (leave as parsed JSON), a model class, or ['list', type]
     */
    private static function cast(mixed $type, mixed $value): mixed
    {
        if ($type === null || $value === null) {
            return $value;
        }
        if (\is_array($type)) {
            return \is_array($value) ? array_map(static fn(mixed $item): mixed => self::cast($type[1], $item), $value) : $value;
        }

        return \is_array($value) ? $type::fromArray($value) : $value;
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
