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
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Invoice\Models\Invoice;
use Modules\User\Models\UserModel;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;

final class AgreementAdjustment extends TenantOwnedModel
{
    protected $table = 'vehicle_rental_agreement_adjustments';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'adjustment_type' => AgreementAdjustmentType::class,
            'category' => AgreementAdjustmentCategory::class,
            'status' => AgreementAdjustmentStatus::class,
            'amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'original_amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'tax_amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'authorized_at' => 'immutable_datetime',
        ]);
    }

    public function getReferenceAttribute(): string
    {
        return 'ADJ-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function scopeForContext(Builder $query, int $tenant, int $organization): Builder
    {
        return $query->forTenant($tenant)->where('organization_unit_id', $organization);
    }

    public function scopePendingCycleBilling(Builder $query): Builder
    {
        return $query->where('status', AgreementAdjustmentStatus::Authorized)
            ->whereNull('invoice_id')
            // Earlier releases could restore cancelled standalone notes to the billing queue.
            ->whereDoesntHave('history', fn (Builder $history) => $history
                ->where('from_status', AgreementAdjustmentStatus::Draft)
                ->where('to_status', AgreementAdjustmentStatus::Applied));
    }

    public function customerAgreement(): BelongsTo
    {
        return $this->belongsTo(CustomerAgreement::class, 'customer_agreement_id');
    }

    public function ownerAgreement(): BelongsTo
    {
        return $this->belongsTo(OwnerAgreement::class, 'owner_agreement_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'authorized_by_user_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(AgreementAdjustmentHistory::class, 'adjustment_id');
    }

    protected static function booted(): void
    {
        self::deleting(static fn () => throw new LogicException('Rental agreement adjustments cannot be deleted to preserve financial audit history. Void the adjustment instead.'));
        self::updating(static function (self $record): void {
            $originalStatus = $record->getRawOriginal('status');
            if ($originalStatus === AgreementAdjustmentStatus::Voided->value) {
                throw new LogicException('Voided agreement adjustments cannot be modified.');
            }
            if (in_array($originalStatus, [AgreementAdjustmentStatus::Authorized->value, AgreementAdjustmentStatus::Applied->value], true)) {
                $forbiddenDirty = ['adjustment_type', 'category', 'amount', 'original_amount', 'tax_amount', 'reason', 'customer_agreement_id', 'owner_agreement_id', 'tenant_id', 'organization_unit_id', 'actor_id'];
                if (array_intersect(array_keys($record->getDirty()), $forbiddenDirty) !== []) {
                    throw new LogicException('Authorized agreement adjustment facts are immutable. Void the adjustment instead.');
                }
            }
        });
    }
}
