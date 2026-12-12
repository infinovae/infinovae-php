<?php

declare(strict_types=1);

namespace Infinovae;

use Infinovae\Exception\RangeException;

/**
 * An amount as Infinovae keeps it: an integer in minor units at a fixed
 * scale (amounts 2, unit prices 5, quantities 3, rates 4; see `Scale`).
 *
 * Nothing here goes through a float: decimal strings and integers only, so
 * `0.1 + 0.2` never turns into `0.30000000000000004`. An operation that
 * would go past PHP's integer range throws instead of losing digits.
 */
final class Money implements \JsonSerializable, \Stringable
{
    /** More decimals than the scale holds: refused (the default: an amount silently changed is a wrong invoice). */
    public const REJECT = 'reject';
    /** More decimals than the scale holds: halves rounded away from zero, as Infinovae rounds. */
    public const HALF_AWAY = 'half-away';

    private function __construct(
        /** In minor units: `12345` for 123.45 at scale 2. */
        public readonly int $minor,
        public readonly int $scale,
    ) {
        self::checkScale($scale);
    }

    /**
     * From the API's integer: `Money::fromMinor(12345, 2)` is 123.45.
     *
     * @throws RangeException
     */
    public static function fromMinor(int|string $minor, int $scale): self
    {
        return new self(is_int($minor) ? $minor : self::integer($minor), $scale);
    }

    /**
     * From a decimal: `Money::parse('123.45', 2)`. An integer is a number of
     * whole units: `Money::parse(12, 2)` is 12.00. Spaces and `_` are
     * ignored (`'1 234.50'`); the decimal separator is a dot.
     *
     * @param string $rounding What to do with more decimals than the scale holds: `Money::REJECT` or `Money::HALF_AWAY`.
     *
     * @throws RangeException
     */
    public static function parse(string|int $value, int $scale, string $rounding = self::REJECT): self
    {
        self::checkScale($scale);
        if ($rounding !== self::REJECT && $rounding !== self::HALF_AWAY) {
            throw new RangeException("rounding must be Money::REJECT or Money::HALF_AWAY, not \"{$rounding}\"");
        }
        if (is_int($value)) {
            return new self(self::multiply($value, 10 ** $scale), $scale);
        }
        $text = preg_replace('/[\s_\x{00A0}\x{202F}]/u', '', trim($value)) ?? '';
        if (!preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $match) || ($match[2] === '' && ($match[3] ?? '') === '')) {
            throw new RangeException("\"{$value}\" is not a decimal amount (use a dot: \"123.45\")");
        }
        $negative = $match[1] === '-';
        $whole = $match[2] === '' ? '0' : $match[2];
        $decimals = $match[3] ?? '';
        $up = false;
        if (strlen($decimals) > $scale) {
            $extra = substr($decimals, $scale);
            if ($rounding === self::REJECT && preg_match('/[1-9]/', $extra)) {
                throw new RangeException("\"{$value}\" has more than {$scale} decimals");
            }
            // Halves away from zero: only the first digit dropped decides.
            $up = $rounding === self::HALF_AWAY && $extra[0] >= '5';
            $decimals = substr($decimals, 0, $scale);
        }
        $minor = self::integer($whole . str_pad($decimals, $scale, '0'), $value);
        if ($up) {
            $minor = self::add2($minor, 1);
        }
        return new self($negative ? -$minor : $minor, $scale);
    }

    /**
     * An integer in minor units as a decimal string: `formatMinor(12345, 2)`
     * is `"123.45"`. Takes integers of any size as strings.
     *
     * @throws RangeException
     */
    public static function formatMinor(int|string $minor, int $scale): string
    {
        self::checkScale($scale);
        $text = is_int($minor) ? (string) $minor : trim($minor);
        if (!preg_match('/^([+-])?(\d+)$/', $text, $match)) {
            throw new RangeException("\"{$text}\" is not an integer amount in minor units");
        }
        $digits = ltrim($match[2], '0');
        $negative = $match[1] === '-' && $digits !== '';
        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $whole = $scale ? substr($digits, 0, -$scale) : $digits;
        $decimals = $scale ? '.' . substr($digits, -$scale) : '';
        return ($negative ? '-' : '') . $whole . $decimals;
    }

    /** The integer the API takes. */
    public function toMinor(): int
    {
        return $this->minor;
    }

    /** `"123.45"`: a dot, every decimal of the scale, no grouping. */
    public function __toString(): string
    {
        return self::formatMinor($this->minor, $this->scale);
    }

    /**
     * The decimal string, as in `__toString()`. The API takes integers in
     * minor units: send `toMinor()`, not the object.
     */
    public function jsonSerialize(): string
    {
        return (string) $this;
    }

    /**
     * To another scale; going down rounds halves away from zero.
     *
     * @throws RangeException
     */
    public function rescale(int $scale): self
    {
        self::checkScale($scale);
        if ($scale >= $this->scale) {
            return new self(self::multiply($this->minor, 10 ** ($scale - $this->scale)), $scale);
        }
        return new self(self::divideRounded($this->minor, 10 ** ($this->scale - $scale)), $scale);
    }

    /** @throws RangeException */
    public function add(self $other): self
    {
        $scale = max($this->scale, $other->scale);
        return new self(self::add2($this->rescale($scale)->minor, $other->rescale($scale)->minor), $scale);
    }

    /** @throws RangeException */
    public function subtract(self $other): self
    {
        return $this->add($other->negate());
    }

    /** @throws RangeException */
    public function negate(): self
    {
        if ($this->minor === PHP_INT_MIN) {
            throw new RangeException('the amount is too large');
        }
        return new self(-$this->minor, $this->scale);
    }

    /**
     * Multiplied by an integer (a count, not a quantity at a scale).
     *
     * @throws RangeException
     */
    public function times(int $count): self
    {
        return new self(self::multiply($this->minor, $count), $this->scale);
    }

    /**
     * -1, 0 or 1.
     *
     * @return -1|0|1
     *
     * @throws RangeException
     */
    public function compare(self $other): int
    {
        $scale = max($this->scale, $other->scale);
        return $this->rescale($scale)->minor <=> $other->rescale($scale)->minor;
    }

    /** @throws RangeException */
    public function equals(self $other): bool
    {
        return $this->compare($other) === 0;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    /**
     * For people to read, in their language: `format('fr-FR', 'EUR')` gives
     * `1 234,50 €`. Needs the intl extension. The digits are written from the
     * exact decimal, never from a float; with a currency, the amount is
     * rounded (halves away from zero) to the currency's decimals.
     *
     * @throws RangeException
     */
    public function format(?string $locale = null, ?string $currency = null): string
    {
        if (!class_exists(\NumberFormatter::class)) {
            throw new \LogicException('Money::format() needs the intl extension');
        }
        $locale ??= \Locale::getDefault();
        $formatter = new \NumberFormatter($locale, $currency !== null ? \NumberFormatter::CURRENCY : \NumberFormatter::DECIMAL);
        if ($currency !== null) {
            $formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $currency);
            $digits = (int) $formatter->getAttribute(\NumberFormatter::MAX_FRACTION_DIGITS);
        } else {
            $digits = $this->scale;
        }
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $digits);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $digits);
        $amount = $digits === $this->scale ? $this : $this->rescale($digits);
        $absolute = self::formatMinor($amount->minor, $digits);
        $absolute = ltrim($absolute, '-');
        [$whole, $decimals] = $digits ? explode('.', $absolute) : [$absolute, ''];

        // The whole part, an integer, is formatted exactly; the decimals,
        // written as zeros by the formatter, are then put in place.
        $text = $formatter->format((int) $whole, \NumberFormatter::TYPE_INT64);
        if ($text === false) {
            throw new RangeException("cannot format {$this} in {$locale}");
        }
        if ($digits) {
            $separator = $formatter->getSymbol($currency !== null ? \NumberFormatter::MONETARY_SEPARATOR_SYMBOL : \NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
            $digitFormatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
            $digitFormatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);
            $localDigits = [];
            for ($digit = 0; $digit <= 9; $digit++) {
                $localDigits[(string) $digit] = (string) $digitFormatter->format($digit, \NumberFormatter::TYPE_INT32);
            }
            $zeros = $separator . str_repeat($localDigits['0'], $digits);
            $at = strrpos($text, $zeros);
            if ($at === false) {
                throw new RangeException("cannot format {$this} in {$locale}");
            }
            $text = substr($text, 0, $at) . $separator . strtr($decimals, $localDigits) . substr($text, $at + strlen($zeros));
        }
        if ($amount->minor < 0) {
            $positivePrefix = (string) $formatter->getTextAttribute(\NumberFormatter::POSITIVE_PREFIX);
            $positiveSuffix = (string) $formatter->getTextAttribute(\NumberFormatter::POSITIVE_SUFFIX);
            $negativePrefix = (string) $formatter->getTextAttribute(\NumberFormatter::NEGATIVE_PREFIX);
            $negativeSuffix = (string) $formatter->getTextAttribute(\NumberFormatter::NEGATIVE_SUFFIX);
            if (str_starts_with($text, $positivePrefix)) {
                $text = substr($text, strlen($positivePrefix));
            }
            if ($positiveSuffix !== '' && str_ends_with($text, $positiveSuffix)) {
                $text = substr($text, 0, -strlen($positiveSuffix));
            }
            $text = $negativePrefix . $text . $negativeSuffix;
        }
        return $text;
    }

    private static function checkScale(int $scale): void
    {
        if ($scale < 0 || $scale > 18) {
            throw new RangeException("scale must be an integer from 0 to 18, not {$scale}");
        }
    }

    /** A string of digits as an integer, refused past PHP_INT_MAX. */
    private static function integer(string $digits, ?string $original = null): int
    {
        $text = trim($digits);
        if (!preg_match('/^([+-])?(\d+)$/', $text, $match)) {
            throw new RangeException("\"{$text}\" is not an integer amount in minor units");
        }
        $negative = $match[1] === '-';
        $digits = ltrim($match[2], '0');
        $digits = $digits === '' ? '0' : $digits;
        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new RangeException('"' . ($original ?? $text) . '" is too large');
        }
        return $negative ? -(int) $digits : (int) $digits;
    }

    /** `$a * $b`, refused past PHP's integer range (where PHP would turn it into a float). */
    private static function multiply(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($a === PHP_INT_MIN || $b === PHP_INT_MIN || abs($a) > intdiv(PHP_INT_MAX, abs($b))) {
            throw new RangeException('the amount is too large');
        }
        return $a * $b;
    }

    /** `$a + $b`, refused past PHP's integer range. */
    private static function add2(int $a, int $b): int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw new RangeException('the amount is too large');
        }
        return $a + $b;
    }

    /** Halves away from zero, as Infinovae rounds. */
    private static function divideRounded(int $value, int $divisor): int
    {
        $quotient = intdiv($value, $divisor);
        $remainder = abs($value % $divisor);
        if ($remainder * 2 >= $divisor) {
            return $quotient + ($value < 0 ? -1 : 1);
        }
        return $quotient;
    }
}
