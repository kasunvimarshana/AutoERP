<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Enums\EmployeeStatus;

final class HrEmployeeStatusHistory extends TenantOwnedModel
{
    protected $table = 'hr_employee_status_histories';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('Employee status history cannot be updated or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['tenant_id' => 'integer', 'organization_unit_id' => 'integer', 'employee_id' => 'integer', 'old_status' => EmployeeStatus::class, 'new_status' => EmployeeStatus::class, 'changed_by' => 'integer', 'changed_at' => 'datetime']);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }
}
