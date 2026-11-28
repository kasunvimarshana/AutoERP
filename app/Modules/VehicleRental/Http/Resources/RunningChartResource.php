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

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\VehicleRental\Constants\RunningChartFields;
use Modules\VehicleRental\Services\OvertimeCalculator;

final class RunningChartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $facts = $this->resource->only(RunningChartFields::MUTABLE);
        $facts['driver_identity_source'] = $this->driver_identity_source?->value;

        $rawBaseline = $this->vehicleUse?->customerAgreement?->terms['working_hours']
            ?? $this->vehicleUse?->ownerAgreement?->terms['working_hours'];
        $baselineHours = ($rawBaseline !== null && trim((string) $rawBaseline) !== '' && (float) $rawBaseline > 0)
            ? $rawBaseline
            : OvertimeCalculator::DEFAULT_BASELINE_HOURS;
        $calculatedOtMinutes = OvertimeCalculator::calculateOtMinutes($this->starts_at, $this->ends_at, $baselineHours);

        return array_merge($facts, [
            'id' => $this->id,
            'row_version' => $this->row_version,
            'status' => $this->status->value,
            'starts_at' => $this->starts_at_input,
            'ends_at' => $this->ends_at_input,
            'agreed_baseline_hours' => $baselineHours,
            'calculated_ot_minutes' => $calculatedOtMinutes,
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
}
