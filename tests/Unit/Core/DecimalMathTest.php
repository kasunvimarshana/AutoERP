<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Unit\Core;

use InvalidArgumentException;
use Modules\Core\Enums\RoundingMode;
use Modules\Core\Services\DecimalMath;
use PHPUnit\Framework\TestCase;

final class DecimalMathTest extends TestCase
{
    private DecimalMath $math;

    protected function setUp(): void
    {
        parent::setUp();
        $this->math = new DecimalMath;
    }

    public function test_it_performs_exact_base_ten_arithmetic_without_float_conversion(): void
    {
        self::assertSame('0.300000', $this->math->add('0.100000', '0.200000'));
        self::assertSame('9.999999', $this->math->sub('10.000000', '0.000001'));
        self::assertSame('13132.875000', $this->math->mul('10.500000', '1250.750000'));
        self::assertSame('3.333333', $this->math->div('10', '3'));
    }

    public function test_arithmetic_does_not_truncate_operands_before_calculation(): void
    {
        self::assertSame('1000000.900000', $this->math->mul('1.0000009', '1000000'));
    }

    public function test_it_normalizes_plain_decimal_strings_and_negative_zero(): void
    {
        self::assertSame('12.340000', $this->math->normalize('00012.34'));
        self::assertSame('0.000000', $this->math->normalize('-0.000000'));
        self::assertSame('-12.340000', $this->math->normalize('-0012.34'));
        self::assertSame('12.340000', $this->math->normalize('12.3400000'));
    }

    public function test_it_rejects_silent_precision_loss(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->math->normalize('1.0000001');
    }

    public function test_it_rejects_scientific_notation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->math->normalize('1e3');
    }

    public function test_it_rejects_division_by_exact_zero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->math->div('1', '0.000000000000000000');
    }

    public function test_it_evaluates_numeric_polarity_correctly(): void
    {
        self::assertTrue($this->math->isPositive('0.000001'));
        self::assertFalse($this->math->isPositive('0.000000'));
        self::assertFalse($this->math->isPositive('-0.000001'));

        self::assertTrue($this->math->isZero('0.000000'));
        self::assertFalse($this->math->isZero('0.000001'));

        self::assertTrue($this->math->isNegative('-0.000001'));
        self::assertFalse($this->math->isNegative('0.000000'));
    }

    public function test_it_computes_absolute_value_exact(): void
    {
        self::assertSame('123.456', $this->math->abs('-123.456000'));
        self::assertSame('123.456', $this->math->abs('123.456000'));
        self::assertSame('123.456000', $this->math->abs('-123.456000', 6));
        self::assertSame('0', $this->math->abs('-0'));
        self::assertSame('0', $this->math->abs('0'));
    }

    public function test_it_rounds_half_up_by_default(): void
    {
        self::assertSame('1.26', $this->math->round('1.255', 2));
        self::assertSame('1.25', $this->math->round('1.254', 2));
        self::assertSame('-1.26', $this->math->round('-1.255', 2));
        self::assertSame('-1.25', $this->math->round('-1.254', 2));
        self::assertSame('10.00', $this->math->round('9.999', 2));
        self::assertSame('0.00', $this->math->round('-0.001', 2));
        self::assertSame('100.00', $this->math->round('100', 2));
    }

    public function test_it_rounds_to_zero_decimal_places(): void
    {
        self::assertSame('124', $this->math->round('123.5', 0));
        self::assertSame('123', $this->math->round('123.49', 0));
        self::assertSame('-124', $this->math->round('-123.5', 0));
        self::assertSame('-123', $this->math->round('-123.49', 0));
    }

    public function test_it_rounds_half_even_bankers_rounding(): void
    {
        // Exact half: rounds to nearest even
        self::assertSame('1.24', $this->math->round('1.245', 2, RoundingMode::HalfEven));
        self::assertSame('1.26', $this->math->round('1.255', 2, RoundingMode::HalfEven));
        self::assertSame('2', $this->math->round('2.5', 0, RoundingMode::HalfEven));
        self::assertSame('4', $this->math->round('3.5', 0, RoundingMode::HalfEven));

        // Slightly above half: rounds up regardless of parity
        self::assertSame('1.25', $this->math->round('1.24500000000001', 2, RoundingMode::HalfEven));
    }

    public function test_it_rounds_half_down(): void
    {
        self::assertSame('1.25', $this->math->round('1.255', 2, RoundingMode::HalfDown));
        self::assertSame('1.26', $this->math->round('1.255000001', 2, RoundingMode::HalfDown));
    }

    public function test_it_rounds_ceil_and_floor(): void
    {
        self::assertSame('1.26', $this->math->round('1.251', 2, RoundingMode::Ceil));
        self::assertSame('-1.25', $this->math->round('-1.259', 2, RoundingMode::Ceil));

        self::assertSame('1.25', $this->math->round('1.259', 2, RoundingMode::Floor));
        self::assertSame('-1.26', $this->math->round('-1.251', 2, RoundingMode::Floor));
    }

    public function test_it_truncates(): void
    {
        self::assertSame('1.25', $this->math->round('1.259999', 2, RoundingMode::Truncate));
        self::assertSame('-1.25', $this->math->round('-1.259999', 2, RoundingMode::Truncate));
    }

    public function test_it_accepts_php_native_rounding_constants(): void
    {
        self::assertSame('1.26', $this->math->round('1.255', 2, PHP_ROUND_HALF_UP));
        self::assertSame('1.25', $this->math->round('1.255', 2, PHP_ROUND_HALF_DOWN));
        self::assertSame('1.24', $this->math->round('1.245', 2, PHP_ROUND_HALF_EVEN));
    }

    public function test_it_accepts_flexible_rounding_mode_strings(): void
    {
        self::assertSame('1.26', $this->math->round('1.255', 2, 'HalfUp'));
        self::assertSame('1.26', $this->math->round('1.255', 2, 'half_up'));
        self::assertSame('1.26', $this->math->round('1.255', 2, 'half-up'));
        self::assertSame('1.25', $this->math->round('1.255', 2, 'halfdown'));
        self::assertSame('1.24', $this->math->round('1.245', 2, 'bankers'));
        self::assertSame('1.26', $this->math->round('1.251', 2, 'ceiling'));
        self::assertSame('1.25', $this->math->round('1.259', 2, 'floor'));
        self::assertSame('1.25', $this->math->round('1.259', 2, 'trunc'));
    }

    public function test_it_rounds_to_currency_precision(): void
    {
        // 0 Decimals (e.g. JPY)
        self::assertSame('500', $this->math->roundToCurrency('499.60', 0));
        // 3 Decimals (e.g. KWD)
        self::assertSame('1.250', $this->math->roundToCurrency('1.2504', 3));
        self::assertSame('1.251', $this->math->roundToCurrency('1.2506', 3));
        // 2 Decimals (e.g. USD, LKR)
        self::assertSame('10.50', $this->math->roundToCurrency('10.499', 2));
    }
}
