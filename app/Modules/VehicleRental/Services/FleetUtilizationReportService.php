<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Tenant\Models\TenantModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;

final class FleetUtilizationReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalCalendar $calendar,
        private readonly RentalReportDistance $distance,
        private readonly RentalFleetCoverage $coverage,
    ) {}

    /**
     * @param  array{start_date: string, end_date: string, ownership_type?: ?string, custody_status?: ?string, vehicle_id?: ?int}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        if (empty($params['start_date']) || empty($params['end_date'])) {
            throw ValidationException::withMessages(['start_date' => ['Specify both start date and end date for the utilization report.']]);
        }

        $startDate = (string) $params['start_date'];
        $endDate = (string) $params['end_date'];

        $timezone = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($startDate, $timezone)->startOfDay();
        $lastDay = CarbonImmutable::parse($endDate, $timezone)->startOfDay();

        if ($lastDay->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        $end = $lastDay->addDay();
        $today = $this->calendar->now($context);
        $observedUntil = min($end, $today);
        $statusAt = min($today, $end->subMicrosecond());
        $startUtc = OperationalTime::database($start);
        $endUtc = OperationalTime::database($end);
        $ownershipFilter = (string) ($params['ownership_type'] ?? 'all');
        $custodyFilter = (string) ($params['custody_status'] ?? 'all');
        $selectedVehicleId = ! empty($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;

        $cutoffUtc = OperationalTime::database($statusAt);
        $useEvidence = VehicleUse::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereColumn('vehicle_id', 'vehicles.id');
        $chartEvidence = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('status', RunningChartStatus::Finalized)
            ->whereHas('vehicleUse', fn (Builder $q) => $q->whereColumn('vehicle_id', 'vehicles.id'))
            ->whereNotNull('end_odometer')->where('ends_at', '<=', $cutoffUtc)->latest('ends_at')->latest('id')->limit(1);
        $returnEvidence = (clone $useEvidence)->whereNotNull('return_odometer')->where('returned_at', '<=', $cutoffUtc)
            ->latest('returned_at')->latest('id')->limit(1);
        $handoverEvidence = (clone $useEvidence)->whereNotNull('handover_odometer')->where('handed_over_at', '<=', $cutoffUtc)
            ->latest('handed_over_at')->latest('id')->limit(1);

        $vehicles = Vehicle::query()->withTrashed()
            ->forTenant($context->tenantId, $context->organizationUnitId)
            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>', $startUtc))
            ->addSelect([
                'chart_odometer' => (clone $chartEvidence)->select('end_odometer'), 'chart_at' => $chartEvidence->select('ends_at'),
                'return_odometer' => (clone $returnEvidence)->select('return_odometer'), 'return_at' => $returnEvidence->select('returned_at'),
                'handover_odometer' => (clone $handoverEvidence)->select('handover_odometer'), 'handover_at' => $handoverEvidence->select('handed_over_at'),
            ])->withCasts(['chart_odometer' => 'decimal:6', 'return_odometer' => 'decimal:6', 'handover_odometer' => 'decimal:6'])
            ->with(['make:id,name', 'model:id,name'])
            ->when($selectedVehicleId !== null, fn (Builder $q) => $q->where('id', $selectedVehicleId))
            ->orderBy('vehicle_number')
            ->get();

        $company = $this->coverage->company($context->tenantId, $start, $end)
            ->whereIn('vehicle_id', $vehicles->modelKeys())->get(['vehicle_id', 'started_at', 'ended_at'])->groupBy('vehicle_id');
        $ownerAgreements = $this->coverage->leases($context->tenantId, $context->organizationUnitId, $startDate, $endDate)
            ->whereIn('vehicle_id', $vehicles->modelKeys())->latest('starts_on')->latest('id')->get([
                'id', 'vehicle_id', 'starts_on', 'ends_on', 'closed_on', 'party_name_snapshot', 'reference',
            ])->groupBy('vehicle_id');

        $lastDriver = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereColumn('vehicle_use_id', 'vehicle_rental_uses.id')
            ->where('status', RunningChartStatus::Finalized)
            ->whereNotNull('driver_name_snapshot')
            ->where('ends_at', '<=', $cutoffUtc)->latest('ends_at')->latest('id')->limit(1)
            ->select('driver_name_snapshot');
        $vehicleUses = VehicleUse::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereIn('vehicle_id', $vehicles->modelKeys())
            ->addSelect(['last_driver_name' => $lastDriver])
            ->with(['customerAgreement' => fn ($agreement) => $agreement->where('organization_unit_id', $context->organizationUnitId)])
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $planned) => $planned->where('status', VehicleUseStatus::Planned)
                    ->where('starts_at', '<', $endUtc)
                    ->where(fn (Builder $period) => $period->whereNull('ends_at')->orWhere('ends_at', '>', $startUtc)))
                ->orWhere(fn (Builder $custody) => $custody->overlappingCustody($startUtc, $endUtc)))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->groupBy('vehicle_id');

        // Query running charts in period
        $charts = RunningChart::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('starts_at', '>=', $startUtc)
            ->where('starts_at', '<', $endUtc)
            ->where('ends_at', '<=', OperationalTime::database($today))
            ->where('status', RunningChartStatus::Finalized)
            ->withWhereHas('vehicleUse', fn ($q) => $q->where('organization_unit_id', $context->organizationUnitId)
                ->whereIn('vehicle_id', $vehicles->modelKeys()))
            ->orderBy('ends_at')->orderBy('id')
            ->get()
            ->groupBy(fn (RunningChart $c): int => (int) $c->vehicleUse?->vehicle_id);

        $rows = [];
        $totalDistance = $this->math->normalize('0', RentalReportDistance::SCALE);
        $totalInCustody = 0;
        $totalAvailable = 0;
        $totalPlanned = 0;
        $totalCompanyOwned = 0;
        $totalOwnerLeased = 0;
        $totalSupplyDays = 0;
        $totalCoveredCustodyDays = 0;
        $totalUncoveredCustodyDays = 0;

        foreach ($vehicles as $vehicle) {
            $leases = $ownerAgreements->get($vehicle->id, collect());
            $ownership = $company->get($vehicle->id, collect());
            $activeOwnerAgreement = $leases->first();
            $isOwnerLeased = $activeOwnerAgreement !== null;

            $isCompany = ! $isOwnerLeased && $ownership->isNotEmpty();
            if ($ownershipFilter === 'company' && ! $isCompany) {
                continue;
            }
            if ($ownershipFilter === 'owner_leased' && ! $isOwnerLeased) {
                continue;
            }

            $uses = $vehicleUses->get($vehicle->id) ?? collect();
            if (! $isOwnerLeased && ! $isCompany && $uses->isEmpty() && ! $charts->has($vehicle->id)) {
                continue;
            }
            $inCustodyUse = $uses->first(fn (VehicleUse $use): bool => $use->handed_over_at !== null && $use->handed_over_at <= $statusAt
                && ($use->returned_at === null || $use->returned_at > $statusAt));
            $plannedUse = $uses->first(fn (VehicleUse $use): bool => $use->status === VehicleUseStatus::Planned
                && ($use->ends_at === null || $use->ends_at > $statusAt));

            if ($inCustodyUse !== null) {
                $statusKey = 'in_custody';
                $statusLabel = 'In Custody';
                $activeUse = $inCustodyUse;
            } elseif ($plannedUse !== null) {
                $statusKey = 'planned';
                $statusLabel = 'Planned';
                $activeUse = $plannedUse;
            } else {
                $statusKey = 'available';
                $statusLabel = 'Idle in this report';
                $activeUse = null;
            }

            if ($custodyFilter !== 'all' && $custodyFilter !== $statusKey) {
                continue;
            }

            $supply = $ownership->map(fn ($record): array => [$record->started_at->toImmutable(), $record->ended_at?->toImmutable()])
                ->concat($leases->map(function ($lease) use ($timezone): array {
                    $lastDay = collect([$lease->ends_on, $lease->closed_on])->filter()->min()?->toDateString();

                    return [
                        CarbonImmutable::parse($lease->starts_on->toDateString(), $timezone),
                        $lastDay === null ? null : CarbonImmutable::parse($lastDay, $timezone)->addDay(),
                    ];
                }));
            $supplyDates = $this->civilDateRanges($supply, $start, $observedUntil);
            $custodyDates = $this->civilDateRanges(
                $uses->whereNotNull('handed_over_at')->map(fn (VehicleUse $use): array => [$use->handed_over_at, $use->returned_at]),
                $start,
                $observedUntil,
            );
            $supplyDays = $this->countDays($supplyDates);
            $daysInCustody = $this->countDays($custodyDates);
            $coveredCustodyDays = $this->intersectionDays($supplyDates, $custodyDates);
            $utilizationRate = $supplyDays > 0 ? round(100 * $coveredCustodyDays / $supplyDays, 1) : null;

            // Compute distance from charts
            $vehicleCharts = $charts->get($vehicle->id) ?? collect();
            $vehicleDistance = $this->distance->total($vehicleCharts, physical: true);
            $observations = collect([
                [$vehicle->chart_at, $vehicle->chart_odometer],
                [$vehicle->handover_at, $vehicle->handover_odometer],
                [$vehicle->return_at, $vehicle->return_odometer],
            ])->filter(fn (array $observation) => $observation[0] !== null)->sortBy(0);
            $lastOdometer = $observations->last()[1] ?? ($statusAt === $today ? $vehicle->odometer_reading : null);

            $customerName = $activeUse?->customerAgreement?->party_name_snapshot ?? '-';
            $agreementRef = $activeUse?->customerAgreement?->reference ?? '-';
            $driverName = $inCustodyUse?->last_driver_name ?? '-';

            if ($isOwnerLeased) {
                $totalOwnerLeased++;
            } elseif ($isCompany) {
                $totalCompanyOwned++;
            }

            if ($statusKey === 'in_custody') {
                $totalInCustody++;
            } elseif ($statusKey === 'available') {
                $totalAvailable++;
            } else {
                $totalPlanned++;
            }

            $totalDistance = $this->math->add($totalDistance, $vehicleDistance, RentalReportDistance::SCALE);
            $totalSupplyDays += $supplyDays;
            $totalCoveredCustodyDays += $coveredCustodyDays;
            $totalUncoveredCustodyDays += $daysInCustody - $coveredCustodyDays;

            $rows[] = [
                'vehicle_id' => $vehicle->id,
                'registration_number' => $vehicle->registration_number ?? $vehicle->vehicle_number,
                'vehicle_make_model' => trim(($vehicle->make?->name ?? '').' '.($vehicle->model?->name ?? '')) ?: 'N/A',
                'ownership_type' => $isOwnerLeased ? 'Owner Leased' : ($isCompany ? 'Company Owned' : 'Supply unverified'),
                'owner_name' => $isOwnerLeased ? $activeOwnerAgreement->party_name_snapshot : ($isCompany ? 'Internal Fleet' : '-'),
                'owner_agreement_number' => $activeOwnerAgreement?->reference ?? '-',
                'custody_status' => $statusLabel,
                'status_key' => $statusKey,
                'current_customer' => $customerName,
                'current_agreement' => $agreementRef,
                'current_driver' => $driverName,
                'current_odometer' => $lastOdometer === null ? '-' : rtrim(rtrim($this->math->normalize((string) $lastOdometer), '0'), '.'),
                'period_distance_km' => rtrim(rtrim($vehicleDistance, '0'), '.') + 0,
                'days_in_custody' => $daysInCustody,
                'supply_days' => $supplyDays,
                'covered_custody_days' => $coveredCustodyDays,
                'utilization_rate' => $utilizationRate,
            ];
        }

        $totalEvaluated = count($rows);
        $averageUtilization = $totalSupplyDays > 0 ? round(100 * $totalCoveredCustodyDays / $totalSupplyDays, 1) : null;
        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        return [
            'header' => [
                'company_name' => $tenantName,
                'report_title' => 'FLEET UTILIZATION & STATUS REPORT',
                'duration' => $start->format('d/m/Y').' To '.$lastDay->format('d/m/Y'),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'report_date' => $today->format('d/m/Y'),
                'status_at' => $statusAt->toIso8601String(),
                'status_at_label' => $statusAt->format('d/m/Y H:i T'),
            ],
            'filters' => [
                'ownership_type' => $ownershipFilter,
                'custody_status' => $custodyFilter,
            ],
            'summary' => [
                'total_vehicles' => $totalEvaluated,
                'company_owned_count' => $totalCompanyOwned,
                'owner_leased_count' => $totalOwnerLeased,
                'unverified_supply_count' => $totalEvaluated - $totalCompanyOwned - $totalOwnerLeased,
                'in_custody_count' => $totalInCustody,
                'available_count' => $totalAvailable,
                'planned_count' => $totalPlanned,
                'average_utilization_rate' => $averageUtilization,
                'supply_days' => $totalSupplyDays,
                'covered_custody_days' => $totalCoveredCustodyDays,
                'uncovered_custody_days' => $totalUncoveredCustodyDays,
                'total_distance_km' => rtrim(rtrim($totalDistance, '0'), '.') + 0,
            ],
            'rows' => $rows,
            'footer' => [
                'software_provider' => 'Software Provided by : AutoERP Computer Systems',
            ],
        ];
    }

    /**
     * @param  iterable<array{CarbonImmutable, ?CarbonImmutable}>  $intervals
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    private function civilDateRanges(iterable $intervals, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $ranges = [];
        foreach ($intervals as [$begins, $ends]) {
            $from = max($start, $begins);
            $until = min($end, $ends ?? $end);
            if ($from >= $until) {
                continue;
            }
            $ranges[] = [
                $from->setTimezone($start->timezone)->startOfDay(),
                $until->setTimezone($start->timezone)->subMicrosecond()->startOfDay()->addDay(),
            ];
        }
        usort($ranges, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $merged = [];
        foreach ($ranges as [$from, $until]) {
            $last = array_key_last($merged);
            if ($last !== null && $merged[$last][1] >= $from) {
                $merged[$last][1] = max($merged[$last][1], $until);
            } else {
                $merged[] = [$from, $until];
            }
        }

        return $merged;
    }

    private function countDays(array $ranges): int
    {
        return array_sum(array_map(static fn (array $range): int => (int) $range[0]->diffInDays($range[1]), $ranges));
    }

    private function intersectionDays(array $supply, array $custody): int
    {
        $days = 0;
        $supplyIndex = 0;
        $custodyIndex = 0;
        while (isset($supply[$supplyIndex], $custody[$custodyIndex])) {
            [$supplyFrom, $supplyUntil] = $supply[$supplyIndex];
            [$custodyFrom, $custodyUntil] = $custody[$custodyIndex];
            $from = max($supplyFrom, $custodyFrom);
            $until = min($supplyUntil, $custodyUntil);
            if ($from < $until) {
                $days += (int) $from->diffInDays($until);
            }
            if ($supplyUntil <= $custodyUntil) {
                $supplyIndex++;
            } else {
                $custodyIndex++;
            }
        }

        return $days;
    }
}
