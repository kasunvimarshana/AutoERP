<?php

declare(strict_types=1);

namespace Modules\VehicleRental\Services;

use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\MileagePolicy;
use Modules\VehicleRental\Enums\UsageChargeComponent;
use Modules\VehicleRental\Models\RentalCharge;

final class RentalUsagePricing
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @return array{quantity: string, rate: string, unit: string, formula: string} */
    public function overtime(int $minutes, string $hourlyRate, string $amount): array
    {
        $hours = $this->math->div($minutes, OvertimeCalculator::MINUTES_PER_HOUR);
        $result = [
            'quantity' => $hours,
            'rate' => $hourlyRate,
            'unit' => 'hours',
            'formula' => "{$minutes} minutes × {$hourlyRate}/hour ÷ 60",
        ];
        if ($this->math->compare($this->math->mul($hours, $hourlyRate), $amount) !== 0) {
            $minuteRate = $this->math->div($hourlyRate, OvertimeCalculator::MINUTES_PER_HOUR);
            if ($this->math->compare($this->math->mul($minutes, $minuteRate), $amount) === 0) {
                return array_replace($result, ['quantity' => (string) $minutes, 'rate' => $minuteRate, 'unit' => 'minutes']);
            }
        }

        return $result;
    }

    /** @return array{quantity: string, rate: string, unit: string, formula: string, category: string} */
    public function assessed(RentalCharge $charge): array
    {
        $calculation = $charge->calculation;
        $component = UsageChargeComponent::tryFrom((string) $charge->component);
        $quantity = (string) ($calculation['quantity'] ?? '0');
        $rate = (string) ($calculation['rate'] ?? '0');
        if ($component !== null && $component !== UsageChargeComponent::NightOut) {
            return $this->overtime((int) $quantity, $rate, (string) $charge->amount)
                + ['category' => BillingCycleItemCategory::Overtime->value];
        }

        return match ($charge->component) {
            MileagePolicy::COMPONENT => [
                'quantity' => $kilometres = (string) ($calculation['excess_km'] ?? '0'),
                'rate' => $rate, 'unit' => 'km', 'category' => BillingCycleItemCategory::ExcessKm->value,
                'formula' => "{$kilometres} assessed excess km × {$rate}/km",
            ],
            UsageChargeComponent::NightOut->value => [
                'quantity' => $quantity, 'rate' => $rate, 'unit' => 'nights', 'category' => BillingCycleItemCategory::NightOut->value,
                'formula' => "{$quantity} assessed nights × {$rate}/night",
            ],
            default => [
                'quantity' => '0', 'rate' => '0', 'unit' => '', 'category' => 'usage',
                'formula' => 'Recorded agreement usage assessment.',
            ],
        };
    }
}
