<?php

declare(strict_types=1);

namespace Infinovae;

/**
 * The scales Infinovae keeps numbers at: an amount of 12.34 is `1234` at
 * scale 2. The contract marks such fields `x-money` / `x-quantity`, and the
 * generated documentation names them.
 */
final class Scale
{
    public const AMOUNT = 2;
    public const UNIT_PRICE = 5;
    public const QUANTITY = 3;
    public const RATE = 4;

    private function __construct()
    {
    }
}
