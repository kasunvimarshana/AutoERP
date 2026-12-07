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
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleItemType;
use Modules\VehicleRental\Services\TwoStageInvoicingService;

final class BillingCycleRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        $requiresVersion = (($this->isMethod('POST') && ! str_ends_with($this->path(), 'billing-cycles') && ! str_ends_with($this->path(), 'preview')) || $this->isMethod('DELETE'));

        $item = $this->isMethod('POST') && str_ends_with($this->path(), '/items');
        $manualItem = $item && ! $this->filled('adjustment_target');

        return [
            'kind' => ['sometimes', Rule::enum(AgreementKind::class)],
            'agreement_id' => ['sometimes', 'integer', 'min:1'],
            'expected_version' => $requiresVersion
                ? ['required', 'integer', 'min:1']
                : ['sometimes', 'required', 'integer', 'min:1'],
            'period_from' => ['sometimes', 'required', 'date_format:'.AgreementFields::DATE_FORMAT],
            'period_until' => ['sometimes', 'required', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:period_from'],
            'billing_mode' => ['sometimes', 'string', 'in:without_running_chart,with_running_chart,monthly,weekly,daily,custom'],
            'finalization_mode' => ['sometimes', 'string', 'in:supplementary_invoice,consolidated_revision,supplementary,consolidated'],
            'chart_ids' => ['sometimes', 'array'],
            'chart_ids.*' => ['integer', 'min:1', 'distinct'],
            'item_type' => [Rule::requiredIf($manualItem), Rule::enum(BillingCycleItemType::class)],
            'category' => [Rule::requiredIf($manualItem), Rule::enum(BillingCycleItemCategory::class)],
            'quantity' => ['sometimes', 'numeric', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'],
            'unit_rate' => [Rule::requiredIf($manualItem), 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'description' => [Rule::requiredIf($item && ! $manualItem), 'string', 'max:255', 'not_regex:/\A(?:Adjustment \[ADJ-|Charge override \[|Expense recovery \[)/i'],
            'adjustment_target' => ['sometimes', 'string', Rule::in(array_keys(TwoStageInvoicingService::OVERRIDABLE_CHARGES))],
            'replacement_amount' => ['required_with:adjustment_target', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'preview_token' => [Rule::requiredIf(str_ends_with($this->path(), '/finalize') && $this->filled('line_choices')), 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'document_preview_token' => ['sometimes', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            ...OwnerSettlementBillRequest::lineChoiceRules(),
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'driver_employee_id' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'issue_initial_invoice' => ['sometimes', 'boolean'],
            'use_existing_base_invoice' => ['sometimes', 'boolean'],
            'invoice_date' => ['sometimes', 'date_format:'.AgreementFields::DATE_FORMAT],
            'due_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:invoice_date'],
            'exchange_rate' => ['sometimes', 'decimal:0,6', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'],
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
