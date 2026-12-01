<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Core\Services;

use InvalidArgumentException;
use Modules\Core\Enums\RoundingMode;
use RuntimeException;

/**
 * Exact base-10 arithmetic for persisted DECIMAL values and API decimal strings.
 *
 * Inputs and outputs are plain decimal strings. Binary floating-point values,
 * scientific notation and silent precision loss are intentionally unsupported.
 * Arithmetic methods quantize their result to the requested scale using BCMath's
 * truncation semantics; business-specific rounding belongs to the owning module.
 */
final class DecimalMath
{
    public const SCALE = 6;

    public const MAX_SCALE = 18;

    public const MAX_INTEGER_DIGITS = 38;

    private const DECIMAL_PATTERN = '/^-?\d+(?:\.\d+)?$/D';

    public function __construct()
    {
        if (! extension_loaded('bcmath')) {
            throw new RuntimeException('The BCMath PHP extension is required for exact decimal arithmetic.');
        }
    }

    /**
     * Returns a fixed-scale decimal without discarding non-zero precision.
     */
    public function normalize(int|string $value, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);
        $canonical = $this->canonical($value);
        $negative = str_starts_with($canonical, '-');
        $unsigned = $negative ? substr($canonical, 1) : $canonical;
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');

        if (strlen($fraction) > $scale) {
            $discarded = substr($fraction, $scale);
            if (trim($discarded, '0') !== '') {
                throw new InvalidArgumentException(sprintf(
                    'Decimal value exceeds the supported scale of %d without an explicit rounding rule.',
                    $scale,
                ));
            }

            $fraction = substr($fraction, 0, $scale);
        }

        $fraction = str_pad($fraction, $scale, '0');
        $normalized = $scale === 0 ? $whole : $whole.'.'.$fraction;

        return $negative && ! $this->isExactlyZero($normalized) ? '-'.$normalized : $normalized;
    }

    public function add(int|string $left, int|string $right, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);

        return $this->normalize(
            bcadd($this->canonical($left), $this->canonical($right), $scale),
            $scale,
        );
    }

    public function sub(int|string $left, int|string $right, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);

        return $this->normalize(
            bcsub($this->canonical($left), $this->canonical($right), $scale),
            $scale,
        );
    }

    public function mul(int|string $left, int|string $right, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);

        return $this->normalize(
            bcmul($this->canonical($left), $this->canonical($right), $scale),
            $scale,
        );
    }

    public function div(int|string $left, int|string $right, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);
        $right = $this->canonical($right);

        if ($this->isExactlyZero($right)) {
            throw new InvalidArgumentException('Cannot divide by zero.');
        }

        return $this->normalize(
            bcdiv($this->canonical($left), $right, $scale),
            $scale,
        );
    }

    public function compare(int|string $left, int|string $right, int $scale = self::SCALE): int
    {
        $this->assertScale($scale);

        return bccomp($this->canonical($left), $this->canonical($right), $scale);
    }

    public function isNegative(int|string $value, int $scale = self::SCALE): bool
    {
        return $this->compare($value, '0', $scale) < 0;
    }

    public function isPositive(int|string $value, int $scale = self::SCALE): bool
    {
        return $this->compare($value, '0', $scale) > 0;
    }

    public function isZero(int|string $value, int $scale = self::SCALE): bool
    {
        return $this->compare($value, '0', $scale) === 0;
    }

    public function format(int|string $value, int $scale): string
    {
        $rounded = $this->round($value, $scale);
        [$whole, $fraction] = array_pad(explode('.', $rounded, 2), 2, null);
        $grouped = preg_replace('/(?<=\d)(?=(\d{3})+$)/', ',', $whole);

        return $grouped.($fraction === null ? '' : '.'.$fraction);
    }

    public function abs(int|string $value, ?int $scale = null): string
    {
        $canonical = $this->canonical($value);
        $absolute = str_starts_with($canonical, '-') ? substr($canonical, 1) : $canonical;

        return $scale !== null ? $this->normalize($absolute, $scale) : $absolute;
    }

    /**
     * Exact string-based decimal rounding without binary floating-point conversion.
     */
    public function round(
        int|string $value,
        int $scale = 2,
        RoundingMode|string|int $mode = RoundingMode::HalfUp,
    ): string {
        $this->assertScale($scale);
        $canonical = $this->canonical($value);
        $negative = str_starts_with($canonical, '-');
        $unsigned = $negative ? substr($canonical, 1) : $canonical;
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');

        if (strlen($fraction) <= $scale) {
            $fraction = str_pad($fraction, $scale, '0');
            $normalized = $scale === 0 ? $whole : $whole.'.'.$fraction;

            return $negative && ! $this->isExactlyZero($normalized) ? '-'.$normalized : $normalized;
        }

        $resolvedMode = match (true) {
            $mode instanceof RoundingMode => $mode,
            is_int($mode) => match ($mode) {
                PHP_ROUND_HALF_UP => RoundingMode::HalfUp,
                PHP_ROUND_HALF_DOWN => RoundingMode::HalfDown,
                PHP_ROUND_HALF_EVEN => RoundingMode::HalfEven,
                default => throw new InvalidArgumentException("Unsupported rounding mode constant: {$mode}"),
            },
            is_string($mode) => match (strtolower(trim($mode))) {
                'half_up', 'halfup', 'half-up' => RoundingMode::HalfUp,
                'half_down', 'halfdown', 'half-down' => RoundingMode::HalfDown,
                'half_even', 'halfeven', 'half-even', 'bankers' => RoundingMode::HalfEven,
                'ceil', 'ceiling' => RoundingMode::Ceil,
                'floor' => RoundingMode::Floor,
                'truncate', 'trunc' => RoundingMode::Truncate,
                default => RoundingMode::tryFrom(strtolower(trim($mode)))
                    ?? throw new InvalidArgumentException("Unsupported rounding mode string: {$mode}"),
            },
        };

        if ($resolvedMode === RoundingMode::Truncate) {
            $fraction = substr($fraction, 0, $scale);
            $fraction = str_pad($fraction, $scale, '0');
            $normalized = $scale === 0 ? $whole : $whole.'.'.$fraction;

            return $negative && ! $this->isExactlyZero($normalized) ? '-'.$normalized : $normalized;
        }

        $targetFraction = substr($fraction, 0, $scale);
        $nextDigit = (int) $fraction[$scale];
        $remainder = substr($fraction, $scale + 1);
        $hasRemainder = trim($remainder, '0') !== '';

        $increment = false;

        switch ($resolvedMode) {
            case RoundingMode::HalfUp:
                $increment = $nextDigit >= 5;
                break;

            case RoundingMode::HalfDown:
                $increment = $nextDigit > 5 || ($nextDigit === 5 && $hasRemainder);
                break;

            case RoundingMode::HalfEven:
                if ($nextDigit > 5 || ($nextDigit === 5 && $hasRemainder)) {
                    $increment = true;
                } elseif ($nextDigit === 5) {
                    $lastDigitChar = $scale > 0
                        ? ($targetFraction !== '' ? $targetFraction[strlen($targetFraction) - 1] : '0')
                        : ($whole !== '' ? $whole[strlen($whole) - 1] : '0');
                    $lastDigit = (int) $lastDigitChar;
                    $increment = ($lastDigit % 2) !== 0;
                }
                break;

            case RoundingMode::Ceil:
                $hasDiscarded = $nextDigit > 0 || $hasRemainder;
                $increment = ! $negative && $hasDiscarded;
                break;

            case RoundingMode::Floor:
                $hasDiscarded = $nextDigit > 0 || $hasRemainder;
                $increment = $negative && $hasDiscarded;
                break;
        }

        $base = $scale === 0 ? $whole : $whole.($targetFraction === '' ? '' : '.'.$targetFraction);
        if ($increment) {
            $step = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
            $base = bcadd($base, $step, $scale);
        } else {
            $base = $this->normalize($base, $scale);
        }

        return $negative && ! $this->isExactlyZero($base) ? '-'.$base : $base;
    }

    /**
     * Quantizes an amount to currency decimal places using standard accounting rounding.
     */
    public function roundToCurrency(
        int|string $value,
        int $decimalPlaces,
        RoundingMode|string|int $mode = RoundingMode::HalfUp,
    ): string {
        return $this->round($value, $decimalPlaces, $mode);
    }

    /**
     * @param  iterable<int|string>  $values
     */
    public function sum(iterable $values, int $scale = self::SCALE): string
    {
        $this->assertScale($scale);
        $total = $this->normalize('0', $scale);

        foreach ($values as $value) {
            $total = $this->add($total, $value, $scale);
        }

        return $total;
    }

    private function canonical(int|string $value): string
    {
        $normalized = trim((string) $value);
        if ($normalized === '' || preg_match(self::DECIMAL_PATTERN, $normalized) !== 1) {
            throw new InvalidArgumentException('Decimal values must be plain integer or decimal strings.');
        }

        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');

        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($fraction, '0');

        if (strlen($whole) > self::MAX_INTEGER_DIGITS || strlen($fraction) > self::MAX_SCALE) {
            throw new InvalidArgumentException(sprintf(
                'Decimal values support at most %d integer digits and %d fractional digits.',
                self::MAX_INTEGER_DIGITS,
                self::MAX_SCALE,
            ));
        }

        $canonical = $fraction === '' ? $whole : $whole.'.'.$fraction;

        return $negative && ! $this->isExactlyZero($canonical) ? '-'.$canonical : $canonical;
    }

    private function assertScale(int $scale): void
    {
        if ($scale < 0 || $scale > self::MAX_SCALE) {
            throw new InvalidArgumentException(sprintf(
                'Decimal scale must be between 0 and %d.',
                self::MAX_SCALE,
            ));
        }
    }

    private function isExactlyZero(string $value): bool
    {
        return trim(str_replace(['-', '.', '0'], '', $value)) === '';
    }
}
