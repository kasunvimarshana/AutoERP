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

use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\VehicleRental\Data\AgreementContext;

final class OwnerSettlementBillRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        return [
            'owner_agreement_id' => ['required', 'integer', 'min:1'],
            'expected_version' => ['required_with:line_overrides', 'integer', 'min:1'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'invoice_date' => ['sometimes', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'wht_rate' => ['sometimes', 'decimal:0,6', 'min:0', 'max:100'],
            'exchange_rate' => ['sometimes', 'decimal:0,6', 'gt:0'],
            'preview_token' => ['required_with:line_overrides', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            ...self::lineOverrideRules(),
        ];
    }

    public static function lineOverrideRules(): array
    {
        return [
            'line_overrides' => ['sometimes', 'array', 'max:100'],
            'line_overrides.*' => ['required', 'array:line_number,original_key,amount,reason'],
            'line_overrides.*.line_number' => ['required', 'integer', 'min:1', 'distinct'],
            'line_overrides.*.original_key' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'line_overrides.*.amount' => ['required', 'decimal:0,6', 'regex:/\A\d{1,14}(?:\.\d{1,6})?\z/'],
            'line_overrides.*.reason' => ['required', 'string', 'max:255'],
        ];
    }

    public function context(): AgreementContext
    {
        if ($this->organizationUnitId() === null || $this->currentUserId() === null) {
            throw ValidationException::withMessages(['context' => ['Select an organization and sign in before using Rental.']]);
        }

        return new AgreementContext($this->tenantId(), $this->organizationUnitId(), $this->currentUserId());
    }
}
