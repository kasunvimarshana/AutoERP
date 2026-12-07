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

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Models\HrAttendancePeriodClosure;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Modules\Tenant\Models\TenantModel;

final class AttendancePeriodService
{
    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    public function lockForAttendanceWrite(int $tenantId): void
    {
        TenantModel::query()->whereKey($tenantId)->sharedLock()->firstOrFail(['id']);
    }

    /** @param list<string> $dates */
    public function includesAny(HrEmployee $employee, array $dates): bool
    {
        if ($dates === []) {
            return false;
        }

        $closures = HrAttendancePeriodClosure::query()
            ->where('tenant_id', $employee->tenant_id)
            ->when($employee->organization_unit_id !== null, static fn ($query) => $query->where(
                static fn ($scope) => $scope->whereNull('organization_unit_id')->orWhere('organization_unit_id', $employee->organization_unit_id),
            ))
            ->where('start_date', '<=', max($dates))
            ->where('end_date', '>=', min($dates))
            ->sharedLock()->get(['start_date', 'end_date']);
        foreach ($closures as $closure) {
            foreach ($dates as $date) {
                if ($date >= $closure->start_date && $date <= $closure->end_date) {
                    return true;
                }
            }
        }

        return false;
    }

    public function close(int $tenantId, string $start, string $end, ?int $organizationUnitId, ?int $closedBy): int
    {
        if ($start > $end || $end > $this->timezones->todayDateString($tenantId, $organizationUnitId)) {
            throw new InvalidArgumentException('Select an attendance period that ends today or earlier, with the end on or after the start.');
        }

        return DB::transaction(function () use ($tenantId, $start, $end, $organizationUnitId, $closedBy): int {
            TenantModel::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail(['id']);
            HrAttendancePeriodClosure::query()->firstOrCreate([
                'tenant_id' => $tenantId,
                'organization_scope_key' => $organizationUnitId ?? 0,
                'start_date' => $start,
                'end_date' => $end,
            ], [
                'organization_unit_id' => $organizationUnitId,
                'closed_by' => $closedBy,
            ]);

            return HrAttendanceRecord::query()->forTenant($tenantId, $organizationUnitId)
                ->whereDate('attendance_date', '>=', $start)->whereDate('attendance_date', '<=', $end)
                ->where('lock_status', AttendanceLockStatus::Open)
                ->increment('row_version', 1, ['lock_status' => AttendanceLockStatus::Finalized->value]);
        }, attempts: 3);
    }
}
