<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Http\Mock\Client as MockClient;
use Infinovae\Client;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected MockClient $http;
    /** @var list<float> The waits asked, in seconds. */
    protected array $waits = [];

    protected function setUp(): void
    {
        $this->http = new MockClient();
        $this->waits = [];
    }

    /**
     * A client on the mock HTTP client, recording its waits instead of sleeping.
     *
     * @param array{
     *     baseUrl?: string,
     *     token?: string|callable(): string,
     *     maxRetries?: int,
     *     headers?: array<string, string>,
     *     onResponse?: callable(\Infinovae\ResponseInfo): void,
     * } $options
     */
    protected function client(array $options = []): Client
    {
        $factory = new HttpFactory();
        return new Client(
            baseUrl: $options['baseUrl'] ?? 'https://erp.example.com/',
            token: $options['token'] ?? 'inv_secret',
            httpClient: $this->http,
            requestFactory: $factory,
            streamFactory: $factory,
            maxRetries: $options['maxRetries'] ?? 2,
            headers: $options['headers'] ?? [],
            onResponse: $options['onResponse'] ?? null,
            sleep: function (float $seconds): void {
                $this->waits[] = $seconds;
            },
        );
    }

    /** Answers given in order; the last one again for any further call. */
    protected function reply(ResponseInterface|\Exception ...$replies): void
    {
        $last = array_pop($replies);
        foreach ($replies as $reply) {
            $reply instanceof \Exception ? $this->http->addException($reply) : $this->http->addResponse($reply);
        }
        if ($last instanceof \Exception) {
            $this->http->setDefaultException($last);
        } elseif ($last !== null) {
            $this->http->setDefaultResponse($last);
        }
    }

    /** @param array<string, string> $headers */
    protected static function json(mixed $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, ['content-type' => 'application/json; charset=utf-8'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, string> $headers
     */
    protected static function problem(int $status, string $code, array $extra = [], array $headers = []): Response
    {
        return new Response(
            $status,
            ['content-type' => 'application/problem+json; charset=utf-8'] + $headers,
            json_encode(['type' => 'about:blank', 'title' => $code, 'status' => $status, 'code' => $code] + $extra, JSON_THROW_ON_ERROR),
        );
    }

    /** @return list<RequestInterface> */
    protected function requests(): array
    {
        return array_values($this->http->getRequests());
    }

    protected function lastRequest(): RequestInterface
    {
        $request = $this->http->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);
        return $request;
    }

    /** @return array<string, string> */
    protected static function queryOf(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);
        /** @var array<string, string> $query */
        return $query;
    }
}
