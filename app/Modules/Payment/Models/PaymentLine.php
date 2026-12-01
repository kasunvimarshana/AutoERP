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
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\OrganizationUnit\Models\OrganizationUnitModel;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Tenant\Models\TenantModel;

final class PaymentLine extends TenantOwnedModel
{
    protected $table = 'payment_lines';

    protected static function booted(): void
    {
        self::updating(static function (PaymentLine $line): void {
            $payment = $line->relationLoaded('payment') ? $line->payment : $line->payment()->first();
            $status = $payment?->document_status instanceof PaymentDocumentStatus
                ? $payment->document_status
                : ($payment?->document_status !== null ? PaymentDocumentStatus::tryFrom((string) $payment->document_status) : null);

            if ($payment && $status !== null && $status !== PaymentDocumentStatus::Draft) {
                $immutableAttributes = [
                    'payment_id',
                    'tenant_id',
                    'organization_unit_id',
                    'line_number',
                    'payment_method_id',
                    'payment_method_code_snapshot',
                    'payment_method_name_snapshot',
                    'payment_method_type_snapshot',
                    'requires_reference_snapshot',
                    'requires_instrument_details_snapshot',
                    'amount',
                    'instrument_direction',
                    'instrument_number',
                    'instrument_date',
                    'external_bank_name',
                    'external_bank_branch',
                ];
                if ($line->isDirty($immutableAttributes)
                    || ($line->metadata['payee_name'] ?? null) !== ($line->getOriginal('metadata')['payee_name'] ?? null)) {
                    throw new LogicException('Financial attributes of non-draft payment lines are immutable in place.');
                }
            }
        });

        self::deleting(static function (PaymentLine $line): void {
            $payment = $line->relationLoaded('payment') ? $line->payment : $line->payment()->first();
            $status = $payment?->document_status instanceof PaymentDocumentStatus
                ? $payment->document_status
                : ($payment?->document_status !== null ? PaymentDocumentStatus::tryFrom((string) $payment->document_status) : null);

            if ($payment && $status !== null && $status !== PaymentDocumentStatus::Draft) {
                throw new LogicException('Lines of non-draft payments cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'payment_id' => 'integer',
            'line_number' => 'integer',
            'payment_method_id' => 'integer',
            'requires_reference_snapshot' => 'boolean',
            'requires_instrument_details_snapshot' => 'boolean',
            'amount' => 'decimal:6',
            'cleared_amount' => 'decimal:6',
            'instrument_date' => 'date',
            'deposit_date' => 'date',
            'realized_date' => 'date',
            'clearing_date' => 'date',
            'bounced_date' => 'date',
            'returned_date' => 'date',
            'metadata' => 'array',
        ]);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(TenantModel::class, 'tenant_id');
    }

    public function organizationUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnitModel::class, 'organization_unit_id');
    }
}
