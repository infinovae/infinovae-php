<?php

declare(strict_types=1);

namespace Infinovae;

/**
 * What the client tells `onResponse` of each answer, retried ones included.
 */
final class ResponseInfo
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        /** The operation, as `invoice.validate`, or `METHOD /path` for a raw request. */
        public readonly string $operation,
        public readonly string $method,
        public readonly string $url,
        public readonly int $status,
        /** 0 for the first attempt, 1 for the first retry… */
        public readonly int $attempt,
        /** @var array<string, list<string>> */
        public readonly array $headers,
    ) {
    }
}
