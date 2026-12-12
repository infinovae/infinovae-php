<?php

declare(strict_types=1);

namespace Infinovae;

use Psr\Http\Message\ResponseInterface;

/**
 * The rate a token is held to, as the last answer said it
 * (`X-RateLimit-Limit`, `-Remaining`, `-Reset`).
 */
final class RateLimit
{
    public function __construct(
        /** Calls allowed per minute. */
        public readonly int $limit,
        /** Calls left in the current minute. */
        public readonly int $remaining,
        /** Seconds until the count starts again. */
        public readonly int $reset,
    ) {
    }

    /** From an answer's `X-RateLimit-*` headers, when it has them. */
    public static function fromResponse(ResponseInterface $response): ?self
    {
        $limit = $response->getHeaderLine('x-ratelimit-limit');
        $remaining = $response->getHeaderLine('x-ratelimit-remaining');
        if ($limit === '' || $remaining === '') {
            return null;
        }
        $reset = $response->getHeaderLine('x-ratelimit-reset');
        return new self((int) $limit, (int) $remaining, $reset === '' ? 0 : (int) $reset);
    }
}
