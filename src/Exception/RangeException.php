<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * An amount that is not one, has more decimals than its scale holds, or is
 * too large for an integer.
 */
class RangeException extends \RangeException implements ExceptionInterface
{
}
