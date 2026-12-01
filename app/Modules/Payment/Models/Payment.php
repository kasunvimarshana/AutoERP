<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\OrganizationUnit\Models\OrganizationUnitModel;
use Modules\Payment\Enums\PaymentAllocationState;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentInstrumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentType;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\Tenant\Models\TenantModel;

final class Payment extends TenantOwnedModel
{
    use SoftDeletes;

    protected $table = 'payments';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'party_id' => 'integer',
            'source_id' => 'integer',
            'currency_id' => 'integer',
            'reversal_payment_id' => 'integer',
            'original_payment_id' => 'integer',
            'payment_type' => PaymentType::class,
            'direction' => PaymentDirection::class,
            'document_status' => PaymentDocumentStatus::class,
            'allocation_status' => PaymentAllocationState::class,
            'posting_status' => PaymentPostingStatus::class,
            'instrument_status' => PaymentInstrumentStatus::class,
            'payment_date' => 'date',
            'cheque_date' => 'date',
            'exchange_rate' => 'decimal:6',
            'total_amount' => 'decimal:6',
            'allocated_amount' => 'decimal:6',
            'unapplied_amount' => 'decimal:6',
            'refunded_amount' => 'decimal:6',
            'metadata' => 'array',
            'created_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'voided_by' => 'integer',
            'voided_at' => 'datetime',
            'reversed_by' => 'integer',
            'reversed_at' => 'datetime',
        ]);
    }

    protected static function booted(): void
    {
        self::updating(static function (Payment $payment): void {
            $originalStatus = $payment->getOriginal('document_status');
            $originalStatusEnum = $originalStatus instanceof PaymentDocumentStatus
                ? $originalStatus
                : ($originalStatus !== null ? PaymentDocumentStatus::tryFrom((string) $originalStatus) : null);

            if ($originalStatusEnum !== null && $originalStatusEnum !== PaymentDocumentStatus::Draft) {
                $immutableAttributes = [
                    'payment_number',
                    'payment_date',
                    'payment_type',
                    'direction',
                    'party_id',
                    'party_type',
                    'currency_id',
                    'exchange_rate',
                    'total_amount',
                    'tenant_id',
                    'organization_unit_id',
                    'party_number_snapshot',
                    'party_code_snapshot',
                    'party_name_snapshot',
                    'party_email_snapshot',
                    'party_phone_snapshot',
                    'currency_code_snapshot',
                    'currency_name_snapshot',
                    'currency_symbol_snapshot',
                    'source_type',
                    'source_id',
                    'cheque_number',
                    'cheque_date',
                    'payee_name',
                ];
                if ($payment->isDirty($immutableAttributes)) {
                    throw new LogicException('Historical posted payment financial attributes are immutable in place. Use governed reversal or adjustment.');
                }
            }
        });

        self::deleting(static function (Payment $payment): void {
            if ($payment->chequePrintLogs()->exists()) {
                throw new LogicException('Payments with printed cheques cannot be deleted.');
            }

            $status = $payment->document_status instanceof PaymentDocumentStatus
                ? $payment->document_status
                : PaymentDocumentStatus::from((string) $payment->document_status);

            if ($status !== PaymentDocumentStatus::Draft) {
                throw new LogicException('Only draft payments can be archived.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(TenantModel::class, 'tenant_id');
    }

    public function organizationUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnitModel::class, 'organization_unit_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(CurrencyModel::class, 'currency_id');
    }

    public function originalPayment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_payment_id');
    }

    public function reversalPayment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_payment_id');
    }

    public function refundPayments(): HasMany
    {
        return $this->hasMany(self::class, 'original_payment_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PaymentLine::class, 'payment_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    public function unappliedBalance(): HasOne
    {
        return $this->hasOne(PaymentUnappliedBalance::class, 'payment_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(PaymentReversal::class, 'payment_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'payment_id');
    }

    public function chequePrintLogs(): HasMany
    {
        return $this->hasMany(ChequePrintLog::class, 'payment_id');
    }

    public function lifecycleEvents(): HasMany
    {
        return $this->hasMany(PaymentLifecycleEvent::class, 'payment_id');
    }
}
