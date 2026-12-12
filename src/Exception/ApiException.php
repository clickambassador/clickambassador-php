<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * The API answered with an error. `errorCode` is the API's `error.code`.
 */
class ApiException extends ClickAmbassadorException
{
    /** For answers that are not the API's error envelope (a proxy's HTML page, for example). */
    private const STATUS_CODES = [
        401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 409 => 'conflict', 422 => 'invalid',
        429 => 'rate_limited', 501 => 'unsupported',
    ];

    private const CLASSES = [
        'unauthorized' => UnauthorizedException::class,
        'forbidden' => ForbiddenException::class,
        'not_found' => NotFoundException::class,
        'invalid' => InvalidException::class,
        'conflict' => ConflictException::class,
        'rate_limited' => RateLimitedException::class,
        'unsupported' => UnsupportedException::class,
        'internal' => InternalException::class,
    ];

    /**
     * @param list<array{path: string, message: string}>|null $details one entry per rejected field, for `invalid`
     * @param array<string, string> $headers names in lower case
     * @param mixed $body the parsed answer
     */
    final public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode,
        public readonly ?array $details = null,
        public readonly ?string $requestId = null,
        public readonly array $headers = [],
        public readonly mixed $body = null,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * @return array<string, class-string<self>>
     */
    public static function classes(): array
    {
        return self::CLASSES;
    }

    public static function fromResponse(\ClickAmbassador\Response $response): self
    {
        $error = \is_array($response->body) && \is_array($response->body['error'] ?? null) ? $response->body['error'] : [];
        $code = \is_string($error['code'] ?? null) ? $error['code'] : (self::STATUS_CODES[$response->status] ?? 'internal');
        $class = self::CLASSES[$code] ?? self::class;

        return new $class(
            \is_string($error['message'] ?? null) ? $error['message'] : 'HTTP ' . $response->status,
            $response->status,
            $code,
            \is_array($error['details'] ?? null) ? array_values($error['details']) : null,
            $response->requestId(),
            $response->headers,
            $response->body,
        );
    }
}
