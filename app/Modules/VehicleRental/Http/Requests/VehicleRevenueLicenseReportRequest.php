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
use Modules\Vehicle\Enums\VehicleStatus;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\RentalFleetOwnership;
use Modules\VehicleRental\Enums\RevenueLicenceEvidence;
use Modules\VehicleRental\Enums\RevenueLicenceExpiryStatus;

final class VehicleRevenueLicenseReportRequest extends TenantScopedRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $merges = [];
        foreach (['start_date', 'end_date', 'status', 'vehicle_id', 'ownership_type', 'vehicle_status', 'evidence', 'warning_days', 'search', 'page'] as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $merges[$field] = null;
            }
        }

        if ($merges !== []) {
            $this->merge($merges);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'start_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT],
            'end_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, ...($this->filled('start_date') ? ['after_or_equal:start_date'] : [])],
            'status' => ['nullable', 'string', Rule::in(['all', ...array_column(RevenueLicenceExpiryStatus::cases(), 'value')])],
            'evidence' => ['nullable', Rule::enum(RevenueLicenceEvidence::class)],
            'ownership_type' => ['nullable', Rule::enum(RentalFleetOwnership::class)],
            'vehicle_status' => ['nullable', Rule::enum(VehicleStatus::class)],
            'warning_days' => ['nullable', 'integer', 'min:0'],
            'search' => ['nullable', 'string', 'max:255'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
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
