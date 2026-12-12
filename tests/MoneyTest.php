<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use Infinovae\Exception\RangeException;
use Infinovae\Money;
use Infinovae\Scale;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function Infinovae\fromMinor;
use function Infinovae\toMinor;

final class MoneyTest extends \PHPUnit\Framework\TestCase
{
    public function testConvertsBothWaysWithoutFloats(): void
    {
        self::assertSame(12345, toMinor('123.45', 2));
        self::assertSame(10, toMinor('0.1', 2));
        self::assertSame(-5, toMinor('-0.05', 2));
        self::assertSame(1200, toMinor('12', 2));
        self::assertSame(50, toMinor('.5', 2));
        self::assertSame(123450, toMinor('1 234.50', 2));
        self::assertSame(123450, toMinor("1\u{202F}234.50", 2));
        self::assertSame(2000, toMinor(2, 3));
        self::assertSame(1250, toMinor('0.0125', Scale::UNIT_PRICE));
        self::assertSame('123.45', fromMinor(12345, 2));
        self::assertSame('-0.05', fromMinor(-5, 2));
        self::assertSame('7', fromMinor(7, 0));
        self::assertSame('0.01250', fromMinor('1250', 5));
        self::assertSame('0.00', fromMinor('-0', 2));
        self::assertSame('1234567890123456789012345678.90', fromMinor('123456789012345678901234567890', 2));
        self::assertSame(PHP_INT_MAX, toMinor((string) PHP_INT_MAX, 0));
    }

    public function testRefusesDecimalsTheScaleCannotHoldUnlessAskedToRound(): void
    {
        self::assertSame(100, toMinor('1.000', 2));
        self::assertSame(101, toMinor('1.005', 2, Money::HALF_AWAY));
        self::assertSame(100, toMinor('1.004', 2, Money::HALF_AWAY));
        self::assertSame(100, toMinor('1.0049999', 2, Money::HALF_AWAY));
        self::assertSame(-101, toMinor('-1.005', 2, Money::HALF_AWAY));
        self::assertSame(100, toMinor('0.995', 2, Money::HALF_AWAY));
        $this->expectException(RangeException::class);
        toMinor('1.005', 2);
    }

    public function testRefusesWhatIsNotAnAmount(): void
    {
        foreach (['', '.', '1,5', 'abc', '1.2.3', '--1', '1e5', '0x10'] as $bad) {
            try {
                toMinor($bad, 2);
                self::fail("accepted \"{$bad}\"");
            } catch (RangeException) {
            }
        }
        foreach ([
            fn () => toMinor('99999999999999999999', 2),
            fn () => toMinor('92233720368547758.08', 2),
            fn () => fromMinor('1.5', 2),
            fn () => fromMinor(1, -1),
            fn () => fromMinor(1, 19),
            fn () => Money::fromMinor('99999999999999999999', 2),
            fn () => Money::fromMinor(PHP_INT_MAX, 2)->add(Money::fromMinor(1, 2)),
            fn () => Money::fromMinor(PHP_INT_MAX, 2)->times(2),
            fn () => Money::fromMinor(PHP_INT_MAX, 2)->rescale(3),
            fn () => Money::fromMinor(PHP_INT_MIN, 2)->negate(),
            fn () => Money::parse('1', 2, 'banker'),
        ] as $i => $call) {
            try {
                $call();
                self::fail("case {$i} accepted");
            } catch (RangeException) {
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testKeepsAmountsExact(): void
    {
        $price = Money::fromMinor(12345, 2);
        self::assertSame('123.45', (string) $price);
        self::assertSame(12345, $price->toMinor());
        self::assertSame('{"price":"123.45"}', json_encode(['price' => $price]));
        self::assertSame('0.30', (string) Money::parse('0.10', 2)->add(Money::parse('0.20', 2)));
        self::assertSame('-0.01', (string) Money::parse('10', 2)->subtract(Money::parse('10.01', 2)));
        self::assertSame('4.50', (string) Money::parse('1.5', 2)->times(3));
        self::assertSame('1.00001', (string) Money::parse('1', 2)->add(Money::parse('0.00001', 5)));
    }

    public function testRescalesWithCommercialRounding(): void
    {
        self::assertSame('0.01', (string) Money::parse('0.01250', 5)->rescale(2));
        self::assertSame('0.02', (string) Money::parse('0.01500', 5)->rescale(2));
        self::assertSame('-0.02', (string) Money::parse('-0.01500', 5)->rescale(2));
        self::assertSame(20000, Money::parse('2', 2)->rescale(4)->toMinor());
    }

    public function testCompares(): void
    {
        $a = Money::parse('1.00', 2);
        self::assertTrue($a->equals(Money::parse('1', 4)));
        self::assertSame(-1, $a->compare(Money::parse('1.01', 2)));
        self::assertSame(1, $a->compare(Money::parse('0.99', 2)));
        self::assertTrue(Money::parse('-1', 2)->isNegative());
        self::assertTrue(Money::fromMinor(0, 2)->isZero());
    }

    #[RequiresPhpExtension('intl')]
    public function testFormatsForPeopleExactly(): void
    {
        self::assertSame('$1,234.50', Money::parse('1234.5', 2)->format('en-US', 'USD'));
        self::assertSame('1 234,50 €', preg_replace('/\s/u', ' ', Money::parse('1234.5', 2)->format('fr-FR', 'EUR')));
        self::assertSame('-1 234,50 €', preg_replace('/\s/u', ' ', Money::parse('-1234.5', 2)->format('fr-FR', 'EUR')));
        self::assertSame('-$0.50', Money::parse('-0.5', 2)->format('en-US', 'USD'));
        self::assertSame('0.01250', Money::parse('0.01250', 5)->format('en-US'));
        // With a currency: rounded to its decimals, halves away from zero.
        self::assertSame('$0.02', Money::parse('0.01500', 5)->format('en-US', 'USD'));
        self::assertSame('¥1,235', Money::parse('1234.5', 2)->format('en-US', 'JPY'));
        // Past what a float holds: still every digit.
        self::assertSame('12,345,678,901,234,567.89', Money::parse('12345678901234567.89', 2)->format('en-US'));
        // Digits of the language.
        self::assertStringContainsString('١٬٢٣٤٫٥٠', Money::parse('1234.5', 2)->format('ar-EG', 'EGP'));
    }
}
