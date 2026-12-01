<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Services;

use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;

final class AmountInWordsService
{
    public function __construct(
        private readonly ?DecimalMath $math = null,
        private readonly ?CurrencyDirectoryInterface $currencies = null,
    ) {}

    private const SMALL = [
        0 => 'zero',
        1 => 'one',
        2 => 'two',
        3 => 'three',
        4 => 'four',
        5 => 'five',
        6 => 'six',
        7 => 'seven',
        8 => 'eight',
        9 => 'nine',
        10 => 'ten',
        11 => 'eleven',
        12 => 'twelve',
        13 => 'thirteen',
        14 => 'fourteen',
        15 => 'fifteen',
        16 => 'sixteen',
        17 => 'seventeen',
        18 => 'eighteen',
        19 => 'nineteen',
    ];

    private const TENS = [
        2 => 'twenty',
        3 => 'thirty',
        4 => 'forty',
        5 => 'fifty',
        6 => 'sixty',
        7 => 'seventy',
        8 => 'eighty',
        9 => 'ninety',
    ];

    private const SCALES = ['', 'thousand', 'million', 'billion', 'trillion', 'quadrillion', 'quintillion'];

    public function convert(string $amount, ?string $currency = null, ?int $decimalPlaces = null): string
    {
        $normalized = trim(str_replace(',', '', $amount));
        if (! preg_match('/^-?\d+(?:\.\d+)?$/', $normalized)) {
            throw new InvalidArgumentException('Amount must be a decimal value.');
        }

        $code = strtoupper(trim((string) $currency));
        $places = $decimalPlaces ?? $this->decimalPlaces($code);

        $math = $this->math ?? new DecimalMath;
        $rounded = $math->round($normalized, $places);
        $negative = $math->isNegative($rounded);
        $absolute = $negative ? substr($rounded, 1) : $rounded;

        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        $whole = ltrim($whole, '0');
        $wholeFormatted = ucwords($this->wholeNumberWords($whole === '' ? '0' : $whole), " \t\r\n\f\v-");
        $prefix = $negative ? 'Minus ' : '';

        if ($places === 0) {
            return $prefix.$wholeFormatted.' Only';
        }

        $fractionDigits = str_pad(substr($fraction, 0, $places), $places, '0');
        $minorValue = (int) $fractionDigits;

        if ($minorValue === 0) {
            return $prefix.$wholeFormatted.' Only';
        }

        if ($places === 2) {
            $minorWords = ucwords($this->underThousandWords($minorValue), " \t\r\n\f\v-").($minorValue === 1 ? ' Cent' : ' Cents');
        } elseif ($places === 3 && in_array($code, ['KWD', 'BHD', 'IQD', 'JOD'], true)) {
            $minorWords = ucwords($this->underThousandWords($minorValue), " \t\r\n\f\v-").' Fils';
        } elseif ($places === 3 && $code === 'OMR') {
            $minorWords = ucwords($this->underThousandWords($minorValue), " \t\r\n\f\v-").' Baisa';
        } else {
            $denominator = bcpow('10', (string) $places);
            $minorWords = $fractionDigits.'/'.$denominator;
        }

        return $prefix.$wholeFormatted.' and '.$minorWords.' Only';
    }

    public function decimalPlaces(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));
        $record = $code === '' ? null : $this->currencies?->findByCode($code);

        return $record['decimal_places'] ?? match ($code) {
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            'CLF', 'UYW' => 4,
            default => 2,
        };
    }

    private function wholeNumberWords(string $number): string
    {
        if ($number === '0') {
            return self::SMALL[0];
        }

        $groups = array_reverse(str_split(str_pad($number, (int) ceil(strlen($number) / 3) * 3, '0', STR_PAD_LEFT), 3));
        if (count($groups) > count(self::SCALES)) {
            throw new InvalidArgumentException('Amount is too large to convert to words.');
        }

        $parts = [];
        foreach ($groups as $index => $group) {
            $value = (int) $group;
            if ($value === 0) {
                continue;
            }

            $part = $this->underThousandWords($value);
            if (self::SCALES[$index] !== '') {
                $part .= ' '.self::SCALES[$index];
            }
            array_unshift($parts, $part);
        }

        return implode(' ', $parts);
    }

    private function underThousandWords(int $number): string
    {
        $parts = [];
        if ($number >= 100) {
            $parts[] = self::SMALL[intdiv($number, 100)].' hundred';
            $number %= 100;
        }

        if ($number >= 20) {
            $parts[] = self::TENS[intdiv($number, 10)].($number % 10 > 0 ? '-'.self::SMALL[$number % 10] : '');
        } elseif ($number > 0) {
            $parts[] = self::SMALL[$number];
        }

        return implode(' ', $parts);
    }
}
