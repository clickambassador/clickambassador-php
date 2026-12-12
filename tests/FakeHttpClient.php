<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Stands in for the network: answers each call from a queue (or a callback) and records what was sent.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<mixed> */
    private array $answers;

    /**
     * @param (\Closure(RequestInterface): mixed)|array{int, mixed, 2?: array<string, string>}|\Throwable ...$answers
     */
    public function __construct(mixed ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $answer = $this->answers[0] instanceof \Closure ? ($this->answers[0])($request) : array_shift($this->answers);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        [$status, $body] = $answer;
        $headers = ($answer[2] ?? []) + ['Content-Type' => 'application/json'];

        return new Response($status, $headers, \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
