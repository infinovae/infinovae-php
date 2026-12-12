<?php

declare(strict_types=1);

namespace Infinovae;

if (!function_exists('Infinovae\toMinor')) {
    /**
     * A decimal amount in minor units, as the API takes it:
     * `toMinor('123.45', 2)` is `12345`. Never through a float.
     *
     * @param string $rounding What to do with more decimals than the scale holds: `Money::REJECT` or `Money::HALF_AWAY`.
     *
     * @throws Exception\RangeException
     */
    function toMinor(string|int $value, int $scale, string $rounding = Money::REJECT): int
    {
        return Money::parse($value, $scale, $rounding)->toMinor();
    }
}

if (!function_exists('Infinovae\fromMinor')) {
    /**
     * An amount in minor units as a decimal string, as the API gives it:
     * `fromMinor(12345, 2)` is `"123.45"`. Takes integers of any size as strings.
     *
     * @throws Exception\RangeException
     */
    function fromMinor(int|string $minor, int $scale): string
    {
        return Money::formatMinor($minor, $scale);
    }
}
