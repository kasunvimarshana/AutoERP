<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Vehicle\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Vehicle\DTOs\CreateVehicleData;
use Modules\Vehicle\Enums\VehicleAttributeDataType;
use Modules\Vehicle\Enums\VehicleDocumentStatus;
use Modules\Vehicle\Enums\VehicleDocumentType;
use Modules\Vehicle\Enums\VehicleOwnershipType;
use Modules\Vehicle\Enums\VehicleOwnerType;
use Modules\Vehicle\Http\Requests\Concerns\MapsVehicleData;

final class StoreVehicleWithRelationsRequest extends TenantScopedRequest
{
    use MapsVehicleData;

    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'integer', 'min:1'],
            'organization_unit_id' => ['nullable', 'integer', 'min:1'],
            'vehicle' => ['required', 'array'],
            ...StoreVehicleRequest::vehicleRules('vehicle.'),
            'documents' => ['nullable', 'array'],
            'documents.*.document_type' => ['required', Rule::enum(VehicleDocumentType::class)],
            'documents.*.document_number' => ['nullable', 'string', 'max:150'],
            'documents.*.issued_date' => ['nullable', 'date_format:Y-m-d'],
            'documents.*.expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:documents.*.issued_date'],
            'documents.*.file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
            'documents.*.file_path' => ['prohibited'],
            'documents.*.status' => ['nullable', Rule::enum(VehicleDocumentStatus::class)],
            'documents.*.notes' => ['nullable', 'string'],
            'attributes' => ['nullable', 'array'],
            'attributes.*.attribute_key' => ['required', 'string', 'max:150'],
            'attributes.*.attribute_value' => ['nullable', 'string'],
            'attributes.*.data_type' => ['nullable', Rule::enum(VehicleAttributeDataType::class)],
            'attributes.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'ownerships' => ['nullable', 'array'],
            'ownerships.*.owner_type' => ['required', Rule::enum(VehicleOwnerType::class)],
            'ownerships.*.owner_id' => ['nullable', 'integer', 'min:1', 'required_unless:ownerships.*.owner_type,company', 'prohibited_if:ownerships.*.owner_type,company'],
            'ownerships.*.ownership_type' => ['required', Rule::enum(VehicleOwnershipType::class)],
            'ownerships.*.started_at' => ['required', 'date'],
            'ownerships.*.ended_at' => ['nullable', 'date', 'after:ownerships.*.started_at'],
            'ownerships.*.is_current' => ['nullable', 'boolean'],
            'ownerships.*.notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function toData(): CreateVehicleData
    {
        $validated = $this->validated();

        return $this->mapVehicleData((array) $validated['vehicle'], $validated);
    }
}
