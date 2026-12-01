<?php

declare(strict_types=1);

namespace Modules\VehicleRental\Services;

use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Enums\AirConditioningMode;
use Modules\VehicleRental\Models\RunningChart;

final class RentalAirConditioningPricing
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @return array{label: string, distance: string, rate: string, amount: string, formula: string}|null */
    public function forChart(RunningChart $chart, array $terms): ?array
    {
        $mode = AirConditioningMode::tryFrom((string) $chart->ac_mode);
        $rateKey = match ($mode) {
            AirConditioningMode::Front => 'front_ac_rate',
            AirConditioningMode::Dual => 'dual_ac_rate',
            default => null,
        };
        if ($rateKey === null || ! isset($terms[$rateKey])) {
            return null;
        }

        $baseline = (string) ($terms['non_ac_rate'] ?? '0');
        if (! $this->math->isPositive($baseline)) {
            $baseline = (string) ($terms['excess_km_rate'] ?? '0');
        }
        $configuredRate = (string) $terms[$rateKey];
        $rate = $this->math->sub($configuredRate, $baseline);
        $distance = (string) ($chart->commercial_km ?? '0');
        $amount = $this->math->mul($distance, $rate);
        if (! $this->math->isPositive($amount)) {
            return null;
        }

        return [
            'label' => 'Air Conditioning Differential ('.$mode->value.') · '.$chart->reference,
            'distance' => $distance,
            'rate' => $rate,
            'amount' => $amount,
            'formula' => "{$distance} km × ({$configuredRate} AC rate − {$baseline} baseline rate)/km",
        ];
    }
}
