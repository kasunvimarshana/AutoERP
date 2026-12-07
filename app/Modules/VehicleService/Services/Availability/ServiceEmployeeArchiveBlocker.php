<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleService\Services\Availability;

use Modules\Hr\Contracts\EmployeeArchiveBlockerInterface;
use Modules\VehicleService\Models\VehicleServiceJob;
use Modules\VehicleService\Models\VehicleServiceLineEmployee;

final class ServiceEmployeeArchiveBlocker implements EmployeeArchiveBlockerInterface
{
    public function blockingReason(int $tenantId, int $employeeId): ?string
    {
        if (VehicleServiceJob::query()->withTrashed()->where('tenant_id', $tenantId)->where('supervisor_employee_id', $employeeId)->exists()) {
            return 'Employee cannot be deleted while assigned as supervisor in service jobs.';
        }

        if (VehicleServiceLineEmployee::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->exists()) {
            return 'Employee cannot be deleted while assigned to service job lines.';
        }

        return null;
    }
}
