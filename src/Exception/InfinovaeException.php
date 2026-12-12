<?php

declare(strict_types=1);

namespace Infinovae\Exception;

use Infinovae\RateLimit;

/**
 * A call Infinovae refused: the HTTP status and the problem's stable `code`
 * (`invoice.not_found`, `conflict.stale_version`), from the API's
 * `application/problem+json` answer (RFC 9457). `detail` is the variable
 * part (a permission, a field), never a sentence to show.
 *
 * Thrown as the subclass of its status: `NotFoundException`,
 * `ConflictException`, `ValidationException`… Catch this class for all.
 *
 * `$code` (and `getCode()`) is the problem's code, a string, as
 * `PDOException`'s is.
 */
class InfinovaeException extends \RuntimeException implements ExceptionInterface
{
    /** @var string The problem's stable, machine-readable code: what to test. */
    public $code;

    /**
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param array<mixed>|string|null $body
     */
    final public function __construct(
        public readonly int $status,
        string $code,
        public readonly string $title,
        public readonly ?string $detail,
        /** @var list<array{path: string, code: string, message: string}> One per field a request got wrong (`request.validation_failed`). */
        public readonly array $errors,
        /** The server's request id, when it sends one (`x-request-id`). */
        public readonly ?string $requestId,
        /** Seconds to wait before asking again (`Retry-After`), on a 429 or a 503. */
        public readonly ?int $retryAfter,
        /** The token's rate, when the answer said it. */
        public readonly ?RateLimit $rateLimit,
        /** The operation called, as `invoice.validate`, or `METHOD /path` for a raw request. */
        public readonly string $operation,
        /** @var array<mixed>|string|null The whole problem document, or the text answered if it was none. */
        public readonly array|string|null $body = null,
    ) {
        parent::__construct("{$operation}: {$status} {$code}" . ($detail !== null && $detail !== '' ? " ({$detail})" : ''));
        $this->code = $code;
    }

    /**
     * The exception for a refusal: the subclass of its status.
     *
     * @internal
     *
     * @param array<mixed>|string|null $body
     */
    public static function fromAnswer(
        string $operation,
        int $status,
        array|string|null $body,
        ?string $requestId,
        ?int $retryAfter,
        ?RateLimit $rateLimit,
    ): self {
        $problem = is_array($body) ? $body : [];
        $code = is_string($problem['code'] ?? null) ? $problem['code'] : "http.{$status}";
        $errors = [];
        foreach (is_array($problem['errors'] ?? null) ? $problem['errors'] : [] as $error) {
            if (is_array($error)) {
                $errors[] = [
                    'path' => is_string($error['path'] ?? null) ? $error['path'] : '',
                    'code' => is_string($error['code'] ?? null) ? $error['code'] : '',
                    'message' => is_string($error['message'] ?? null) ? $error['message'] : '',
                ];
            }
        }
        $class = match (true) {
            $status === 400 && ($code === 'request.validation_failed' || $errors !== []) => ValidationException::class,
            $status === 400 => BadRequestException::class,
            $status === 401 => AuthenticationException::class,
            $status === 403 => PermissionException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status === 429 => RateLimitException::class,
            $status >= 500 => ServerException::class,
            default => self::class,
        };
        return new $class(
            $status,
            $code,
            is_string($problem['title'] ?? null) ? $problem['title'] : $code,
            is_string($problem['detail'] ?? null) ? $problem['detail'] : null,
            $errors,
            $requestId,
            $retryAfter,
            $rateLimit,
            $operation,
            $body,
        );
    }

    /** 404: the record does not exist, or the token cannot see it. */
    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    /** 409: a stale version, a duplicate value, a record in the wrong state. */
    public function isConflict(): bool
    {
        return $this->status === 409;
    }

    /** 429: too many calls; see `retryAfter`. */
    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** 400 with field errors (`request.validation_failed`); see `errors`. */
    public function isValidation(): bool
    {
        return $this->status === 400 && ($this->code === 'request.validation_failed' || $this->errors !== []);
    }

    /** 401: the token is unknown, expired or revoked. */
    public function isUnauthorized(): bool
    {
        return $this->status === 401;
    }

    /** 403: the token lacks the permission (`detail` names it), or the module is off. */
    public function isForbidden(): bool
    {
        return $this->status === 403;
    }
}
