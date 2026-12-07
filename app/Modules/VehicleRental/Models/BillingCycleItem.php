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

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleItemType;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;

final class BillingCycleItem extends TenantOwnedModel
{
    protected $table = 'vehicle_rental_billing_cycle_items';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'item_type' => BillingCycleItemType::class,
            'category' => BillingCycleItemCategory::class,
            'quantity' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'unit_rate' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'vehicle_id' => 'integer',
            'driver_employee_id' => 'integer',
        ]);
    }

    public function billingCycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class, 'billing_cycle_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id')->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'driver_employee_id');
    }

    public function generatedUnit(RentalBasis $basis): ?string
    {
        return match (true) {
            $this->category === BillingCycleItemCategory::DriverSalary && $basis === RentalBasis::Daily
                && str_starts_with($this->description, 'Agreed Driver Rate') => 'days',
            $this->category === BillingCycleItemCategory::Other
                && str_starts_with($this->description, 'Air Conditioning Differential') => 'km',
            default => null,
        };
    }

    protected static function booted(): void
    {
        self::deleting(static function (self $item): void {
            if ($item->billingCycle && in_array($item->billingCycle->status, [BillingCycleStatus::Finalized, BillingCycleStatus::Cancelled], true)) {
                throw new LogicException('Items of finalized or cancelled billing cycles cannot be deleted.');
            }
        });

        self::updating(static function (self $item): void {
            if ($item->billingCycle && in_array($item->billingCycle->status, [BillingCycleStatus::Finalized, BillingCycleStatus::Cancelled], true)) {
                throw new LogicException('Items of finalized or cancelled billing cycles cannot be modified.');
            }
        });
    }
}
