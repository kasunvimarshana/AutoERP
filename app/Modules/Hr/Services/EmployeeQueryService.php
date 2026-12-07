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

use Illuminate\Container\Attributes\Tag;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Contracts\EmployeeArchiveBlockerInterface;
use Modules\Hr\Models\HrEmployee;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class EmployeeQueryService
{
    /** @param iterable<EmployeeArchiveBlockerInterface> $archiveBlockers */
    public function __construct(
        #[Tag(EmployeeArchiveBlockerInterface::TAG)] private readonly iterable $archiveBlockers,
    ) {}

    public function paginate(array $criteria, int $tenantId, ?int $organizationUnitId, int $perPage): LengthAwarePaginator
    {
        return $this->criteria($this->base($tenantId, $organizationUnitId), $criteria)
            ->with(['department', 'designation', 'employmentType'])
            ->orderBy('display_name')
            ->paginate($perPage);
    }

    public function find(int $id, int $tenantId, ?int $organizationUnitId): HrEmployee
    {
        return $this->employee($id, $tenantId, $organizationUnitId)->load(['department', 'designation', 'employmentType', 'reportingManager']);
    }

    public function employee(int $id, int $tenantId, ?int $organizationUnitId, bool $lock = false): HrEmployee
    {
        return $this->base($tenantId, $organizationUnitId)->when($lock, static fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    public function delete(HrEmployee $employee, int $rowVersion): void
    {
        DB::transaction(function () use ($employee, $rowVersion): void {
            $employee = HrEmployee::query()
                ->whereKey($employee->getKey())
                ->where('tenant_id', (int) $employee->tenant_id)
                ->when(
                    $employee->organization_unit_id === null,
                    static fn ($query) => $query->whereNull('organization_unit_id'),
                    static fn ($query) => $query->where('organization_unit_id', (int) $employee->organization_unit_id),
                )
                ->lockForUpdate()
                ->firstOrFail();

            if ($rowVersion !== (int) $employee->row_version) {
                throw new ConflictHttpException('Employee was changed by someone else. Reload before deleting.');
            }

            $this->assertUnused($employee);

            $employee->delete();
        });
    }

    private function assertUnused(HrEmployee $employee): void
    {
        $tenantId = (int) $employee->tenant_id;
        $employeeId = (int) $employee->getKey();

        if (HrEmployee::query()->where('tenant_id', $tenantId)->where('reporting_manager_id', $employeeId)->exists()) {
            throw new ConflictHttpException('Employee cannot be deleted while other employees report to them.');
        }

        if ($employee->attendanceRecords()->exists() || $employee->attendancePunches()->exists()
            || $employee->leaveRequests()->exists() || $employee->compOffClaims()->exists()
            || $employee->shiftAssignments()->exists()) {
            throw new ConflictHttpException('Employee cannot be deleted while referenced by HR operations. Deactivate the employee to retain their history.');
        }

        foreach ($this->archiveBlockers as $blocker) {
            $reason = $blocker->blockingReason($tenantId, $employeeId);
            if ($reason !== null) {
                throw new ConflictHttpException($reason);
            }
        }
    }

    public function lookup(array $criteria, int $tenantId, ?int $organizationUnitId, int $perPage, string $kind = 'all', ?int $userId = null): LengthAwarePaginator
    {
        $query = $this->criteria($this->base($tenantId, $organizationUnitId), $criteria);
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        if ($kind === 'active') {
            $query->active();
        }
        if (in_array($kind, ['available', 'service-available'], true)) {
            $query->available();
        }
        if ($kind === 'service-available') {
            $query->when(isset($criteria['at']), fn (Builder $q) => $q->whereDoesntHave('availabilities', function (Builder $availability) use ($criteria): void {
                $availability->whereIn('availability_status', ['assigned', 'on_leave', 'unavailable', 'suspended', 'inactive'])
                    ->where(fn (Builder $range) => $range->whereNull('starts_at')->orWhere('starts_at', '<=', $criteria['at']))
                    ->where(fn (Builder $range) => $range->whereNull('ends_at')->orWhere('ends_at', '>=', $criteria['at']));
            }));
        }

        return $query->with(['department', 'designation'])->orderBy('display_name')->paginate(min($perPage, 50));
    }

    public function lookupActiveIdentity(int $tenantId, ?int $organizationUnitId, string $search, int $perPage, bool $includeShared = true): LengthAwarePaginator
    {
        return $this->base($tenantId, $organizationUnitId)->active()
            ->when(! $includeShared && $organizationUnitId !== null, fn (Builder $query) => $query->where('organization_unit_id', $organizationUnitId))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $identity) => $identity
                ->where('employee_number', 'like', '%'.$search.'%')
                ->orWhere('display_name', 'like', '%'.$search.'%')))
            ->orderBy('display_name')->orderBy('id')
            ->paginate(min($perPage, 50), explode(',', HrEmployee::DISPLAY_COLUMNS));
    }

    private function base(int $tenantId, ?int $organizationUnitId): Builder
    {
        return HrEmployee::query()->forTenant($tenantId, $organizationUnitId);
    }

    private function criteria(Builder $query, array $criteria): Builder
    {
        $search = trim((string) ($criteria['search'] ?? ''));
        if ($search !== '') {
            $query->where(fn (Builder $q) => $q->where('employee_number', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->orWhere('display_name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%"));
        }
        foreach (['department_id', 'designation_id', 'employment_type_id', 'status', 'availability_status'] as $key) {
            if (isset($criteria[$key]) && $criteria[$key] !== '') {
                $query->where($key, $criteria[$key]);
            }
        }
        if (isset($criteria['designation_code']) && $criteria['designation_code'] !== '') {
            $query->whereHas('designation', fn (Builder $q) => $q->where('code', $criteria['designation_code']));
        }
        if (isset($criteria['exclude_designation_code']) && $criteria['exclude_designation_code'] !== '') {
            $query->whereHas('designation', fn (Builder $q) => $q->where('code', '!=', $criteria['exclude_designation_code']));
        }
        if (isset($criteria['skill_id'])) {
            $query->whereHas('skillAssignments', fn (Builder $q) => $q->where('skill_id', $criteria['skill_id']));
        }
        if (isset($criteria['certification_id'])) {
            $query->whereHas('certificationAssignments', fn (Builder $q) => $q->where('certification_id', $criteria['certification_id']));
        }
        if (isset($criteria['license_id'])) {
            $query->whereHas('licenseAssignments', fn (Builder $q) => $q->where('license_id', $criteria['license_id']));
        }

        return $query;
    }
}
