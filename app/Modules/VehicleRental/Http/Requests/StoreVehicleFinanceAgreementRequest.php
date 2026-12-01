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

final class StoreVehicleFinanceAgreementRequest extends TenantScopedRequest
{
    private const CONTRACT_DATE = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?)?$/D';

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $merges = [];
        foreach ([
            'agreement_number',
            'initial_deposit_amount',
            'residual_value',
            'interest_method',
            'payment_term_days',
            'tax_group_id',
            'remarks',
        ] as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $merges[$field] = null;
            }
        }

        if ($this->has('schedule') && is_array($this->input('schedule'))) {
            $normalizedSchedule = [];
            foreach ($this->input('schedule') as $index => $row) {
                if (is_array($row)) {
                    foreach (['installment_number', 'fee_due', 'tax_due'] as $field) {
                        if (array_key_exists($field, $row) && is_string($row[$field]) && trim($row[$field]) === '') {
                            $row[$field] = null;
                        }
                    }
                    $normalizedSchedule[$index] = $row;
                } else {
                    $normalizedSchedule[$index] = $row;
                }
            }
            $merges['schedule'] = $normalizedSchedule;
        }

        if ($merges !== []) {
            $this->merge($merges);
        }
    }

    public function rules(): array
    {
        return [
            'agreement_number' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['required', 'integer'],
            'vehicle_id' => ['required', 'integer'],
            'agreement_date' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['required', 'date', 'regex:'.self::CONTRACT_DATE],
            'matures_at' => ['required', 'date', 'regex:'.self::CONTRACT_DATE],
            'currency_id' => ['required', 'integer'],
            'principal_amount' => ['bail', 'required', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'],
            'initial_deposit_amount' => ['nullable', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'residual_value' => ['nullable', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'interest_method' => ['nullable', 'string', Rule::in(['flat', 'reducing'])],
            'annual_interest_rate' => ['required', 'regex:/^(?:0|[1-9]\d{0,5})(?:\.\d{1,6})?$/D'],
            'installment_frequency' => ['required', 'string', Rule::in(['weekly', 'monthly', 'quarterly', 'yearly'])],
            'installment_count' => ['required', 'integer', 'min:1', 'max:'.AgreementFields::MAX_FINANCE_INSTALLMENTS],
            'payment_term_days' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'tax_group_id' => ['nullable', 'integer'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'schedule' => ['nullable', 'array', 'list', 'max:'.AgreementFields::MAX_FINANCE_INSTALLMENTS],
            'schedule.*' => ['required', 'array'],
            'schedule.*.installment_number' => ['nullable', 'integer', 'min:1'],
            'schedule.*.due_date' => ['required', 'date_format:Y-m-d'],
            'schedule.*.principal_due' => ['required', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'schedule.*.interest_due' => ['required', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'schedule.*.fee_due' => ['nullable', 'regex:'.AgreementFields::DECIMAL_PATTERN],
            'schedule.*.tax_due' => ['nullable', 'regex:'.AgreementFields::DECIMAL_PATTERN],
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
