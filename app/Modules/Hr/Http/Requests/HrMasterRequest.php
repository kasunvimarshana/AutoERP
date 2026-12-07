<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Requests;

use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\DTOs\HrCertificationData;
use Modules\Hr\DTOs\HrDepartmentData;
use Modules\Hr\DTOs\HrDesignationData;
use Modules\Hr\DTOs\HrEmploymentTypeData;
use Modules\Hr\DTOs\HrLicenseData;
use Modules\Hr\DTOs\HrSkillData;

final class HrMasterRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        $write = in_array($this->method(), ['POST', 'PUT', 'PATCH'], true);
        $versioned = in_array($this->method(), ['PUT', 'PATCH', 'DELETE'], true);

        return ['tenant_id' => ['required', 'integer', 'min:1'], 'organization_unit_id' => ['nullable', 'integer', 'min:1'], 'parent_id' => ['nullable', 'integer', 'min:1'], 'code' => [$write ? 'required' : 'nullable', 'string', 'max:80'], 'name' => [$write ? 'required' : 'nullable', 'string', 'max:150'], 'description' => ['nullable', 'string'], 'is_active' => ['nullable', 'boolean'], 'sort_order' => ['nullable', 'integer', 'min:0'], 'expected_version' => [$versioned ? 'required_without:row_version' : 'nullable', 'integer', 'min:1'], 'row_version' => ['sometimes', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']];
    }

    public function toData(string $type): object
    {
        $expectedVersion = $this->expectedVersion();
        $args = ['tenantId' => $this->tenantId(), 'code' => (string) $this->input('code'), 'name' => (string) $this->input('name'), 'organizationUnitId' => $this->organizationUnitId(), 'description' => $this->filled('description') ? (string) $this->input('description') : null, 'isActive' => (bool) $this->input('is_active', true), 'expectedVersion' => $expectedVersion];

        return match ($type) {
            HrDepartmentData::class => new HrDepartmentData(...$args, parentId: $this->filled('parent_id') ? (int) $this->input('parent_id') : null, sortOrder: (int) $this->input('sort_order', 0)), HrDesignationData::class => new HrDesignationData(...$args, sortOrder: (int) $this->input('sort_order', 0)), HrEmploymentTypeData::class => new HrEmploymentTypeData(...$args, sortOrder: (int) $this->input('sort_order', 0)), HrSkillData::class => new HrSkillData(...$args), HrCertificationData::class => new HrCertificationData(...$args), HrLicenseData::class => new HrLicenseData(...$args)
        };
    }

    public function expectedVersion(): ?int
    {
        $version = $this->validated('expected_version') ?? $this->validated('row_version');

        return $version === null ? null : (int) $version;
    }
}
