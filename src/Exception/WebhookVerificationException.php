<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * A webhook delivery that is not from Infinovae, was altered, or comes too
 * late. Answer it `401`.
 *
 * `$code` (and `getCode()`) says why: one of the constants.
 */
class WebhookVerificationException extends \RuntimeException implements ExceptionInterface
{
    public const MISSING_HEADER = 'missing_header';
    public const BAD_TIMESTAMP = 'bad_timestamp';
    public const TIMESTAMP_OUT_OF_TOLERANCE = 'timestamp_out_of_tolerance';
    public const BAD_SIGNATURE = 'bad_signature';
    public const BAD_PAYLOAD = 'bad_payload';

    /** @var self::MISSING_HEADER|self::BAD_TIMESTAMP|self::TIMESTAMP_OUT_OF_TOLERANCE|self::BAD_SIGNATURE|self::BAD_PAYLOAD */
    public $code;

    /**
     * @param self::MISSING_HEADER|self::BAD_TIMESTAMP|self::TIMESTAMP_OUT_OF_TOLERANCE|self::BAD_SIGNATURE|self::BAD_PAYLOAD $code
     */
    public function __construct(string $code, string $message)
    {
        parent::__construct($message);
        $this->code = $code;
    }
}
