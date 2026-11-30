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
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Tenant\Models\TenantModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;

final class FleetUtilizationReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalCalendar $calendar,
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
        $periodDays = (int) $start->diffInDays($end);
        $today = $this->calendar->now($context);
        $startUtc = OperationalTime::database($start);
        $endUtc = OperationalTime::database($end);
        $ownershipFilter = (string) ($params['ownership_type'] ?? 'all');
        $custodyFilter = (string) ($params['custody_status'] ?? 'all');
        $selectedVehicleId = ! empty($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;

        // Query fleet vehicles
        $vehicles = Vehicle::query()
            ->forTenant($context->tenantId, $context->organizationUnitId)
            ->with(['make:id,name', 'model:id,name'])
            ->when($selectedVehicleId !== null, fn (Builder $q) => $q->where('id', $selectedVehicleId))
            ->orderBy('vehicle_number')
            ->get();

        // Query owner agreements covering period
        $ownerAgreements = OwnerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereIn('vehicle_id', $vehicles->modelKeys())
            ->where('starts_on', '<=', $endDate)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $startDate))
            ->whereIn('status', [AgreementStatus::Active->value, AgreementStatus::Closed->value])
            ->where(fn (Builder $q) => $q->whereNull('closed_on')->orWhere('closed_on', '>=', $startDate))
            ->latest('starts_on')->latest('id')
            ->get()
            ->groupBy('vehicle_id');

        // Query vehicle uses in period
        $vehicleUses = VehicleUse::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereIn('vehicle_id', $vehicles->modelKeys())
            ->with('customerAgreement')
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
            ->where('status', RunningChartStatus::Finalized)
            ->withWhereHas('vehicleUse', fn ($q) => $q->whereIn('vehicle_id', $vehicles->modelKeys()))
            ->orderBy('ends_at')->orderBy('id')
            ->get()
            ->groupBy(fn (RunningChart $c): int => (int) $c->vehicleUse?->vehicle_id);

        $rows = [];
        $totalDistance = '0.000';
        $totalInCustody = 0;
        $totalAvailable = 0;
        $totalCompanyOwned = 0;
        $totalOwnerLeased = 0;
        $totalCustodyDays = 0;

        foreach ($vehicles as $vehicle) {
            $vehicleOwnerAgreements = $ownerAgreements->get($vehicle->id) ?? collect();
            $activeOwnerAgreement = $vehicleOwnerAgreements->first();
            $isOwnerLeased = $activeOwnerAgreement !== null;

            if ($ownershipFilter === 'company' && $isOwnerLeased) {
                continue;
            }
            if ($ownershipFilter === 'owner_leased' && ! $isOwnerLeased) {
                continue;
            }

            $uses = $vehicleUses->get($vehicle->id) ?? collect();
            $inCustodyUse = $uses->firstWhere('status', VehicleUseStatus::InCustody);
            $plannedUse = $uses->firstWhere('status', VehicleUseStatus::Planned);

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
                $statusLabel = 'Available / Idle';
                $activeUse = $uses->last();
            }

            if ($custodyFilter !== 'all' && $custodyFilter !== $statusKey) {
                continue;
            }

            $daysInCustody = $this->custodyDays($uses, $start, min($end, $today));
            $utilizationRate = round(100 * $daysInCustody / $periodDays, 1);

            // Compute distance from charts
            $vehicleCharts = $charts->get($vehicle->id) ?? collect();
            $vehicleDistance = '0.000';
            foreach ($vehicleCharts as $c) {
                if ($c->commercial_km !== null) {
                    $vehicleDistance = $this->math->add($vehicleDistance, (string) $c->commercial_km, 3);
                } elseif ($c->start_odometer !== null && $c->end_odometer !== null) {
                    $diff = $this->math->sub((string) $c->end_odometer, (string) $c->start_odometer, 3);
                    if ($this->math->compare($diff, '0', 3) > 0) {
                        $vehicleDistance = $this->math->add($vehicleDistance, $diff, 3);
                    }
                }
            }
            $lastOdometer = $vehicleCharts->last(fn (RunningChart $chart) => $chart->end_odometer !== null)?->end_odometer
                ?? $activeUse?->return_odometer
                ?? $activeUse?->handover_odometer
                ?? $vehicle->odometer_reading
                ?? '0';

            $customerName = $activeUse?->customerAgreement?->party_name_snapshot ?? '-';
            $agreementRef = $activeUse?->customerAgreement?->reference ?? '-';
            $driverName = $vehicleCharts->last()?->driver_name_snapshot ?? '-';

            if ($isOwnerLeased) {
                $totalOwnerLeased++;
            } else {
                $totalCompanyOwned++;
            }

            if ($statusKey === 'in_custody') {
                $totalInCustody++;
            } elseif ($statusKey === 'available') {
                $totalAvailable++;
            }

            $totalDistance = $this->math->add($totalDistance, $vehicleDistance, 3);
            $totalCustodyDays += $daysInCustody;

            $rows[] = [
                'vehicle_id' => $vehicle->id,
                'registration_number' => $vehicle->registration_number ?? $vehicle->vehicle_number,
                'vehicle_make_model' => trim(($vehicle->make?->name ?? '').' '.($vehicle->model?->name ?? '')) ?: 'N/A',
                'ownership_type' => $isOwnerLeased ? 'Owner Leased' : 'Company Owned',
                'owner_name' => $isOwnerLeased ? $activeOwnerAgreement->party_name_snapshot : 'Internal Fleet',
                'owner_agreement_number' => $activeOwnerAgreement?->reference ?? '-',
                'custody_status' => $statusLabel,
                'status_key' => $statusKey,
                'current_customer' => $customerName,
                'current_agreement' => $agreementRef,
                'current_driver' => $driverName,
                'current_odometer' => number_format((float) $lastOdometer, 0, '.', ''),
                'period_distance_km' => (int) round((float) $vehicleDistance),
                'days_in_custody' => $daysInCustody,
                'utilization_rate' => $utilizationRate,
            ];
        }

        $totalEvaluated = count($rows);
        $averageUtilization = $totalEvaluated > 0
            ? round(100 * $totalCustodyDays / ($totalEvaluated * $periodDays), 1)
            : 0.0;
        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        return [
            'header' => [
                'company_name' => $tenantName,
                'report_title' => 'FLEET UTILIZATION & STATUS REPORT',
                'duration' => $start->format('d/m/Y').' To '.$lastDay->format('d/m/Y'),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'report_date' => $today->format('d/m/Y'),
            ],
            'filters' => [
                'ownership_type' => $ownershipFilter,
                'custody_status' => $custodyFilter,
            ],
            'summary' => [
                'total_vehicles' => $totalEvaluated,
                'company_owned_count' => $totalCompanyOwned,
                'owner_leased_count' => $totalOwnerLeased,
                'in_custody_count' => $totalInCustody,
                'available_count' => $totalAvailable,
                'average_utilization_rate' => $averageUtilization,
                'total_distance_km' => (int) round((float) $totalDistance),
            ],
            'rows' => $rows,
            'footer' => [
                'software_provider' => 'Software Provided by : AutoERP Computer Systems',
            ],
        ];
    }

    /** @param Collection<int, VehicleUse> $uses */
    private function custodyDays(Collection $uses, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $days = 0;
        $countedUntil = $start;
        foreach ($uses->whereNotNull('handed_over_at')->sortBy('handed_over_at') as $use) {
            $from = max($start, $use->handed_over_at);
            $until = min($end, $use->returned_at ?? $end);
            if ($from >= $until) {
                continue;
            }

            // Count each local calendar date touched by physical custody once.
            $firstDay = $from->setTimezone($start->timezone)->startOfDay();
            $lastDay = $until->setTimezone($start->timezone)->subMicrosecond()->startOfDay();
            $firstUncounted = max($countedUntil, $firstDay);
            if ($firstUncounted <= $lastDay) {
                $countedUntil = $lastDay->addDay();
                $days += (int) $firstUncounted->diffInDays($countedUntil);
            }
        }

        return $days;
    }
}
