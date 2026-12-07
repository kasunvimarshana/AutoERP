<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Modules\Hr\Contracts\EmployeeArchiveBlockerInterface;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleRentalReassignment;

final class RentalEmployeeArchiveBlocker implements EmployeeArchiveBlockerInterface
{
    public function blockingReason(int $tenantId, int $employeeId): ?string
    {
        if (RunningChart::query()->where('tenant_id', $tenantId)->where('driver_employee_id', $employeeId)->exists()) {
            return 'Employee cannot be deleted while assigned as driver in vehicle rental running charts.';
        }

        if (VehicleRentalReassignment::query()->where('tenant_id', $tenantId)
            ->where(static fn ($drivers) => $drivers->where('previous_driver_employee_id', $employeeId)->orWhere('new_driver_employee_id', $employeeId))
            ->exists()) {
            return 'Employee cannot be deleted while referenced in driver reassignments.';
        }

        return null;
    }
}
