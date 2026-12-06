<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\RentalDocumentBalanceStatus;

final class RentalBillingDocumentRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        if ($this->isMethod('PUT')) {
            return [
                'expected_version' => ['required', 'integer', 'min:1'],
                'due_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT],
                'notes' => ['nullable', 'string', 'max:1000'],
            ];
        }

        if ($this->isMethod('POST') && str_ends_with($this->path(), 'cancel')) {
            return [
                'expected_version' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:5', 'max:1000'],
            ];
        }

        if ($this->isMethod('POST') && str_ends_with($this->path(), 'quotation-preview')) {
            $decimal = 'regex:'.AgreementFields::DECIMAL_PATTERN;

            return [
                'billing_cycle_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'agreement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'customer_agreement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'period_from' => ['sometimes', 'nullable', 'date_format:'.AgreementFields::DATE_FORMAT],
                'period_until' => ['sometimes', 'nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:period_from'],
                'custody_days' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'base_rent_amount' => ['sometimes', 'nullable', $decimal],
                'driver_rate' => ['sometimes', 'nullable', $decimal],
                'excess_km' => ['sometimes', 'nullable', $decimal],
                'excess_km_rate' => ['sometimes', 'nullable', $decimal],
                'normal_ot_hours' => ['sometimes', 'nullable', $decimal],
                'normal_ot_rate' => ['sometimes', 'nullable', $decimal],
                'double_ot_hours' => ['sometimes', 'nullable', $decimal],
                'double_ot_rate' => ['sometimes', 'nullable', $decimal],
                'triple_ot_hours' => ['sometimes', 'nullable', $decimal],
                'triple_ot_rate' => ['sometimes', 'nullable', $decimal],
                'night_outs' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'night_out_rate' => ['sometimes', 'nullable', $decimal],
                'tolls_amount' => ['sometimes', 'nullable', $decimal],
                'additions' => ['sometimes', 'array'],
                'additions.*.description' => ['required_with:additions', 'string', 'max:255'],
                'additions.*.amount' => ['required_with:additions', $decimal],
                'additions.*.category' => ['sometimes', 'nullable', 'string', 'max:50'],
                'deductions' => ['sometimes', 'array'],
                'deductions.*.description' => ['required_with:deductions', 'string', 'max:255'],
                'deductions.*.amount' => ['required_with:deductions', $decimal],
                'deductions.*.category' => ['sometimes', 'nullable', 'string', 'max:50'],
                'tax_rate' => ['sometimes', 'nullable', 'numeric', $decimal, 'max:100'],
            ];
        }

        if ($this->isMethod('POST') && str_ends_with($this->path(), 'owner-bill-preview')) {
            return [
                'owner_agreement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'agreement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'period_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'period_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'invoice_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'wht_rate' => ['sometimes', 'nullable', 'decimal:0,6', 'min:0', 'max:100'],
                'include_maintenance_chargebacks' => ['sometimes', 'boolean'],
                ...OwnerSettlementBillRequest::lineOverrideRules(),
                ...OwnerSettlementBillRequest::lineChoiceRules(),
            ];
        }

        return [
            'direction' => ['sometimes', 'nullable', 'string', Rule::enum(InvoiceDirection::class)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', Rule::enum(InvoiceStatus::class)],
            'balance_status' => ['sometimes', 'nullable', 'string', Rule::enum(RentalDocumentBalanceStatus::class)],
            'date_from' => ['sometimes', 'nullable', 'date_format:'.AgreementFields::DATE_FORMAT],
            'date_to' => ['sometimes', 'nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:date_from'],
            'agreement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'party_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function context(): AgreementContext
    {
        if ($this->organizationUnitId() === null || $this->currentUserId() === null) {
            throw ValidationException::withMessages(['context' => ['Select an organization and sign in before using Rental.']]);
        }

        return new AgreementContext($this->tenantId(), $this->organizationUnitId(), $this->currentUserId());
    }

    public function expectedVersion(): int
    {
        if (! $this->filled('expected_version')) {
            throw ValidationException::withMessages(['expected_version' => ['Reload the record and supply its current version.']]);
        }

        return (int) $this->input('expected_version');
    }
}
