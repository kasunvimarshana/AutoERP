<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Models\RunningChart;

final class RentalReportDistance
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @param iterable<RunningChart> $charts */
    public function total(iterable $charts): string
    {
        $trips = [];
        foreach ($charts as $chart) {
            $distance = $chart->commercial_km;
            if ($distance === null && $chart->start_odometer !== null && $chart->end_odometer !== null) {
                $distance = $this->math->sub($chart->end_odometer, $chart->start_odometer, 3);
            }
            if ($distance === null || $this->math->isNegative($distance, 3)) {
                continue;
            }

            // A trip may have concurrent customer and owner Running Charts.
            $key = $chart->starts_at->getTimestamp().':'.$chart->ends_at->getTimestamp();
            $priority = match ($chart->entry_type) {
                RunningChartEntryType::Combined => 3,
                RunningChartEntryType::Customer => 2,
                default => 1,
            };
            if ($priority > ($trips[$key]['priority'] ?? 0)) {
                $trips[$key] = ['priority' => $priority, 'distance' => $distance];
            }
        }

        return $this->math->sum(array_column($trips, 'distance'), 3);
    }
}
