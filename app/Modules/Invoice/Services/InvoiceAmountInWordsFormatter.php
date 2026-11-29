<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Services;

use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;

final class InvoiceAmountInWordsFormatter
{
    private const DEFAULT_SCALE = 2;

    /** @var array<int, string> */
    private const SMALL = [
        0 => 'Zero', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five',
        6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine', 10 => 'Ten', 11 => 'Eleven',
        12 => 'Twelve', 13 => 'Thirteen', 14 => 'Fourteen', 15 => 'Fifteen', 16 => 'Sixteen',
        17 => 'Seventeen', 18 => 'Eighteen', 19 => 'Nineteen',
    ];

    /** @var array<int, string> */
    private const TENS = [
        20 => 'Twenty', 30 => 'Thirty', 40 => 'Forty', 50 => 'Fifty',
        60 => 'Sixty', 70 => 'Seventy', 80 => 'Eighty', 90 => 'Ninety',
    ];

    /** @var array<int, string> */
    private const GROUPS = ['', 'Thousand', 'Million', 'Billion', 'Trillion', 'Quadrillion'];

    public function __construct(
        private readonly ?DecimalMath $math = null,
        private readonly ?CurrencyDirectoryInterface $currencies = null,
    ) {}

    public function format(mixed $amount, ?string $currencyCode, ?int $decimalPlaces = null): string
    {
        $decimal = trim((string) $amount);
        if (preg_match('/^-?\d+(?:\.\d+)?$/D', $decimal) !== 1) {
            throw new InvalidArgumentException('Invoice total must be a plain decimal value.');
        }

        $currency = strtoupper(trim((string) $currencyCode));
        $scale = $decimalPlaces ?? $this->resolveScale($currency);
        $math = $this->math ?? new DecimalMath;

        $rounded = $math->round($decimal, $scale);
        $negative = $math->isNegative($rounded);
        $absolute = $negative ? substr($rounded, 1) : $rounded;
        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 18) {
            throw new InvalidArgumentException('Invoice total is too large to format in words.');
        }

        $prefix = $currency === '' ? '' : $currency.' ';
        $words = ($negative ? 'Minus ' : '').$this->wholeNumber($whole);

        if ($scale === 0) {
            return $prefix.$words.' Only';
        }

        $minor = str_pad(substr($fraction, 0, $scale), $scale, '0');
        $denominator = bcpow('10', (string) $scale);

        return $prefix.$words.' and '.$minor.'/'.$denominator.' Only';
    }

    private function resolveScale(string $currency): int
    {
        if ($currency === '') {
            return self::DEFAULT_SCALE;
        }

        if ($this->currencies !== null) {
            return $this->currencies->getDecimalPlaces(code: $currency);
        }

        return match ($currency) {
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            'CLF', 'UYW' => 4,
            default => self::DEFAULT_SCALE,
        };
    }

    private function wholeNumber(string $digits): string
    {
        if ($digits === '0') {
            return self::SMALL[0];
        }

        $groups = [];
        while ($digits !== '') {
            $groups[] = (int) substr($digits, -3);
            $digits = substr($digits, 0, max(0, strlen($digits) - 3));
        }

        $parts = [];
        for ($index = count($groups) - 1; $index >= 0; $index--) {
            $value = $groups[$index];
            if ($value === 0) {
                continue;
            }
            $part = $this->underThousand($value);
            $group = self::GROUPS[$index] ?? null;
            if ($group === null) {
                throw new InvalidArgumentException('Invoice total is too large to format in words.');
            }
            $parts[] = trim($part.' '.$group);
        }

        return implode(' ', $parts);
    }

    private function underThousand(int $value): string
    {
        $parts = [];
        if ($value >= 100) {
            $parts[] = self::SMALL[intdiv($value, 100)].' Hundred';
            $value %= 100;
        }
        if ($value >= 20) {
            $tens = intdiv($value, 10) * 10;
            $parts[] = self::TENS[$tens].($value % 10 === 0 ? '' : '-'.self::SMALL[$value % 10]);
        } elseif ($value > 0) {
            $parts[] = self::SMALL[$value];
        }

        return implode(' ', $parts);
    }
}
