<?php

declare(strict_types=1);

namespace Infinovae;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Infinovae\Exception\InfinovaeConnectionException;
use Infinovae\Exception\InfinovaeException;
use Infinovae\Exception\InvalidArgumentException;
use Infinovae\Generated\Facade;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The Infinovae API client.
 *
 *     $infinovae = new Client(baseUrl: 'https://erp.example.com', token: getenv('INFINOVAE_TOKEN'));
 *     $page = $infinovae->invoice->list(['status' => 'validated']);
 *
 * Authentication, retries, idempotency keys, refusals as typed exceptions,
 * the token's rate, pages and files. The operations themselves
 * (`$client->invoice->list()`) are the generated namespaces of `Facade`.
 */
final class Client extends Facade
{
    /** This library's version: the Infinovae version whose public contract it was generated from. */
    public const VERSION = '0.74.0';

    /** Methods a server may receive twice without harm (RFC 9110). */
    private const IDEMPOTENT = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'];
    private const BASE_DELAY = 0.5;
    private const MAX_DELAY = 8.0;
    // The generated operations' flags, as bin/generate writes them.
    private const F_JSON = 1;
    private const F_MULTIPART = 2;
    private const F_PAGED = 4;
    private const F_NOT_A_LIST = 8;
    private const OPTIONS = ['query', 'idempotencyKey', 'headers', 'maxRetries'];
    private const RAW_OPTIONS = ['query', 'json', 'multipart', 'idempotencyKey', 'headers', 'maxRetries'];

    private readonly string $base;
    private readonly ClientInterface $http;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;
    /** @var string|\Closure(): string|null */
    private readonly string|\Closure|null $token;
    /** @var array<string, string> */
    private readonly array $headers;
    /** @var (\Closure(ResponseInfo): void)|null */
    private readonly ?\Closure $onResponse;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;
    private ?RateLimit $rateLimit = null;

    /**
     * @param string $baseUrl The installation's address, as `https://erp.example.com`; `/api/v1` is added unless there.
     * @param string|(callable(): string)|null $token An API token, `inv_…` (Settings › API), or a function giving one,
     *        asked on every call (to read it from a secret store).
     * @param ClientInterface|null $httpClient A PSR-18 client of your own (Guzzle, Symfony HttpClient…), with its own
     *        timeout. Default: Guzzle or Symfony HttpClient when installed, with `$timeout`, else the one discovered.
     * @param float $timeout Each attempt's timeout in seconds, for the HTTP client this library builds. Default 60.
     * @param int $maxRetries Retries after a 429, a 503 or a network failure. Default 2; 0 for none.
     * @param int $maxRetryAfterSeconds The longest `Retry-After` waited for; longer, the exception is thrown. Default 60.
     * @param array<string, string> $headers Headers sent with every call.
     * @param (callable(ResponseInfo): void)|null $onResponse Called on every answer, retries included, to log or measure.
     * @param (callable(float): void)|null $sleep How to wait, in seconds (tests). Default: `usleep()`.
     */
    public function __construct(
        string $baseUrl,
        string|callable|null $token = null,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        float $timeout = 60.0,
        private readonly int $maxRetries = 2,
        private readonly int $maxRetryAfterSeconds = 60,
        array $headers = [],
        ?callable $onResponse = null,
        ?callable $sleep = null,
    ) {
        $base = rtrim(trim($baseUrl), '/');
        if ($base === '') {
            throw new InvalidArgumentException('Infinovae: baseUrl is required');
        }
        $this->base = preg_match('#/api/v1$#', $base) ? $base : "{$base}/api/v1";
        $this->token = is_string($token) || $token === null ? $token : \Closure::fromCallable($token);
        $this->http = $httpClient ?? self::defaultHttpClient($timeout);
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->headers = $headers;
        $this->onResponse = $onResponse === null ? null : \Closure::fromCallable($onResponse);
        $this->sleep = $sleep === null
            ? static function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) round($seconds * 1e6));
                }
            }
            : \Closure::fromCallable($sleep);
    }

    /** The API's address, `/api/v1` included. */
    public function getBaseUrl(): string
    {
        return $this->base;
    }

    /** The token's rate, as the last answer said it (`X-RateLimit-*`). */
    public function getRateLimit(): ?RateLimit
    {
        return $this->rateLimit;
    }

    /**
     * Any call, by method and path under `/api/v1`: for an operation the
     * facade does not cover. Answers the decoded JSON, null, or a `File`.
     *
     * @param array{
     *     query?: array<string, mixed>,
     *     json?: mixed,
     *     multipart?: array<string, mixed>,
     *     idempotencyKey?: string|false,
     *     headers?: array<string, string>,
     *     maxRetries?: int,
     * } $options
     *
     * @throws Exception\ExceptionInterface
     */
    public function request(string $method, string $path, array $options = []): mixed
    {
        self::checkOptions($options, self::RAW_OPTIONS, "{$method} {$path}");
        $method = strtoupper($method);
        $path = str_starts_with($path, '/') ? $path : "/{$path}";
        $multipart = isset($options['multipart']) ? new Multipart($options['multipart']) : null;
        return $this->send(
            "{$method} {$path}",
            $method,
            $path,
            $options['query'] ?? [],
            array_key_exists('json', $options) ? $options['json'] : null,
            array_key_exists('json', $options),
            $multipart,
            $options,
        );
    }

    /**
     * Runs one operation with the generated method's arguments.
     *
     * @internal Called by the generated namespaces.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $query
     * @param array<string, mixed> $options
     */
    public function call(string $operation, string $method, string $path, array $params, ?array $query, mixed $body, array $options, int $flags): mixed
    {
        self::checkOptions($options, self::OPTIONS, $operation);
        if ($query === null) {
            /** @var array<string, mixed> $query */
            $query = is_array($options['query'] ?? null) ? $options['query'] : [];
        }
        /** @var array<string, mixed>|null $fields */
        $fields = ($flags & self::F_MULTIPART) && is_array($body) ? $body : null;
        $multipart = $fields === null ? null : new Multipart($fields);
        $json = ($flags & self::F_JSON) !== 0;
        return $this->send($operation, $method, self::fillPath($operation, $path, $params), $query, $json ? $body : null, $json, $multipart, $options);
    }

    /**
     * The items of a paged list, page after page.
     *
     * @internal Called by the generated pagers (`listAll`).
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $query
     * @param array<string, mixed> $options
     * @return Pager<mixed>
     */
    public function pages(string $operation, string $method, string $path, array $params, array $query, array $options, int $flags): Pager
    {
        if (!($flags & self::F_PAGED) || ($flags & self::F_NOT_A_LIST)) {
            throw new InvalidArgumentException("{$operation} is not a paged list: call it once, it answers the whole list");
        }
        self::checkOptions($options, self::OPTIONS, $operation);
        $filled = self::fillPath($operation, $path, $params);
        return new Pager(function () use ($operation, $method, $filled, $query, $options): \Generator {
            $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
            while (true) {
                $answer = $this->send($operation, $method, $filled, ['page' => $page] + $query, null, false, null, $options);
                $items = is_array($answer) && is_array($answer['data'] ?? null) ? array_values($answer['data']) : [];
                foreach ($items as $item) {
                    yield $item;
                }
                $meta = is_array($answer) && is_array($answer['meta'] ?? null) ? $answer['meta'] : [];
                $limit = is_numeric($meta['limit'] ?? null) ? (int) $meta['limit'] : count($items);
                if ($items === [] || count($items) < $limit) {
                    return;
                }
                if (($meta['atLeast'] ?? false) !== true && is_int($meta['total'] ?? null) && $page * $limit >= $meta['total']) {
                    return;
                }
                $page++;
            }
        });
    }

    /**
     * `Retry-After`: seconds, or an HTTP date.
     */
    public static function retryAfterSeconds(string $value, ?int $now = null): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d+)?$/', $value)) {
            return (int) ceil((float) $value);
        }
        $date = strtotime($value);
        if ($date === false) {
            return null;
        }
        return max(0, $date - ($now ?? time()));
    }

    /**
     * A date as the API reads it: ISO 8601, UTC, with milliseconds.
     *
     * @internal
     */
    public static function isoDate(\DateTimeInterface $date): string
    {
        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    // -----------------------------------------------------------------------

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $options
     */
    private function send(string $operation, string $method, string $path, array $query, mixed $json, bool $hasJson, ?Multipart $multipart, array $options): mixed
    {
        $url = $this->base . $path . self::queryString($query);
        /** @var array<string, string> $optionHeaders */
        $optionHeaders = $options['headers'] ?? [];
        $headers = ['User-Agent' => 'infinovae-php/' . self::VERSION] + array_merge($this->headers, $optionHeaders);
        $token = $this->token instanceof \Closure ? ($this->token)() : $this->token;
        if ($token !== null && $token !== '') {
            $headers['Authorization'] = "Bearer {$token}";
        }
        $body = null;
        if ($multipart) {
            $body = $multipart->body();
            $headers['Content-Type'] = $multipart->contentType();
        } elseif ($hasJson && $json !== null) {
            // An empty body is an empty object, not an empty list.
            $body = $json === [] ? '{}' : json_encode(self::jsonReady($json), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $headers['Content-Type'] = 'application/json';
        }

        // A POST may be sent again only with a key: the server then answers it as the first time.
        $given = null;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'idempotency-key') {
                $given = $value;
            }
        }
        $option = $options['idempotencyKey'] ?? null;
        $key = $given ?? (is_string($option) ? $option : null);
        if ($key === null && $method === 'POST' && $option !== false) {
            $key = self::uuid();
        }
        if ($key !== null && $given === null) {
            $headers['Idempotency-Key'] = $key;
        }

        $maxRetries = is_int($options['maxRetries'] ?? null) ? $options['maxRetries'] : $this->maxRetries;
        $safe = in_array($method, self::IDEMPOTENT, true) || $key !== null;

        for ($attempt = 0; ; $attempt++) {
            $backoff = min(self::MAX_DELAY, self::BASE_DELAY * 2 ** $attempt) * (0.75 + random_int(0, 1000) / 2000);
            $request = $this->requestFactory->createRequest($method, $url);
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            if ($body !== null) {
                $request = $request->withBody($this->streamFactory->createStream($body));
            }

            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $error) {
                // No answer: sent again only if the server may receive it twice.
                if ($safe && $attempt < $maxRetries) {
                    ($this->sleep)($backoff);
                    continue;
                }
                throw new InfinovaeConnectionException($operation, self::isTimeout($error), $error);
            }

            $rate = RateLimit::fromResponse($response);
            if ($rate) {
                $this->rateLimit = $rate;
            }
            if ($this->onResponse) {
                /** @var array<string, list<string>> $responseHeaders */
                $responseHeaders = $response->getHeaders();
                ($this->onResponse)(new ResponseInfo($operation, $method, $url, $response->getStatusCode(), $attempt, $responseHeaders));
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                try {
                    return $this->read($response);
                } catch (\JsonException $error) {
                    // The body broke off, or is not what it says.
                    if ($safe && $attempt < $maxRetries) {
                        ($this->sleep)($backoff);
                        continue;
                    }
                    throw new InfinovaeConnectionException($operation, false, $error, ' (the answer is not valid JSON)');
                }
            }

            $error = $this->error($operation, $response, $rate);
            // A 429 is refused before anything runs: always safe to send again.
            $retryable = $status === 429 || ($status === 503 && $safe);
            if ($retryable && $attempt < $maxRetries) {
                $wait = $error->retryAfter ?? $backoff;
                if ($wait <= $this->maxRetryAfterSeconds) {
                    ($this->sleep)((float) $wait);
                    continue;
                }
            }
            throw $error;
        }
    }

    /** A successful answer: JSON, nothing, or a file left unread. */
    private function read(ResponseInterface $response): mixed
    {
        $status = $response->getStatusCode();
        if ($status === 204 || $status === 205 || $response->getHeaderLine('content-length') === '0') {
            return null;
        }
        $type = $response->getHeaderLine('content-type');
        if ($type === '' || self::isJson($type)) {
            $text = (string) $response->getBody();
            if ($text === '') {
                return null;
            }
            if ($type === '') {
                try {
                    return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    return $text;
                }
            }
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        }
        return new File($response);
    }

    private function error(string $operation, ResponseInterface $response, ?RateLimit $rate): InfinovaeException
    {
        try {
            $text = (string) $response->getBody();
        } catch (\Throwable) {
            $text = '';
        }
        $body = $text === '' ? null : $text;
        if ($text !== '') {
            try {
                $parsed = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $body = $parsed;
                }
            } catch (\JsonException) {
                // Not JSON: a proxy's page.
            }
        }
        $requestId = $response->getHeaderLine('x-request-id');
        return InfinovaeException::fromAnswer(
            $operation,
            $response->getStatusCode(),
            $body,
            $requestId === '' ? null : $requestId,
            self::retryAfterSeconds($response->getHeaderLine('retry-after')),
            $rate,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function fillPath(string $operation, string $path, array $params): string
    {
        return (string) preg_replace_callback('/\{([^}]+)\}/', static function (array $match) use ($operation, $params): string {
            $value = $params[$match[1]] ?? null;
            if ($value === null || $value === '' || !is_scalar($value)) {
                throw new InvalidArgumentException("{$operation}: path parameter \"{$match[1]}\" is missing");
            }
            return rawurlencode((string) $value);
        }, $path);
    }

    /**
     * `?a=1&b=true&c=x&c=y`: null left out, booleans as `true`/`false`, lists
     * repeated, dates in ISO 8601, other arrays as JSON.
     *
     * @param array<string, mixed> $query
     */
    private static function queryString(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $one) {
                if ($one === null) {
                    continue;
                }
                $text = match (true) {
                    is_bool($one) => $one ? 'true' : 'false',
                    is_scalar($one) => (string) $one,
                    $one instanceof \DateTimeInterface => self::isoDate($one),
                    $one instanceof \Stringable && !$one instanceof \JsonSerializable => (string) $one,
                    default => json_encode($one, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                };
                $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode($text);
            }
        }
        return $pairs ? '?' . implode('&', $pairs) : '';
    }

    /** Dates as ISO 8601 strings, as the API reads them. */
    private static function jsonReady(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return self::isoDate($value);
        }
        if (is_array($value)) {
            return array_map(self::jsonReady(...), $value);
        }
        return $value;
    }

    /**
     * @param array<mixed> $options
     * @param list<string> $known
     */
    private static function checkOptions(array $options, array $known, string $operation): void
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, $known, true)) {
                throw new InvalidArgumentException("{$operation}: unknown option \"{$name}\" (known: " . implode(', ', $known) . ')');
            }
        }
    }

    private static function isJson(string $type): bool
    {
        return (bool) preg_match('#[/+]json\b#i', $type);
    }

    private static function isTimeout(\Throwable $error): bool
    {
        return (bool) preg_match('/timed? ?out|timeout|cURL error 28\b/i', $error->getMessage());
    }

    /** A random UUID (version 4). */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function defaultHttpClient(float $timeout): ClientInterface
    {
        if (class_exists(\GuzzleHttp\Client::class)) {
            return new \GuzzleHttp\Client(['timeout' => $timeout, 'connect_timeout' => min($timeout, 10.0)]);
        }
        if (class_exists(\Symfony\Component\HttpClient\Psr18Client::class) && class_exists(\Symfony\Component\HttpClient\HttpClient::class)) {
            return new \Symfony\Component\HttpClient\Psr18Client(
                \Symfony\Component\HttpClient\HttpClient::create(['timeout' => $timeout, 'max_duration' => $timeout]),
            );
        }
        return Psr18ClientDiscovery::find();
    }
}
