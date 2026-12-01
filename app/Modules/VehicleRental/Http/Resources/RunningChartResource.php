<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\VehicleRental\Constants\RunningChartFields;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Services\OvertimeCalculator;

final class RunningChartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $facts = $this->resource->only(RunningChartFields::MUTABLE);
        $facts['driver_identity_source'] = $this->driver_identity_source?->value;
        $facts['entry_type'] = $this->entry_type?->value ?? RunningChartEntryType::Combined->value;

        $custTerms = $this->vehicleUse?->customerAgreement?->terms['working_hours'] ?? null;
        $customerBaseline = ($custTerms !== null && trim((string) $custTerms) !== '' && (float) $custTerms > 0)
            ? (string) $custTerms
            : null;

        $ownerTerms = $this->vehicleUse?->ownerAgreement?->terms['working_hours'] ?? null;
        $ownerBaseline = ($ownerTerms !== null && trim((string) $ownerTerms) !== '' && (float) $ownerTerms > 0)
            ? (string) $ownerTerms
            : null;

        if ($this->entry_type === RunningChartEntryType::Owner) {
            $baselineHours = $ownerBaseline ?? OvertimeCalculator::DEFAULT_BASELINE_HOURS;
        } elseif ($this->entry_type === RunningChartEntryType::Customer) {
            $baselineHours = $customerBaseline ?? OvertimeCalculator::DEFAULT_BASELINE_HOURS;
        } else {
            $baselineHours = $customerBaseline ?? $ownerBaseline ?? OvertimeCalculator::DEFAULT_BASELINE_HOURS;
        }

        $calculatedOtMinutes = OvertimeCalculator::calculateOtMinutes($this->starts_at, $this->ends_at, $baselineHours);
        $customerOtMinutes = $customerBaseline !== null
            ? OvertimeCalculator::calculateOtMinutes($this->starts_at, $this->ends_at, $customerBaseline)
            : $calculatedOtMinutes;
        $ownerOtMinutes = $ownerBaseline !== null
            ? OvertimeCalculator::calculateOtMinutes($this->starts_at, $this->ends_at, $ownerBaseline)
            : $calculatedOtMinutes;

        return array_merge($facts, [
            'id' => $this->id,
            'row_version' => $this->row_version,
            'status' => $this->status->value,
            'entry_type' => $this->entry_type?->value ?? RunningChartEntryType::Combined->value,
            'entry_type_label' => $this->entry_type?->label() ?? RunningChartEntryType::Combined->label(),
            'starts_at' => $this->effectiveTimestamp($this->starts_at, $this->starts_at_input),
            'ends_at' => $this->effectiveTimestamp($this->ends_at, $this->ends_at_input),
            'starts_at_input' => $this->starts_at_input,
            'ends_at_input' => $this->ends_at_input,
            'agreed_baseline_hours' => $baselineHours,
            'customer_baseline_hours' => $customerBaseline ?? OvertimeCalculator::DEFAULT_BASELINE_HOURS,
            'owner_baseline_hours' => $ownerBaseline ?? OvertimeCalculator::DEFAULT_BASELINE_HOURS,
            'calculated_ot_minutes' => $calculatedOtMinutes,
            'calculated_customer_ot_minutes' => $customerOtMinutes,
            'calculated_owner_ot_minutes' => $ownerOtMinutes,
            'applies_to_customer' => $this->appliesToCustomer(),
            'applies_to_owner' => $this->appliesToOwner(),
            'total_km' => $this->totalKm(),
            'driver' => $this->driver_identity_source === null ? null : [
                'source' => $this->driver_identity_source->value,
                'employee_id' => $this->driver_employee_id,
                'name' => $this->driver_name_snapshot,
                'reference' => $this->driver_reference_snapshot,
            ],
            'vehicle_use' => ['id' => $this->vehicleUse->id, 'vehicle_label' => $this->vehicleUse->vehicle_label_snapshot, 'version' => $this->vehicle_use_version],
            'corrects_chart' => $this->correctsChart === null ? null : ['id' => $this->correctsChart->id, 'reference' => $this->correctsChart->reference],
            'corrected_by_chart' => $this->relationLoaded('correctedByChart') && $this->correctedByChart !== null ? ['id' => $this->correctedByChart->id, 'reference' => $this->correctedByChart->reference] : null,
            'finalized_at' => $this->finalized_at?->toIso8601String(),
            'reversed_at' => $this->reversed_at?->toIso8601String(),
        ]);
    }

    private function effectiveTimestamp(CarbonImmutable $recorded, ?string $input): string
    {
        if ($input !== null && $recorded->equalTo(CarbonImmutable::parse($input))) {
            return $input;
        }

        return $recorded->toIso8601String();
    }
}
