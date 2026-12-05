<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Http\Requests;

use Modules\Core\Http\Requests\TenantScopedRequest;

class SequenceScopeRequest extends TenantScopedRequest
{
    public function sequenceOrganizationUnitId(): ?int
    {
        return $this->boolean('tenant_wide') ? null : $this->organizationUnitId();
    }

    public function rules(): array
    {
        return ['tenant_wide' => ['sometimes', 'boolean']];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge(['organization_unit_id' => $this->sequenceOrganizationUnitId()]);
    }
}
