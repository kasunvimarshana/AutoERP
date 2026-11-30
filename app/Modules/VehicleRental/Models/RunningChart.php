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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\DriverIdentitySource;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;

final class RunningChart extends TenantOwnedModel
{
    protected $table = 'vehicle_rental_running_charts';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'status' => RunningChartStatus::class,
            'entry_type' => RunningChartEntryType::class,
            'driver_identity_source' => DriverIdentitySource::class,
            'row_version' => 'integer',
            'vehicle_use_version' => 'integer',
            'driver_employee_id' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'finalized_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'start_odometer' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'end_odometer' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'garage_km' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'commercial_km' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'normal_ot_minutes' => 'integer',
            'double_ot_minutes' => 'integer',
            'triple_ot_minutes' => 'integer',
            'night_outs' => 'integer',
        ]);
    }

    public function scopeForContext(Builder $q, int $tenant, int $organization): Builder
    {
        return $q->forTenant($tenant)->where('organization_unit_id', $organization);
    }

    public function vehicleUse(): BelongsTo
    {
        return $this->belongsTo(VehicleUse::class);
    }

    public function driverEmployee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'driver_employee_id')->withTrashed();
    }

    public function correctsChart(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_chart_id');
    }

    public function correctedByChart(): HasOne
    {
        return $this->hasOne(self::class, 'corrects_chart_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(RunningChartHistory::class)->orderBy('row_version');
    }

    public function totalKm(): ?string
    {
        return $this->start_odometer === null || $this->end_odometer === null ? null : bcsub($this->end_odometer, $this->start_odometer, AgreementFields::DECIMAL_SCALE);
    }

    public function isCombined(): bool
    {
        return $this->entry_type === RunningChartEntryType::Combined;
    }

    public function isCustomer(): bool
    {
        return $this->entry_type === RunningChartEntryType::Customer;
    }

    public function isOwner(): bool
    {
        return $this->entry_type === RunningChartEntryType::Owner;
    }

    public function appliesToCustomer(): bool
    {
        return $this->entry_type !== RunningChartEntryType::Owner
            && $this->vehicleUse?->customer_agreement_id !== null;
    }

    public function appliesToOwner(): bool
    {
        return $this->entry_type !== RunningChartEntryType::Customer
            && $this->vehicleUse?->owner_agreement_id !== null;
    }

    protected static function booted(): void
    {
        self::deleting(static fn () => throw new LogicException('Preserve Running Chart evidence. Use reversal.'));
        self::updating(static function (self $record): void {
            if ($record->isDirty(['tenant_id', 'organization_unit_id', 'vehicle_use_id', 'corrects_chart_id'])) {
                throw new LogicException('Running Chart identity is immutable.');
            }
            $originalStatus = $record->getRawOriginal('status');
            if ($originalStatus === RunningChartStatus::Reversed->value) {
                throw new LogicException('Reversed Running Charts cannot be modified.');
            }
            if ($originalStatus === RunningChartStatus::Discarded->value) {
                throw new LogicException('Discarded Running Charts cannot be modified.');
            }
            if ($originalStatus === RunningChartStatus::Finalized->value) {
                if ($record->isDirty('status') && $record->status !== RunningChartStatus::Reversed) {
                    throw new LogicException('Finalized Running Charts can only transition to Reversed.');
                }
                $allowed = ['status', 'reversed_at', 'row_version', 'updated_at'];
                if (array_diff(array_keys($record->getDirty()), $allowed) !== []) {
                    throw new LogicException('Finalized Running Chart facts are immutable.');
                }
            }
        });
    }
}
