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

use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\CompOffClaimData;
use Modules\Hr\DTOs\EmployeeDocumentData;
use Modules\Hr\DTOs\LeavePolicyData;
use Modules\Hr\DTOs\LeaveRequestData;
use Modules\Hr\DTOs\LeaveTypeData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\CompOffStatus;
use Modules\Hr\Enums\EmployeeDocumentType;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveAccrualFrequency;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrCompOffClaim;
use Modules\Hr\Models\HrDepartment;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmploymentType;
use Modules\Hr\Models\HrLeaveBalance;
use Modules\Hr\Models\HrLeavePolicy;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Models\HrShiftRotationAssignment;
use Modules\Tenant\Models\TenantModel;

final class LeaveManagementService
{
    public function __construct(
        private readonly AttendanceCalculationEngine $calculationEngine,
        private readonly ShiftRosterService $rosterService,
        private readonly CompOffEntitlementService $compOff,
        private readonly LeaveAccrualService $accrual,
        private readonly LeaveCarryForwardService $carryForward,
        private readonly TimezoneResolverInterface $timezones,
        private readonly AttendancePeriodService $periods,
        private readonly EmployeeDocumentService $documents,
    ) {}

    public function createLeaveType(int $tenantId, LeaveTypeData $data): HrLeaveType
    {
        return HrLeaveType::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'is_paid' => $data->isPaid,
            'requires_attachment' => $data->requiresAttachment,
            'attachment_mandatory_after_days' => $data->attachmentMandatoryAfterDays,
            'allow_half_day' => $data->allowHalfDay,
            'allow_hourly' => $data->allowHourly,
            'is_compensatory' => $data->isCompensatory,
            'sandwich_rule_applied' => $data->sandwichRuleApplied,
            'status' => $data->status,
            'row_version' => 1,
        ])->refresh();
    }

    public function updateLeaveType(HrLeaveType $leaveType, LeaveTypeData $data): HrLeaveType
    {
        $leaveType->update([
            'row_version' => $leaveType->row_version + 1,
            'organization_unit_id' => $data->organizationUnitId ?? $leaveType->organization_unit_id,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'is_paid' => $data->isPaid,
            'requires_attachment' => $data->requiresAttachment,
            'attachment_mandatory_after_days' => $data->attachmentMandatoryAfterDays,
            'allow_half_day' => $data->allowHalfDay,
            'allow_hourly' => $data->allowHourly,
            'is_compensatory' => $data->isCompensatory,
            'sandwich_rule_applied' => $data->sandwichRuleApplied,
            'status' => $data->status,
        ]);

        return $leaveType->refresh();
    }

    public function deleteLeaveType(HrLeaveType $leaveType): void
    {
        $hasUsage = HrLeaveRequest::query()
            ->where('tenant_id', $leaveType->tenant_id)
            ->where('leave_type_id', $leaveType->getKey())
            ->exists()
            || HrLeavePolicy::query()
                ->where('tenant_id', $leaveType->tenant_id)
                ->where('leave_type_id', $leaveType->getKey())
                ->exists()
            || HrLeaveBalance::query()
                ->where('tenant_id', $leaveType->tenant_id)
                ->where('leave_type_id', $leaveType->getKey())
                ->exists();

        if ($hasUsage) {
            throw new InvalidArgumentException('Cannot delete leave type because it is referenced by leave policies, balances, or requests.');
        }

        $leaveType->delete();
    }

    public function createLeavePolicy(int $tenantId, LeavePolicyData $data): HrLeavePolicy
    {
        return DB::transaction(function () use ($tenantId, $data): HrLeavePolicy {
            $this->lockPolicyReferences($tenantId, $data, $data->organizationUnitId);

            return HrLeavePolicy::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $data->organizationUnitId,
                'leave_type_id' => $data->leaveTypeId,
                'department_id' => $data->departmentId,
                'employment_type_id' => $data->employmentTypeId,
                'name' => $data->name,
                'annual_allocation_days' => $data->annualAllocationDays,
                'accrual_frequency' => $data->accrualFrequency,
                'max_carry_forward_days' => $data->maxCarryForwardDays,
                'carry_forward_expiry_months' => $data->carryForwardExpiryMonths,
                'max_consecutive_days' => $data->maxConsecutiveDays,
                'probation_restricted' => $data->probationRestricted,
                'effective_from' => $data->effectiveFrom,
                'effective_to' => $data->effectiveTo,
                'row_version' => 1,
            ])->refresh();
        });
    }

    public function updateLeavePolicy(HrLeavePolicy $policy, LeavePolicyData $data): HrLeavePolicy
    {
        $workspaceId = $data->organizationUnitId ?? $policy->organization_unit_id;
        $this->lockPolicyReferences((int) $policy->tenant_id, $data, $workspaceId);

        $policy->update([
            'row_version' => $policy->row_version + 1,
            'organization_unit_id' => $workspaceId,
            'leave_type_id' => $data->leaveTypeId,
            'department_id' => $data->departmentId,
            'employment_type_id' => $data->employmentTypeId,
            'name' => $data->name,
            'annual_allocation_days' => $data->annualAllocationDays,
            'accrual_frequency' => $data->accrualFrequency,
            'max_carry_forward_days' => $data->maxCarryForwardDays,
            'carry_forward_expiry_months' => $data->carryForwardExpiryMonths,
            'max_consecutive_days' => $data->maxConsecutiveDays,
            'probation_restricted' => $data->probationRestricted,
            'effective_from' => $data->effectiveFrom,
            'effective_to' => $data->effectiveTo,
        ]);

        return $policy->refresh();
    }

    private function lockPolicyReferences(int $tenantId, LeavePolicyData $data, ?int $workspaceId): void
    {
        $errors = [];
        if (HrLeaveType::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->find($data->leaveTypeId, ['id']) === null) {
            $errors['leave_type_id'] = 'Choose a leave type available in this workspace.';
        }
        if ($data->departmentId !== null
            && HrDepartment::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->find($data->departmentId, ['id']) === null) {
            $errors['department_id'] = 'Choose a department available in this workspace.';
        }
        if ($data->employmentTypeId !== null
            && HrEmploymentType::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->find($data->employmentTypeId, ['id']) === null) {
            $errors['employment_type_id'] = 'Choose an employment type available in this workspace.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function deleteLeavePolicy(HrLeavePolicy $policy): void
    {
        $policy->delete();
    }

    public function getOrCreateBalance(int $tenantId, int $employeeId, int $leaveTypeId, int $calendarYear): HrLeaveBalance
    {
        $employee = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $employeeId)
            ->firstOrFail();

        return $this->ensureBalance($employee, $leaveTypeId, $calendarYear);
    }

    private function ensureBalance(HrEmployee $employee, int $leaveTypeId, int $calendarYear): HrLeaveBalance
    {
        return $employee->leaveBalances()->firstOrCreate(
            [
                'tenant_id' => $employee->tenant_id,
                'leave_type_id' => $leaveTypeId,
                'calendar_year' => $calendarYear,
            ],
            [
                'organization_unit_id' => $employee->organization_unit_id,
                'opening_balance' => '0.00',
                'accrued_days' => '0.00',
                'carried_forward_days' => '0.00',
                'used_days' => '0.00',
                'pending_approval_days' => '0.00',
                'expired_days' => '0.00',
                'current_balance' => '0.00',
            ],
        );
    }

    public function applyLeave(int $tenantId, LeaveRequestData $data, ?string $uploadedAttachment = null): HrLeaveRequest
    {
        $startDate = CarbonImmutable::parse($data->startDate);
        $endDate = CarbonImmutable::parse($data->endDate);
        if ($endDate->lessThan($startDate)) {
            throw new InvalidArgumentException('Leave end date cannot be before start date.');
        }
        if ($startDate->diffInDays($endDate) >= 999) {
            throw new InvalidArgumentException('A leave request can cover at most 999 calendar days.');
        }

        return DB::transaction(function () use ($tenantId, $data, $startDate, $endDate, $uploadedAttachment): HrLeaveRequest {
            $employee = HrEmployee::query()
                ->forTenant($tenantId, $data->organizationUnitId)
                ->where('id', $data->employeeId)
                ->with('employmentType')
                ->lockForUpdate()
                ->firstOrFail();

            $leaveType = HrLeaveType::query()
                ->forTenant($tenantId, $employee->organization_unit_id ?? $data->organizationUnitId)
                ->where('id', $data->leaveTypeId)
                ->where('status', 'active')
                ->firstOrFail();

            if ($data->attachmentDocumentId !== null
                && $employee->documents()->find($data->attachmentDocumentId)?->uploadedFileKey() === null) {
                throw new InvalidArgumentException('Select a document with an uploaded file for the employee applying for leave.');
            }

            if (in_array($data->durationType, [LeaveDurationType::HalfDayMorning, LeaveDurationType::HalfDayAfternoon], true) && ! $leaveType->allow_half_day) {
                throw new InvalidArgumentException("Leave type [{$leaveType->name}] does not allow half-day leave.");
            }
            if ($data->durationType === LeaveDurationType::CustomHours && ! $leaveType->allow_hourly) {
                throw new InvalidArgumentException("Leave type [{$leaveType->name}] does not allow hourly leave.");
            }

            if (($employee->joined_date !== null && $startDate->toDateString() < $employee->joined_date->toDateString())
                || ($employee->resigned_date !== null && $endDate->toDateString() > $employee->resigned_date->toDateString())) {
                throw new InvalidArgumentException('Requested leave must fall within the employee’s employment dates.');
            }

            $policies = $this->accrual->policies($employee, $data->leaveTypeId);
            $policy = $this->accrual->policyForDates($policies, $startDate->toDateString(), $endDate->toDateString());
            if ($policies->isNotEmpty() && $policy === null) {
                throw new InvalidArgumentException('No active leave policy covers the requested leave dates.');
            }
            if ($policy !== null && $policy->probation_restricted && $this->isEmployeeOnProbation($employee, $startDate)) {
                throw new InvalidArgumentException("Leave type [{$leaveType->name}] is restricted during probation.");
            }

            $requestDays = $this->computeLeaveDays(
                $tenantId,
                $data->employeeId,
                $startDate,
                $endDate,
                $data->durationType,
                (bool) $leaveType->sandwich_rule_applied,
                $data->totalDays,
            );

            $daysByYear = $this->sumByYear($requestDays);

            $computedTotalDays = '0.00';
            foreach ($daysByYear as $yearDays) {
                $computedTotalDays = bcadd($computedTotalDays, $yearDays, 2);
            }

            if ($policy !== null && (int) $policy->max_consecutive_days > 0
                && bccomp($computedTotalDays, (string) $policy->max_consecutive_days, 2) > 0) {
                throw new InvalidArgumentException(
                    "Requested leave ({$computedTotalDays} days) exceeds policy maximum consecutive days ({$policy->max_consecutive_days})."
                );
            }

            if ($leaveType->requires_attachment
                && bccomp($computedTotalDays, (string) $leaveType->attachment_mandatory_after_days, 2) >= 0
                && $data->attachmentDocumentId === null && $uploadedAttachment === null) {
                throw new InvalidArgumentException("Supporting document attachment is required for [{$leaveType->name}] of {$computedTotalDays} days.");
            }

            $hasOverlap = HrLeaveRequest::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $data->employeeId)
                ->whereIn('status', [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved])
                ->whereDate('start_date', '<=', $endDate->toDateString())
                ->whereDate('end_date', '>=', $startDate->toDateString())
                ->exists();

            if ($hasOverlap) {
                throw new InvalidArgumentException('Employee already has a pending or approved leave request overlapping these dates.');
            }

            $compOffAllocations = [];
            if ($leaveType->is_compensatory && $leaveType->code === CompOffEntitlementService::LEAVE_TYPE_CODE) {
                $compOffAllocations = $this->compOff->plan($employee, $leaveType, $requestDays);
                $daysByYear = [];
                foreach ($compOffAllocations as $allocation) {
                    $year = $allocation['calendar_year'];
                    $daysByYear[$year] = bcadd($daysByYear[$year] ?? '0.00', $allocation['days'], 2);
                }
            }

            ksort($daysByYear);
            $carryDraws = [];
            $today = CarbonImmutable::today($this->timezones->resolve($tenantId, $employee->organization_unit_id));
            foreach ($daysByYear as $year => $yearDays) {
                $this->ensureBalance($employee, $data->leaveTypeId, (int) $year);

                $balance = HrLeaveBalance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $data->employeeId)
                    ->where('leave_type_id', $data->leaveTypeId)
                    ->where('calendar_year', (int) $year)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($leaveType->is_paid && ! $leaveType->is_compensatory) {
                    $this->syncBalanceEntitlements($employee, $balance, $policies, $today, $policy);
                    $carryDraws += $this->carryForward->reserve($balance, $requestDays, $yearDays);
                } elseif ($leaveType->is_compensatory) {
                    $availableDays = bcsub((string) $balance->current_balance, (string) $balance->pending_approval_days, 2);
                    if (bccomp($availableDays, $yearDays, 2) < 0) {
                        throw new InvalidArgumentException("Insufficient compensatory off balance for {$year}. Available: {$availableDays}, Requested: {$yearDays}");
                    }
                }

                $balance->update([
                    'row_version' => $balance->row_version + 1,
                    'pending_approval_days' => bcadd((string) $balance->pending_approval_days, $yearDays, 2),
                ]);
            }

            $attachmentId = $uploadedAttachment === null ? $data->attachmentDocumentId : $this->documents->create(
                $employee,
                new EmployeeDocumentData(EmployeeDocumentType::Other, notes: 'Leave supporting document'),
                $uploadedAttachment,
            )->id;

            $request = HrLeaveRequest::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $data->organizationUnitId ?? $employee->organization_unit_id,
                'employee_id' => $data->employeeId,
                'leave_type_id' => $data->leaveTypeId,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'duration_type' => $data->durationType,
                'total_days' => $computedTotalDays,
                'reason' => $data->reason,
                'attachment_document_id' => $attachmentId,
                'status' => LeaveRequestStatus::Pending,
                'row_version' => 1,
            ]);

            $request->days()->createMany(array_map(
                static fn (string $date, string $days): array => [
                    'tenant_id' => $tenantId,
                    'leave_date' => $date,
                    'days' => $days,
                    'carried_forward_days' => $carryDraws[$date] ?? '0.00',
                    'is_paid' => $leaveType->is_paid,
                ],
                array_keys($requestDays),
                array_values($requestDays),
            ));

            foreach ($compOffAllocations as $allocation) {
                $request->compOffAllocations()->create([
                    'tenant_id' => $tenantId,
                    'comp_off_claim_id' => $allocation['comp_off_claim_id'],
                    'allocation_date' => $allocation['allocation_date'],
                    'days' => $allocation['days'],
                ]);
            }

            return $request->refresh();
        });
    }

    public function refreshEntitlementsForTenant(int $tenantId): int
    {
        $leaveTypes = HrLeaveType::query()->forTenant($tenantId)->where('status', 'active')
            ->where('is_paid', true)->where('is_compensatory', false)->get(['id', 'organization_unit_id']);
        $processed = 0;
        foreach (HrEmployee::query()->forTenant($tenantId)->whereIn('status', [EmployeeStatus::Active, EmployeeStatus::OnLeave])->lazyById() as $employee) {
            $today = CarbonImmutable::today($this->timezones->resolve($tenantId, $employee->organization_unit_id));
            if (($employee->joined_date !== null && $employee->joined_date->toDateString() > $today->toDateString())
                || ($employee->resigned_date !== null && $employee->resigned_date->toDateString() < $today->toDateString())) {
                continue;
            }

            foreach ($leaveTypes as $type) {
                if ($type->organization_unit_id !== null && $type->organization_unit_id !== $employee->organization_unit_id) {
                    continue;
                }

                $processed += DB::transaction(function () use ($employee, $type, $today): int {
                    $employee = HrEmployee::query()->lockForUpdate()->findOrFail($employee->id);
                    if (! in_array($employee->status, [EmployeeStatus::Active, EmployeeStatus::OnLeave], true)) {
                        return 0;
                    }

                    $policies = $this->accrual->policies($employee, $type->id);
                    $date = $today->toDateString();
                    $policy = $this->accrual->policyForDates($policies, $date, $date);
                    $balance = $employee->leaveBalances()->where('leave_type_id', $type->id)
                        ->where('calendar_year', $today->year)->lockForUpdate()->first();
                    if ($balance === null && $policy === null) {
                        return 0;
                    }

                    $balance ??= $this->ensureBalance($employee, $type->id, $today->year);
                    foreach ($employee->leaveBalances()->where('leave_type_id', $type->id)
                        ->where('calendar_year', '<', $today->year)->whereHas('carryover')->lockForUpdate()->get() as $priorBalance) {
                        $this->carryForward->expire($priorBalance, $today);
                    }
                    $this->syncBalanceEntitlements($employee, $balance, $policies, $today, $policy);

                    return 1;
                }, attempts: 3);
            }
        }

        return $processed;
    }

    /** @param Collection<int, HrLeavePolicy> $policies */
    private function syncBalanceEntitlements(
        HrEmployee $employee,
        HrLeaveBalance $balance,
        Collection $policies,
        CarbonImmutable $today,
        ?HrLeavePolicy $policy,
    ): void {
        $this->accrual->postInstallments($employee, $balance, $policies, $today);
        if ($policy !== null) {
            $this->postAnnualAllocation($balance, $policy);
        }
        $yearStart = $today->startOfYear();
        if ($balance->calendar_year === $today->year && $balance->carryover()->doesntExist()) {
            $yearStartPolicy = $this->accrual->policyForDates($policies, $yearStart->toDateString(), $yearStart->toDateString());
            $previous = $employee->leaveBalances()->where('leave_type_id', $balance->leave_type_id)
                ->where('calendar_year', $today->year - 1)->lockForUpdate()->first();
            if ($previous !== null) {
                $this->accrual->postInstallments($employee, $previous, $policies, $today);
                $this->carryForward->expire($previous, $today);
                if ($yearStartPolicy !== null) {
                    $this->carryForward->transfer($previous, $balance, $yearStartPolicy, $yearStart);
                }
            }
        }
        $this->carryForward->expire($balance, $today);
    }

    private function postAnnualAllocation(HrLeaveBalance $balance, HrLeavePolicy $policy): void
    {
        if ($policy->accrual_frequency !== LeaveAccrualFrequency::AnnualUpfront
            || bccomp((string) $policy->annual_allocation_days, '0.00', 2) <= 0
            || bccomp((string) $balance->opening_balance, '0.00', 2) !== 0
            || bccomp((string) $balance->accrued_days, '0.00', 2) !== 0
            || bccomp((string) $balance->used_days, '0.00', 2) !== 0
            || bccomp((string) $balance->pending_approval_days, '0.00', 2) !== 0
            || bccomp((string) $balance->current_balance, (string) $balance->carried_forward_days, 2) !== 0) {
            return;
        }

        $allocation = (string) $policy->annual_allocation_days;
        $balance->update([
            'row_version' => $balance->row_version + 1,
            'accrued_days' => $allocation,
            'current_balance' => bcadd((string) $balance->current_balance, $allocation, 2),
        ]);
    }

    public function actionLeaveRequest(
        HrLeaveRequest $request,
        int $approverUserId,
        bool $approve,
        ?string $notes = null,
    ): HrLeaveRequest {
        return DB::transaction(function () use ($request, $approverUserId, $approve, $notes): HrLeaveRequest {
            /** @var HrLeaveRequest $lockedRequest */
            $lockedRequest = HrLeaveRequest::query()
                ->where('tenant_id', $request->tenant_id)
                ->where('id', $request->getKey())
                ->with(['leaveType', 'days'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== LeaveRequestStatus::Pending) {
                throw new InvalidArgumentException('Only pending leave requests can be actioned.');
            }

            $tenantId = (int) $lockedRequest->tenant_id;
            $employeeId = (int) $lockedRequest->employee_id;
            if ($approve) {
                $this->periods->lockForAttendanceWrite($tenantId);
            }
            $employee = $lockedRequest->employee()->lockForUpdate()->firstOrFail();
            $requestDays = $this->recordedLeaveDays($lockedRequest);
            $daysByYear = $this->balanceDaysByYear($lockedRequest, $requestDays);
            if ($approve) {
                $this->assertAttendanceIsOpen($employee, $requestDays);
            }

            foreach ($daysByYear as $year => $days) {
                $this->getOrCreateBalance($tenantId, $employeeId, (int) $lockedRequest->leave_type_id, (int) $year);

                $balance = HrLeaveBalance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $employeeId)
                    ->where('leave_type_id', (int) $lockedRequest->leave_type_id)
                    ->where('calendar_year', (int) $year)
                    ->lockForUpdate()
                    ->firstOrFail();

                $newPending = $this->releaseReservedDays((string) $balance->pending_approval_days, $days);
                if ($approve) {
                    $newUsed = bcadd((string) $balance->used_days, $days, 2);
                    $newCurrent = bcsub((string) $balance->current_balance, $days, 2);

                    $balance->update([
                        'row_version' => $balance->row_version + 1,
                        'pending_approval_days' => $newPending,
                        'used_days' => $newUsed,
                        'current_balance' => $newCurrent,
                    ]);
                } else {
                    $balance->update([
                        'row_version' => $balance->row_version + 1,
                        'pending_approval_days' => $newPending,
                    ]);
                }
            }

            $lockedRequest->update([
                'row_version' => $lockedRequest->row_version + 1,
                'status' => $approve ? LeaveRequestStatus::Approved : LeaveRequestStatus::Rejected,
                'approver_id' => $approverUserId,
                'approved_at' => now(),
                'action_notes' => $notes,
            ]);

            $this->expireReleasedCarry($employee, (int) $lockedRequest->leave_type_id, array_keys($daysByYear));
            $this->reconcileCompOff($employee, $lockedRequest);

            if ($approve) {
                $this->refreshLeaveAttendance($tenantId, $employeeId, $requestDays);
            }

            return $lockedRequest->refresh();
        });
    }

    public function cancelLeaveRequest(HrLeaveRequest $request, int $cancellerUserId, string $reason): HrLeaveRequest
    {
        return DB::transaction(function () use ($request, $cancellerUserId, $reason): HrLeaveRequest {
            /** @var HrLeaveRequest $lockedRequest */
            $lockedRequest = HrLeaveRequest::query()
                ->where('tenant_id', $request->tenant_id)
                ->where('id', $request->getKey())
                ->with(['leaveType', 'days'])
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedRequest->status, [LeaveRequestStatus::Rejected, LeaveRequestStatus::Cancelled], true)) {
                throw new InvalidArgumentException('Cannot cancel a leave request that is already rejected or cancelled.');
            }

            $tenantId = (int) $lockedRequest->tenant_id;
            $employeeId = (int) $lockedRequest->employee_id;
            $wasApproved = $lockedRequest->status === LeaveRequestStatus::Approved;
            if ($wasApproved) {
                $this->periods->lockForAttendanceWrite($tenantId);
            }
            $employee = $lockedRequest->employee()->lockForUpdate()->firstOrFail();
            $requestDays = $this->recordedLeaveDays($lockedRequest);
            $daysByYear = $this->balanceDaysByYear($lockedRequest, $requestDays);
            if ($wasApproved) {
                $this->assertAttendanceIsOpen($employee, $requestDays);
            }

            foreach ($daysByYear as $year => $days) {
                $this->getOrCreateBalance($tenantId, $employeeId, (int) $lockedRequest->leave_type_id, (int) $year);

                $balance = HrLeaveBalance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $employeeId)
                    ->where('leave_type_id', (int) $lockedRequest->leave_type_id)
                    ->where('calendar_year', (int) $year)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedRequest->status === LeaveRequestStatus::Approved) {
                    $newUsed = $this->releaseReservedDays((string) $balance->used_days, $days);
                    $newCurrent = bcadd((string) $balance->current_balance, $days, 2);

                    $balance->update([
                        'row_version' => $balance->row_version + 1,
                        'used_days' => $newUsed,
                        'current_balance' => $newCurrent,
                    ]);
                } elseif ($lockedRequest->status === LeaveRequestStatus::Pending) {
                    $balance->update([
                        'row_version' => $balance->row_version + 1,
                        'pending_approval_days' => $this->releaseReservedDays((string) $balance->pending_approval_days, $days),
                    ]);
                }
            }

            $lockedRequest->cancellation()->create([
                'tenant_id' => $tenantId,
                'cancelled_by' => $cancellerUserId,
                'previous_status' => $lockedRequest->status,
                'reason' => $reason,
                'cancelled_at' => now(),
            ]);

            $lockedRequest->update([
                'row_version' => $lockedRequest->row_version + 1,
                'status' => LeaveRequestStatus::Cancelled,
            ]);

            $this->expireReleasedCarry($employee, (int) $lockedRequest->leave_type_id, array_keys($daysByYear));
            $this->reconcileCompOff($employee, $lockedRequest);

            if ($wasApproved) {
                $this->refreshLeaveAttendance($tenantId, $employeeId, $requestDays);
            }

            return $lockedRequest->refresh()->load('cancellation.actor:id,first_name,last_name');
        });
    }

    /** @param list<int> $years */
    private function expireReleasedCarry(HrEmployee $employee, int $typeId, array $years): void
    {
        $today = CarbonImmutable::today($this->timezones->resolve((int) $employee->tenant_id, $employee->organization_unit_id));
        foreach ($employee->leaveBalances()->where('leave_type_id', $typeId)->whereIn('calendar_year', $years)
            ->whereHas('carryover')->lockForUpdate()->get() as $balance) {
            $this->carryForward->expire($balance, $today);
        }
    }

    private function releaseReservedDays(string $recordedDays, string $days): string
    {
        if (bccomp($recordedDays, $days, 2) < 0) {
            throw new InvalidArgumentException('The recorded leave balance is insufficient for this request. Reconcile the employee’s leave balance before continuing.');
        }

        return bcsub($recordedDays, $days, 2);
    }

    public function claimCompOff(int $tenantId, CompOffClaimData $data): HrCompOffClaim
    {
        $workedDate = CarbonImmutable::parse($data->workedDate)->toDateString();
        if (preg_match('/^\d+(?:\.\d{1,2})?$/D', $data->claimedDays) !== 1
            || bccomp($data->claimedDays, '0.50', 2) < 0 || bccomp($data->claimedDays, '1.00', 2) > 0) {
            throw new InvalidArgumentException('A compensatory off claim must be between 0.50 and 1.00 day.');
        }

        return DB::transaction(function () use ($tenantId, $data, $workedDate): HrCompOffClaim {
            $employee = HrEmployee::query()
                ->forTenant($tenantId, $data->organizationUnitId)
                ->where('id', $data->employeeId)
                ->lockForUpdate()
                ->firstOrFail();

            $duplicateExists = HrCompOffClaim::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $data->employeeId)
                ->whereDate('worked_date', $workedDate)
                ->whereIn('status', [CompOffStatus::Pending, CompOffStatus::Approved, CompOffStatus::Used, CompOffStatus::Expired])
                ->exists();

            if ($duplicateExists) {
                throw new InvalidArgumentException('A compensatory off claim already exists for this worked date.');
            }

            $attendanceQuery = HrAttendanceRecord::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $data->employeeId)
                ->whereDate('attendance_date', $workedDate);

            if ($data->attendanceRecordId !== null) {
                $attendanceQuery->where('id', $data->attendanceRecordId);
            }

            $record = $attendanceQuery->first();

            $disallowedStatuses = [
                AttendanceStatus::Absent,
                AttendanceStatus::OnLeave,
                AttendanceStatus::Unresolved,
                AttendanceStatus::MissingPunch,
            ];

            if ($record === null
                || (int) $record->total_worked_minutes <= 0
                || in_array($record->status, $disallowedStatuses, true)) {
                throw new InvalidArgumentException('No qualifying worked attendance record found for the specified worked date.');
            }

            $resolved = $this->rosterService->resolveShift($tenantId, $data->employeeId, $workedDate);
            $hasSchedule = $this->employeeHasConfiguredSchedule($tenantId, $data->employeeId);
            $isHolidayOrRestDay = $resolved->isHoliday ? $resolved->holidayCompOffEligible
                : (($hasSchedule && $resolved->isRestDay && ! $resolved->isWorkingDay)
                    || in_array($record->status, [AttendanceStatus::Holiday, AttendanceStatus::RestDay], true));

            if (! $isHolidayOrRestDay) {
                throw new InvalidArgumentException('Compensatory off can only be claimed for work performed on a holiday or rest day.');
            }

            return HrCompOffClaim::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $employee->organization_unit_id ?? $data->organizationUnitId,
                'employee_id' => $data->employeeId,
                'worked_date' => $workedDate,
                'attendance_record_id' => $record->getKey(),
                'claimed_days' => $data->claimedDays,
                'reason' => $data->reason,
                'status' => CompOffStatus::Pending,
                'row_version' => 1,
            ])->refresh();
        });
    }

    public function actionCompOffClaim(HrCompOffClaim $claim, int $approverUserId, bool $approve): HrCompOffClaim
    {
        return DB::transaction(function () use ($claim, $approverUserId, $approve): HrCompOffClaim {
            $employee = $claim->employee()->lockForUpdate()->firstOrFail();
            /** @var HrCompOffClaim $lockedClaim */
            $lockedClaim = HrCompOffClaim::query()
                ->where('tenant_id', $claim->tenant_id)
                ->where('id', $claim->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedClaim->status !== CompOffStatus::Pending) {
                throw new InvalidArgumentException('Only pending comp-off claims can be actioned.');
            }

            $tenantId = (int) $lockedClaim->tenant_id;
            $employeeId = (int) $lockedClaim->employee_id;

            if ($approve) {
                $compLeaveType = $this->compOffLeaveType($tenantId);

                $year = CarbonImmutable::parse($lockedClaim->worked_date)->year;
                $this->getOrCreateBalance($tenantId, $employeeId, (int) $compLeaveType->getKey(), $year);

                $balance = HrLeaveBalance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $employeeId)
                    ->where('leave_type_id', (int) $compLeaveType->getKey())
                    ->where('calendar_year', $year)
                    ->lockForUpdate()
                    ->firstOrFail();

                $claimed = (string) $lockedClaim->claimed_days;
                $balance->update([
                    'row_version' => $balance->row_version + 1,
                    'accrued_days' => bcadd((string) $balance->accrued_days, $claimed, 2),
                    'current_balance' => bcadd((string) $balance->current_balance, $claimed, 2),
                ]);

                $lockedClaim->update([
                    'row_version' => $lockedClaim->row_version + 1,
                    'status' => CompOffStatus::Approved,
                    'expiry_date' => CarbonImmutable::parse($lockedClaim->worked_date)->addMonthsNoOverflow(3)->toDateString(),
                    'approved_by' => $approverUserId,
                    'approved_at' => now(),
                ]);
                $this->compOff->reconcile($employee, $compLeaveType);
            } else {
                $lockedClaim->update([
                    'row_version' => $lockedClaim->row_version + 1,
                    'status' => CompOffStatus::Rejected,
                    'approved_by' => $approverUserId,
                    'approved_at' => now(),
                ]);
            }

            return $lockedClaim->refresh();
        });
    }

    private function compOffLeaveType(int $tenantId): HrLeaveType
    {
        TenantModel::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();

        $type = HrLeaveType::query()->firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => CompOffEntitlementService::LEAVE_TYPE_CODE],
            ['name' => 'Compensatory Off', 'color' => '#8B5CF6', 'is_paid' => true, 'is_compensatory' => true, 'status' => 'active'],
        );
        if (! $type->is_compensatory || ! $type->is_paid || $type->status !== 'active') {
            throw new InvalidArgumentException('Activate the paid COMP_OFF leave type before approving a claim.');
        }

        return $type;
    }

    /**
     * @param  array<string, string>  $days
     * @return array<int, string>
     */
    private function balanceDaysByYear(HrLeaveRequest $request, array $days): array
    {
        $allocations = $request->compOffAllocations()->with('claim:id,worked_date')->get();
        if ($allocations->isEmpty()) {
            return $this->sumByYear($days);
        }

        $byYear = [];
        foreach ($allocations as $allocation) {
            $year = $allocation->claim->worked_date->year;
            $byYear[$year] = bcadd($byYear[$year] ?? '0.00', $allocation->days, 2);
        }
        ksort($byYear);

        return $byYear;
    }

    private function reconcileCompOff(HrEmployee $employee, HrLeaveRequest $request): void
    {
        if ($request->leaveType?->is_compensatory && $request->leaveType->code === CompOffEntitlementService::LEAVE_TYPE_CODE) {
            $this->compOff->reconcile($employee, $request->leaveType);
        }
    }

    private function isEmployeeOnProbation(HrEmployee $employee, CarbonImmutable $asOfDate): bool
    {
        $empType = $employee->employmentType;
        if ($empType !== null) {
            $code = strtolower((string) $empType->code);
            $name = strtolower((string) $empType->name);
            if (str_contains($code, 'probation') || str_contains($name, 'probation')) {
                return true;
            }
        }

        $metadata = is_array($employee->metadata) ? $employee->metadata : [];
        if (($metadata['is_probation'] ?? false) === true || ($metadata['on_probation'] ?? false) === true) {
            return true;
        }

        if (! empty($metadata['probation_end_date'])) {
            $probationEnd = CarbonImmutable::parse((string) $metadata['probation_end_date']);
            if ($asOfDate->lessThanOrEqualTo($probationEnd)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function computeLeaveDays(
        int $tenantId,
        int $employeeId,
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        LeaveDurationType $durationType,
        bool $sandwichRuleApplied,
        ?string $customDays = null,
    ): array {
        if ($durationType !== LeaveDurationType::FullDay) {
            $isHourly = $durationType === LeaveDurationType::CustomHours;
            $label = $isHourly ? 'Hourly' : 'Half-day';
            if ($startDate->toDateString() !== $endDate->toDateString()) {
                throw new InvalidArgumentException("{$label} leave must start and end on the same date.");
            }

            if (! $sandwichRuleApplied) {
                $resolved = $this->rosterService->resolveShift($tenantId, $employeeId, $startDate->toDateString());
                $hasSchedule = $this->employeeHasConfiguredSchedule($tenantId, $employeeId);
                if ($resolved->isHoliday || ($hasSchedule && $resolved->isRestDay && ! $resolved->isWorkingDay)) {
                    throw new InvalidArgumentException("{$label} leave cannot be taken on a holiday or rest day.");
                }
            }

            if ($isHourly && ($customDays === null || preg_match('/^\d+(?:\.\d{1,2})?$/D', $customDays) !== 1
                || bccomp($customDays, '0.00', 2) <= 0 || bccomp($customDays, '1.00', 2) > 0)) {
                throw new InvalidArgumentException('Hourly leave duration must be greater than 0 and at most 1.00 day.');
            }

            return [$startDate->toDateString() => $isHourly ? bcadd($customDays, '0', 2) : '0.50'];
        }

        $period = CarbonPeriod::create($startDate, $endDate);
        $days = [];

        if ($sandwichRuleApplied) {
            foreach ($period as $day) {
                $days[$day->toDateString()] = '1.00';
            }

            return $days;
        }

        $roster = $this->rosterService->resolveRosterBatch(
            $tenantId,
            [$employeeId],
            $startDate->toDateString(),
            $endDate->toDateString(),
        );
        $employeeRoster = $roster[$employeeId] ?? [];
        $hasSchedule = $this->employeeHasConfiguredSchedule($tenantId, $employeeId);

        foreach ($period as $day) {
            $civilDate = $day->toDateString();
            $resolved = $employeeRoster[$civilDate] ?? null;

            if ($resolved !== null && $resolved->isHoliday) {
                continue;
            }
            if ($hasSchedule && $resolved !== null && $resolved->isRestDay && ! $resolved->isWorkingDay) {
                continue;
            }

            $days[$civilDate] = '1.00';
        }

        if ($days === []) {
            throw new InvalidArgumentException('Selected leave dates contain no working days.');
        }

        return $days;
    }

    private function employeeHasConfiguredSchedule(int $tenantId, int $employeeId): bool
    {
        return HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::Recurring)
            ->where('is_cancelled', false)
            ->exists()
            || HrShiftRotationAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $employeeId)
                ->where('is_active', true)
                ->exists();
    }

    /**
     * @return array<string, string> Day fractions keyed by civil date.
     */
    public function recordedLeaveDays(HrLeaveRequest $request): array
    {
        $request->loadMissing(['leaveType', 'days']);
        if ($request->days->isNotEmpty()) {
            return $request->days->mapWithKeys(static fn ($day): array => [$day->leave_date->toDateString() => $day->days])->all();
        }

        $startDate = CarbonImmutable::parse($request->start_date);
        $endDate = CarbonImmutable::parse($request->end_date);
        $remaining = (string) $request->total_days;

        if ($startDate->isSameDay($endDate)) {
            return [$startDate->toDateString() => $remaining];
        }

        // Older requests retain only their total. Prefer days that qualify under the current roster.
        try {
            $candidates = $this->computeLeaveDays(
                (int) $request->tenant_id,
                (int) $request->employee_id,
                $startDate,
                $endDate,
                $request->duration_type,
                (bool) ($request->leaveType?->sandwich_rule_applied ?? false),
                $remaining,
            );
        } catch (InvalidArgumentException) {
            $candidates = [];
        }

        foreach (CarbonPeriod::create($startDate, $endDate) as $day) {
            $candidates[$day->toDateString()] ??= '1.00';
        }

        $days = [];
        foreach ($candidates as $date => $fraction) {
            if (bccomp($remaining, '0.00', 2) <= 0) {
                break;
            }
            $days[$date] = bccomp($remaining, $fraction, 2) < 0 ? $remaining : $fraction;
            $remaining = bcsub($remaining, $days[$date], 2);
        }
        if (bccomp($remaining, '0.00', 2) > 0) {
            throw new InvalidArgumentException('The historical leave total exceeds its date range and requires reconciliation.');
        }

        ksort($days);

        return $days;
    }

    /** @param array<string, string> $days
     * @return array<int, string>
     */
    private function sumByYear(array $days): array
    {
        $byYear = [];
        foreach ($days as $date => $fraction) {
            $year = (int) substr($date, 0, 4);
            $byYear[$year] = bcadd($byYear[$year] ?? '0.00', $fraction, 2);
        }
        ksort($byYear);

        return $byYear;
    }

    /** @param array<string, string> $days */
    private function assertAttendanceIsOpen(HrEmployee $employee, array $days): void
    {
        if ($days === []) {
            return;
        }
        if ($this->periods->includesAny($employee, array_keys($days))) {
            throw new InvalidArgumentException('Cannot change approved leave in a finalized attendance period.');
        }

        // Lock any existing attendance rows before the leave state or balance changes.
        $records = $employee->attendanceRecords()
            ->whereDate('attendance_date', '>=', array_key_first($days))
            ->whereDate('attendance_date', '<=', array_key_last($days))
            ->orderBy('attendance_date')
            ->lockForUpdate()
            ->get();

        if ($records->contains(static fn (HrAttendanceRecord $record): bool => isset($days[$record->attendance_date->toDateString()]) && $record->lock_status === AttendanceLockStatus::Finalized)) {
            throw new InvalidArgumentException('Cannot change approved leave in a finalized attendance period.');
        }
    }

    /** @param array<string, string> $days */
    private function refreshLeaveAttendance(int $tenantId, int $employeeId, array $days): void
    {
        foreach ($days as $date => $fraction) {
            if (bccomp($fraction, '1.00', 2) >= 0) {
                $this->calculationEngine->recalculateDailyRecord($tenantId, $employeeId, $date);
            }
        }
    }
}
