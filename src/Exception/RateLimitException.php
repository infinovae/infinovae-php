<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * 429 Too Many Requests: see `retryAfter` and `rateLimit`.
 */
class RateLimitException extends InfinovaeException
{
}
