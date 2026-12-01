<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Unit\Payment;

use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Payment\Services\AmountInWordsService;
use PHPUnit\Framework\TestCase;

final class AmountInWordsServiceTest extends TestCase
{
    private AmountInWordsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new AmountInWordsService(new DecimalMath);
    }

    public function test_it_converts_zero_amount(): void
    {
        self::assertSame('Zero Only', $this->service->convert('0', 'USD'));
        self::assertSame('Zero Only', $this->service->convert('0.000000', 'LKR'));
    }

    public function test_it_converts_standard_two_decimal_currency(): void
    {
        self::assertSame('Twelve Thousand Five Hundred Only', $this->service->convert('12500.000000', 'LKR'));
        self::assertSame('Twelve Thousand Five Hundred and Fifty Cents Only', $this->service->convert('12500.500000', 'USD'));
    }

    public function test_it_rounds_cents_using_exact_half_up_math(): void
    {
        // 10.499 rounds up to 10.50 (fifty cents)
        self::assertSame('Ten and Fifty Cents Only', $this->service->convert('10.499', 'USD'));

        // 10.494 rounds down to 10.49 (forty-nine cents)
        self::assertSame('Ten and Forty-Nine Cents Only', $this->service->convert('10.494', 'USD'));

        // 10.999 rounds up to 11.00 (Eleven Only, no remaining cents)
        self::assertSame('Eleven Only', $this->service->convert('10.999', 'USD'));
    }

    public function test_it_converts_zero_decimal_currencies(): void
    {
        self::assertSame('Five Hundred Only', $this->service->convert('500.000000', 'JPY'));
        // 499.6 JPY rounds to 500
        self::assertSame('Five Hundred Only', $this->service->convert('499.600000', 'JPY'));
        // 500.6 JPY rounds to 501
        self::assertSame('Five Hundred One Only', $this->service->convert('500.600000', 'JPY'));
        self::assertSame('One Million Only', $this->service->convert('1000000', 'KRW'));
    }

    public function test_it_converts_three_decimal_currencies(): void
    {
        self::assertSame('One and Two Hundred Fifty Fils Only', $this->service->convert('1.250000', 'KWD'));
        self::assertSame('Ten and Five Hundred Fils Only', $this->service->convert('10.500000', 'BHD'));
        self::assertSame('Twenty and Seven Hundred Fifty Baisa Only', $this->service->convert('20.750000', 'OMR'));
    }

    public function test_it_supports_explicit_decimal_places(): void
    {
        self::assertSame('Ten and 500/1000 Only', $this->service->convert('10.500000', 'EUR', 3));
        self::assertSame('Ten Only', $this->service->convert('10.490000', 'USD', 0));
        self::assertSame('Ten and 5000/10000 Only', $this->service->convert('10.500000', 'CLF', 4));
    }

    public function test_it_supports_negative_amounts(): void
    {
        self::assertSame('Minus Ten and Fifty Cents Only', $this->service->convert('-10.50', 'USD'));
        self::assertSame('Minus Five Hundred Only', $this->service->convert('-500', 'JPY'));
    }

    public function test_it_rejects_invalid_decimal_strings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->convert('invalid-number', 'USD');
    }
}
