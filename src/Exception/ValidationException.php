<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * 400 with field errors (`request.validation_failed`): see `errors`.
 */
class ValidationException extends BadRequestException
{
}
