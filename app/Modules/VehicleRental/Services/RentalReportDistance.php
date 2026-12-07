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
            $odometerDistance = $chart->totalKm();
            $distance = $physical ? ($odometerDistance ?? $this->reportedPhysicalDistance($chart))
                : ($chart->commercial_km ?? $odometerDistance);
            if ($distance === null || $this->math->isNegative($distance, self::SCALE)) {
                continue;
            }

            $start = $chart->starts_at->getTimestamp();
            $end = $chart->ends_at->getTimestamp();
            $key = $start.':'.$end;
            $priority = match ($chart->entry_type) {
                RunningChartEntryType::Combined => 3,
                RunningChartEntryType::Customer => 2,
                default => 1,
            };
            if ($physical && $odometerDistance !== null) {
                // Retain both sets of readings, even if their chart times match.
                $trips[] = ['start' => $start, 'end' => $end, 'range' => [$chart->start_odometer, $chart->end_odometer]];
            } elseif ($priority > ($trips[$key]['priority'] ?? 0)) {
                $trips[$key] = ['start' => $start, 'end' => $end, 'priority' => $priority, 'distance' => $distance];
            }
        }
        usort($trips, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);

        if ($physical) {
            $total = '0';
            $measured = array_values(array_filter($trips, static fn (array $trip): bool => isset($trip['range'])));
            $components = array_values(array_filter($trips, static fn (array $trip): bool => ! isset($trip['range'])));
            $ranges = [];
            $through = null;
            foreach ($measured as $trip) {
                if ($through !== null && $trip['start'] >= $through) {
                    $total = $this->math->add($total, $this->unionDistance($ranges), self::SCALE);
                    $ranges = [];
                }
                $through = max($through ?? $trip['end'], $trip['end']);
                $ranges[] = $trip['range'];
            }

            $total = $this->math->add($total, $this->unionDistance($ranges), self::SCALE);
            $trips = $this->withoutOverlap($components, $measured);
        } else {
            $total = '0';
        }

        // Prefer customer/combined commercial records wherever an owner chart overlaps.
        // A side-specific amount cannot be split across an inferred time boundary.
        $customerTrips = array_values(array_filter($trips, static fn (array $trip): bool => $trip['priority'] > 1));
        $ownerTrips = array_filter($trips, static fn (array $trip): bool => $trip['priority'] === 1);

        return $this->math->sum([
            $total,
            ...array_column($customerTrips, 'distance'),
            ...array_column($this->withoutOverlap($ownerTrips, $customerTrips), 'distance'),
        ], self::SCALE);
    }

    private function withoutOverlap(array $trips, array $preferred): array
    {
        $index = 0;
        $separate = [];
        foreach ($trips as $trip) {
            while (isset($preferred[$index]) && $preferred[$index]['end'] <= $trip['start']) {
                $index++;
            }
            if (! isset($preferred[$index]) || $preferred[$index]['start'] >= $trip['end']) {
                $separate[] = $trip;
            }
        }

        return $separate;
    }

    private function unionDistance(array $ranges): string
    {
        usort($ranges, fn (array $a, array $b): int => $this->math->compare($a[0], $b[0], self::SCALE));
        $total = '0';
        $through = '0';
        foreach ($ranges as [$start, $end]) {
            if ($this->math->compare($start, $through, self::SCALE) > 0) {
                $through = $start;
            }
            if ($this->math->compare($end, $through, self::SCALE) > 0) {
                $total = $this->math->add($total, $this->math->sub($end, $through, self::SCALE), self::SCALE);
                $through = $end;
            }
        }

        return $total;
    }

    private function reportedPhysicalDistance(RunningChart $chart): ?string
    {
        if ($chart->commercial_km === null) {
            return $chart->garage_km;
        }

        return $this->math->add($chart->commercial_km, $chart->garage_km ?? '0', self::SCALE);
    }

    public function physicalDistance(RunningChart $chart): ?string
    {
        return $chart->totalKm() ?? $this->reportedPhysicalDistance($chart);
    }
}
