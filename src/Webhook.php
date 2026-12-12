<?php

declare(strict_types=1);

namespace Infinovae;

use Infinovae\Exception\InvalidArgumentException;
use Infinovae\Exception\WebhookVerificationException;
use Psr\Http\Message\RequestInterface;

/**
 * Checking that a webhook delivery comes from Infinovae.
 *
 * Each delivery is a POST whose `x-infinovae-signature` is `v1=` and the
 * HMAC-SHA256, in lowercase hex, of `<x-infinovae-timestamp>.<raw body>`
 * keyed with the webhook's secret.
 *
 * @phpstan-import-type WebhookPayload from WebhookEvent
 */
final class Webhook
{
    public const DEFAULT_TOLERANCE = 300;

    private function __construct()
    {
    }

    /**
     * Checks a delivery and returns what it says, or throws a
     * `WebhookVerificationException` (answer `401` then).
     *
     * The signature is compared in constant time (`hash_equals`), and a
     * timestamp more than `$tolerance` seconds away from now is refused, so
     * an intercepted delivery cannot be replayed later.
     *
     *     $event = Webhook::verify(file_get_contents('php://input'), getallheaders(), $secret);
     *
     * @param string $rawBody The body exactly as it arrived, before any JSON decoding.
     * @param array<mixed> $headers The request's headers, their names in any case, a value or a list
     *        of values each (`getallheaders()`, a framework's `headers->all()`, or `$_SERVER`).
     * @param int|null $now Now, in seconds (tests).
     *
     * @throws WebhookVerificationException
     */
    public static function verify(string $rawBody, array $headers, string $secret, int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): WebhookEvent
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook::verify() needs the webhook secret');
        }
        $headers = self::normalize($headers);
        $timestamp = $headers['x-infinovae-timestamp'] ?? '';
        $signature = $headers['x-infinovae-signature'] ?? '';
        if ($timestamp === '' || $signature === '') {
            throw new WebhookVerificationException(WebhookVerificationException::MISSING_HEADER, 'x-infinovae-timestamp or x-infinovae-signature missing');
        }
        if (!preg_match('/^\d{1,12}$/', $timestamp)) {
            throw new WebhookVerificationException(WebhookVerificationException::BAD_TIMESTAMP, 'x-infinovae-timestamp is not a number of seconds');
        }
        $now ??= time();
        if (abs($now - (int) $timestamp) > $tolerance) {
            throw new WebhookVerificationException(
                WebhookVerificationException::TIMESTAMP_OUT_OF_TOLERANCE,
                "x-infinovae-timestamp is more than {$tolerance} seconds away from now",
            );
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
        // `v1=<hex>`; several, comma-separated, should a later version add its own.
        $valid = false;
        foreach (explode(',', $signature) as $part) {
            $pieces = explode('=', trim($part), 2);
            if (count($pieces) !== 2 || $pieces[0] !== 'v1' || !preg_match('/^[0-9a-f]{64}$/i', $pieces[1])) {
                continue;
            }
            if (hash_equals($expected, strtolower($pieces[1]))) {
                $valid = true;
            }
        }
        if (!$valid) {
            throw new WebhookVerificationException(WebhookVerificationException::BAD_SIGNATURE, 'the signature does not match');
        }

        try {
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new WebhookVerificationException(WebhookVerificationException::BAD_PAYLOAD, 'the body is not JSON');
        }
        if (!is_array($payload)) {
            throw new WebhookVerificationException(WebhookVerificationException::BAD_PAYLOAD, 'the body is not a JSON object');
        }
        /** @var WebhookPayload $payload */
        $payload = [
            'id' => is_string($payload['id'] ?? null) ? $payload['id'] : '',
            'event' => is_string($payload['event'] ?? null) ? $payload['event'] : '',
            'entity' => is_string($payload['entity'] ?? null) ? $payload['entity'] : '',
            'occurredAt' => is_string($payload['occurredAt'] ?? null) ? $payload['occurredAt'] : '',
            'actor' => is_string($payload['actor'] ?? null) ? $payload['actor'] : '',
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
            'record' => is_array($payload['record'] ?? null) ? $payload['record'] : null,
        ] + $payload;

        return new WebhookEvent(
            ($headers['x-infinovae-event'] ?? '') !== '' ? $headers['x-infinovae-event'] : $payload['event'],
            ($headers['x-infinovae-delivery'] ?? '') !== '' ? $headers['x-infinovae-delivery'] : $payload['id'],
            (int) $timestamp,
            $payload,
        );
    }

    /**
     * `verify()` for a PSR-7 request (Symfony's PSR-7 bridge, Slim, Laminas…).
     *
     * @throws WebhookVerificationException
     */
    public static function verifyRequest(RequestInterface $request, string $secret, int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): WebhookEvent
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        /** @var array<string, list<string>> $headers */
        $headers = $request->getHeaders();
        return self::verify($body->getContents(), $headers, $secret, $tolerance, $now);
    }

    /**
     * The signature Infinovae puts on a delivery: `v1=<hex>`. For tests, and
     * for sending deliveries to oneself.
     */
    public static function sign(string $secret, string|int $timestamp, string $rawBody): string
    {
        return 'v1=' . hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
    }

    /**
     * Header names in lowercase, `$_SERVER`'s `HTTP_X_INFINOVAE_EVENT` as
     * `x-infinovae-event`, the first value of a list.
     *
     * @param array<mixed> $headers
     * @return array<string, string>
     */
    private static function normalize(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            if (str_starts_with($name, 'http_')) {
                $name = str_replace('_', '-', substr($name, 5));
            }
            if (is_array($value)) {
                $value = $value === [] ? null : reset($value);
            }
            if (!is_scalar($value) || isset($normalized[$name])) {
                continue;
            }
            $normalized[$name] = trim((string) $value);
        }
        return $normalized;
    }
}
