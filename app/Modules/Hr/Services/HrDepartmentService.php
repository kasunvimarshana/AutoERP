<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Hr\Models\HrDepartment;
use Modules\Tenant\Models\TenantModel;

final class HrDepartmentService extends HrMasterService
{
    protected string $modelClass = HrDepartment::class;

    protected string $label = 'HR department';

    protected bool $hasSortOrder = true;

    protected function validateData(object $data): void
    {
        parent::validateData($data);
        if ($data->parentId !== null) {
            $parent = $this->eligibleParent($data->tenantId, $data->organizationUnitId, $data->parentId);
            if (! $parent->is_active) {
                throw new InvalidArgumentException('Parent department must be active.');
            }
        }
    }

    protected function attributes(object $data): array
    {
        return [...parent::attributes($data), 'parent_id' => $data->parentId];
    }

    public function update(Model $model, object $data): Model
    {
        return DB::transaction(function () use ($model, $data): Model {
            TenantModel::query()->whereKey($data->tenantId)->lockForUpdate()->firstOrFail();
            $seen = [(int) $model->getKey() => true];
            $parent = $data->parentId;
            while ($parent !== null) {
                if (isset($seen[$parent])) {
                    throw new InvalidArgumentException('The parent department would create a hierarchy cycle.');
                }
                $seen[$parent] = true;
                $parent = $this->eligibleParent((int) $model->tenant_id, $model->organization_unit_id, $parent)->parent_id;
            }

            return parent::update($model, $data);
        }, attempts: 3);
    }

    private function eligibleParent(int $tenant, ?int $workspace, int $id): HrDepartment
    {
        return HrDepartment::query()->forTenant($tenant, $workspace)
            ->when($workspace === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->lockForUpdate()->find($id) ?? throw new InvalidArgumentException('Select a parent department in the same workspace.');
    }
}
