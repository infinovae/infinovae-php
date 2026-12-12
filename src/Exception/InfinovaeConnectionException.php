<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * No usable answer at all: the network failed, the call timed out, or the
 * answer broke off.
 */
class InfinovaeConnectionException extends \RuntimeException implements ExceptionInterface
{
    public function __construct(
        /** The operation called, as `invoice.validate`, or `METHOD /path` for a raw request. */
        public readonly string $operation,
        /** Whether it timed out (as far as the HTTP client tells). */
        public readonly bool $timedOut,
        ?\Throwable $previous = null,
        ?string $reason = null,
    ) {
        $why = $timedOut
            ? 'timed out'
            : 'connection failed' . ($reason ?? ($previous ? " ({$previous->getMessage()})" : ''));
        parent::__construct("{$operation}: {$why}", 0, $previous);
    }
}
