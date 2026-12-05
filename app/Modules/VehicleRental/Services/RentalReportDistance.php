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
    public const SCALE = 6;

    public function __construct(private readonly DecimalMath $math) {}

    /** @param iterable<RunningChart> $charts */
    public function total(iterable $charts, bool $physical = false): string
    {
        $trips = [];
        foreach ($charts as $chart) {
            $distance = $physical
                ? ($chart->totalKm() ?? $this->reportedPhysicalDistance($chart))
                : ($chart->commercial_km ?? $chart->totalKm());
            if ($distance === null || $this->math->isNegative($distance, self::SCALE)) {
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

        return $this->math->sum(array_column($trips, 'distance'), self::SCALE);
    }

    private function reportedPhysicalDistance(RunningChart $chart): ?string
    {
        if ($chart->commercial_km === null) {
            return $chart->garage_km;
        }

        return $this->math->add($chart->commercial_km, $chart->garage_km ?? '0', self::SCALE);
    }
}
