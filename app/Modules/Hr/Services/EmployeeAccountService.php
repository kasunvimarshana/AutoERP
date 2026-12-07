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

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Audit\Constants\AuditEventCategory;
use Modules\Audit\Contracts\AuditRecorderInterface;
use Modules\Audit\Data\AuditEventData;
use Modules\Hr\Models\HrEmployee;
use Modules\User\Constants\UserOrganizationUnitStatus;
use Modules\User\Constants\UserStatus;
use Modules\User\Models\UserModel;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class EmployeeAccountService
{
    public function __construct(private readonly AuditRecorderInterface $audit) {}

    public function lookup(HrEmployee $employee, ?int $workspace, string $search, int $perPage): LengthAwarePaginator
    {
        $occupied = HrEmployee::query()->whereNotNull('user_id')->whereKeyNot($employee->getKey())->select('user_id');

        return $this->eligibleAccounts($employee, $workspace)
            ->whereNotIn('id', $occupied)
            ->when($search !== '', static fn (Builder $query) => $query->where(static fn (Builder $names) => $names
                ->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->paginate($perPage, ['id', 'first_name', 'last_name', 'email']);
    }

    public function link(HrEmployee $employee, ?int $workspace, ?int $accountId, int $rowVersion): HrEmployee
    {
        return DB::transaction(function () use ($employee, $workspace, $accountId, $rowVersion): HrEmployee {
            $employee = HrEmployee::query()->forTenant((int) $employee->tenant_id, $workspace)
                ->lockForUpdate()->findOrFail($employee->getKey());

            if ($employee->row_version !== $rowVersion) {
                throw new ConflictHttpException('The employee changed. Reload before linking a sign-in account.');
            }
            $previousAccount = $employee->user_id;
            if ($previousAccount === $accountId) {
                return $employee;
            }

            if ($accountId !== null) {
                if ($this->eligibleAccounts($employee, $workspace)->lockForUpdate()->find($accountId) === null) {
                    throw ValidationException::withMessages(['user_id' => ['Select an active account with access to this organization unit.']]);
                }
                if (HrEmployee::query()->whereKeyNot($employee->getKey())->where('user_id', $accountId)->exists()) {
                    throw ValidationException::withMessages(['user_id' => ['This account is already linked to an employee.']]);
                }
            }

            $employee->update(['user_id' => $accountId, 'row_version' => $rowVersion + 1]);
            $this->audit->record(new AuditEventData(
                eventName: 'hr.employee.account_changed',
                eventCategory: AuditEventCategory::AUTHORIZATION,
                sourceModule: 'hr',
                subjectType: 'employee',
                subjectId: (string) $employee->getKey(),
                subjectReference: $employee->employee_number,
                changes: ['before' => ['user_id' => $previousAccount], 'after' => ['user_id' => $accountId]],
            ));

            return $employee;
        }, attempts: 3);
    }

    private function eligibleAccounts(HrEmployee $employee, ?int $workspace): Builder
    {
        $organizationUnitId = $employee->organization_unit_id ?? $workspace;

        return UserModel::query()->where('tenant_id', $employee->tenant_id)->where('status', UserStatus::ACTIVE)
            ->when($organizationUnitId !== null, static fn (Builder $users) => $users->whereHas('organizationUnitAssignments',
                static fn (Builder $units) => $units->where('organization_unit_id', $organizationUnitId)->where('status', UserOrganizationUnitStatus::ACTIVE)));
    }
}
