<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\User\Models\UserModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\ReassignmentFinancialStatus;
use Modules\VehicleRental\Enums\ReassignmentType;

final class VehicleRentalReassignment extends TenantOwnedModel
{
    protected $table = 'vehicle_rental_reassignments';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'reassignment_type' => ReassignmentType::class,
            'financial_status' => ReassignmentFinancialStatus::class,
            'financial_delta_amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'occurred_at' => 'immutable_datetime',
        ]);
    }

    public function scopeForContext(Builder $query, int $tenant, int $organization): Builder
    {
        return $query->forTenant($tenant)->where(function (Builder $scoped) use ($organization): void {
            $scoped->whereRelation('vehicleUse', 'organization_unit_id', $organization)
                ->orWhere(fn (Builder $chart) => $chart->whereNull('vehicle_use_id')
                    ->whereRelation('runningChart', 'organization_unit_id', $organization))
                ->orWhere(fn (Builder $agreement) => $agreement->whereNull('vehicle_use_id')->whereNull('running_chart_id')
                    ->whereRelation('customerAgreement', 'organization_unit_id', $organization));
        });
    }

    public function customerAgreement(): BelongsTo
    {
        return $this->belongsTo(CustomerAgreement::class, 'customer_agreement_id');
    }

    public function vehicleUse(): BelongsTo
    {
        return $this->belongsTo(VehicleUse::class, 'vehicle_use_id');
    }

    public function runningChart(): BelongsTo
    {
        return $this->belongsTo(RunningChart::class, 'running_chart_id');
    }

    public function previousVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'previous_vehicle_id')->withTrashed();
    }

    public function newVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'new_vehicle_id')->withTrashed();
    }

    public function previousOwnerAgreement(): BelongsTo
    {
        return $this->belongsTo(OwnerAgreement::class, 'previous_owner_agreement_id');
    }

    public function newOwnerAgreement(): BelongsTo
    {
        return $this->belongsTo(OwnerAgreement::class, 'new_owner_agreement_id');
    }

    public function previousDriver(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'previous_driver_employee_id');
    }

    public function newDriver(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'new_driver_employee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id');
    }

    protected static function booted(): void
    {
        self::deleting(static fn () => throw new LogicException('Vehicle rental reassignments must be preserved for audit history.'));
        self::updating(static fn () => throw new LogicException('Vehicle rental reassignments are immutable audit records and cannot be updated.'));
    }
}
