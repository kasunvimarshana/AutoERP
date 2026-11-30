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
use Modules\VehicleRental\Data\AgreementContext;

final class VehicleDriverReassignmentRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return [
                'customer_agreement_id' => ['nullable', 'integer', 'min:1'],
            ];
        }

        $replacement = $this->routeIs('vehicle-rental.replace-vehicle');

        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'driver_employee_id' => [Rule::requiredIf(! $replacement), 'integer', 'min:1'],
            'new_vehicle_id' => [Rule::requiredIf($replacement && ! $this->filled('vehicle_id')), 'integer', 'min:1'],
            'vehicle_id' => ['sometimes', 'required_without:new_vehicle_id', 'integer', 'min:1'],
            'new_owner_agreement_id' => ['nullable', 'integer'],
            'owner_agreement_id' => ['nullable', 'integer'],
            'new_handover_odometer' => ['nullable', 'numeric'],
            'handover_odometer' => ['nullable', 'numeric'],
            'return_odometer' => ['nullable', 'numeric'],
            'cutover_at' => [Rule::requiredIf($replacement && ! $this->filled('starts_at')), 'date'],
            'starts_at' => ['sometimes', 'required_without:cutover_at', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'effective_at' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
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
