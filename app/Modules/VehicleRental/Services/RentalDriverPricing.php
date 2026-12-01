<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Models\Agreement;

final class RentalDriverPricing
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @return array{amount: string, formula: string, days?: int, daily_rate?: string} */
    public function forPeriod(Agreement $agreement, CarbonImmutable $from, CarbonImmutable $until, ?string $quotedRate = null): array
    {
        $rate = $quotedRate ?? (string) ($agreement->terms['driver_rate'] ?? '0');
        $from = $from->startOfDay();
        $end = $until->startOfDay()->addDay();
        if (! $this->math->isPositive($rate)) {
            return ['amount' => '0.000000', 'formula' => ''];
        }
        if ($agreement->basis === RentalBasis::Daily) {
            $days = (int) $from->diffInDays($end);

            return ['amount' => $this->math->mul($rate, $days), 'formula' => "{$days} days × {$rate}/day", 'days' => $days, 'daily_rate' => $rate];
        }

        $total = '0.000000';
        $segments = [];
        for ($cursor = $from; $cursor->lessThan($end); $cursor = $next) {
            $month = $cursor->startOfMonth();
            $next = $month->addMonth()->min($end);
            $days = (int) $cursor->diffInDays($next);
            $denominator = $month->daysInMonth;
            $before = $this->math->div($this->math->mul($rate, (int) $month->diffInDays($cursor)), $denominator);
            $through = $this->math->div($this->math->mul($rate, (int) $month->diffInDays($next)), $denominator);
            $total = $this->math->add($total, $this->math->sub($through, $before));
            $segments[] = $month->format('M Y')." {$days}/{$denominator} days";
        }

        return ['amount' => $total, 'formula' => $rate.'/month × ('.implode(' + ', $segments).')'];
    }
}
