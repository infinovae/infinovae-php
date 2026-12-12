<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * A call the library refused before sending it: a missing path parameter,
 * an unknown option, a file it cannot read.
 */
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface
{
}
