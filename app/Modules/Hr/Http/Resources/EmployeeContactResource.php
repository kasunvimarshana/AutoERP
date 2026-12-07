<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EmployeeContactResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->getKey(), 'row_version' => (int) ($this->row_version ?? 1), 'contact_name' => $this->contact_name, 'relationship' => $this->relationship, 'email' => $this->email, 'phone' => $this->phone, 'mobile' => $this->mobile, 'is_emergency_contact' => (bool) $this->is_emergency_contact, 'is_primary' => (bool) $this->is_primary, 'is_active' => (bool) $this->is_active, 'notes' => $this->notes];
    }
}
