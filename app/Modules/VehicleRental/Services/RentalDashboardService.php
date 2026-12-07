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

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Vehicle\Enums\VehicleStatus;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\IncidentStatus;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalReservationStatus;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleFinanceInstallmentStatus;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalIncident;
use Modules\VehicleRental\Models\RentalReservation;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleFinanceInstallment;
use Modules\VehicleRental\Models\VehicleUse;

final class RentalDashboardService
{
    public function __construct(
        private readonly RentalFleetCoverage $coverage,
        private readonly TimezoneResolverInterface $timezones,
        private readonly RentalReportDistance $distance,
    ) {}

    public function getSummary(int $tenantId, ?int $organizationUnitId): array
    {
        $activeCustomerAgreements = CustomerAgreement::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', AgreementStatus::Active->value)
            ->count();

        $activeOwnerAgreements = OwnerAgreement::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', AgreementStatus::Active->value)
            ->count();

        $vehiclesInCustody = VehicleUse::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', VehicleUseStatus::InCustody->value)
            ->distinct()->count('vehicle_id');

        $plannedUses = VehicleUse::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', VehicleUseStatus::Planned->value)
            ->count();

        $pendingReservations = RentalReservation::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', RentalReservationStatus::Pending->value)
            ->count();

        $confirmedReservations = RentalReservation::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', RentalReservationStatus::Confirmed->value)
            ->count();

        $dueInstallments = VehicleFinanceInstallment::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->whereIn('status', [VehicleFinanceInstallmentStatus::Due->value, VehicleFinanceInstallmentStatus::Overdue->value])
            ->count();

        $pendingExpenses = RentalExpense::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->whereIn('status', [RentalExpenseStatus::Draft->value, RentalExpenseStatus::Submitted->value])
            ->count();

        $activeIncidents = RentalIncident::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->where('status', IncidentStatus::Recorded->value)
            ->count();

        $now = $this->timezones->now($tenantId, $organizationUnitId);
        $today = $now->toDateString();
        $company = $this->coverage->company($tenantId, $now, $now->addSecond())->select('vehicle_id');
        $leases = $this->coverage->leases($tenantId, $organizationUnitId, $today, $today)->select('vehicle_id');
        $activeFleet = Vehicle::query()->forTenant($tenantId, $organizationUnitId)
            ->whereIn('status', [VehicleStatus::Active, VehicleStatus::Rented, VehicleStatus::Reserved, VehicleStatus::UnderService, VehicleStatus::Blocked])
            ->where(fn (Builder $q) => $q->whereIn('id', $company)->orWhereIn('id', $leases));
        $totalFleetVehicles = (clone $activeFleet)->count();
        $physicalCustody = VehicleUse::query()->forTenant($tenantId)
            ->where('status', VehicleUseStatus::InCustody)->select('vehicle_id');
        $availableFleetVehicles = $activeFleet->where('status', VehicleStatus::Active)->whereNotIn('id', $physicalCustody)->count();

        $recentRunningCharts = RunningChart::query()
            ->forTenant($tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('organization_unit_id', $organizationUnitId))
            ->with(['vehicleUse.vehicle', 'vehicleUse.customerAgreement'])
            ->latest('ends_at')->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (RunningChart $c) => [
                'id' => $c->id,
                'reference' => $c->reference,
                'vehicle_label' => $c->vehicleUse?->vehicle_label_snapshot ?? $c->vehicleUse?->vehicle?->registration_number
                    ?? $c->vehicleUse?->vehicle?->vehicle_number ?? 'Vehicle',
                'customer_reference' => $c->vehicleUse?->customerAgreement?->reference,
                'starts_at' => $c->starts_at->toIso8601String(),
                'ends_at' => $c->ends_at->toIso8601String(),
                'total_km' => $this->distance->physicalDistance($c),
                'status' => $c->status instanceof RunningChartStatus ? $c->status->value : $c->status,
            ]);

        return [
            'metrics' => [
                'active_customer_agreements' => $activeCustomerAgreements,
                'active_owner_agreements' => $activeOwnerAgreements,
                'vehicles_in_custody' => $vehiclesInCustody,
                'planned_vehicle_uses' => $plannedUses,
                'pending_reservations' => $pendingReservations,
                'confirmed_reservations' => $confirmedReservations,
                'due_finance_installments' => $dueInstallments,
                'pending_expenses' => $pendingExpenses,
                'active_vehicle_incidents' => $activeIncidents,
                'total_fleet' => $totalFleetVehicles,
                'available_fleet' => $availableFleetVehicles,
            ],
            'recent_running_charts' => $recentRunningCharts,
        ];
    }
}
