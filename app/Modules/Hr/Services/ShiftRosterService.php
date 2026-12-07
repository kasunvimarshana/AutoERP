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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Hr\DTOs\ResolvedShiftData;
use Modules\Hr\DTOs\ShiftAssignmentData;
use Modules\Hr\DTOs\ShiftData;
use Modules\Hr\DTOs\ShiftReallocationData;
use Modules\Hr\DTOs\ShiftSwapData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Enums\ShiftStatus;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Models\HrShiftReallocation;
use Modules\Hr\Models\HrShiftRotation;
use Modules\Hr\Models\HrShiftRotationAssignment;
use Modules\Hr\Models\HrShiftRotationStep;
use Modules\Hr\Models\HrShiftSwap;

final class ShiftRosterService
{
    public function createShift(int $tenantId, ShiftData $data): HrShift
    {
        return HrShift::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'start_time' => $data->startTime,
            'end_time' => $data->endTime,
            'is_overnight' => $data->isOvernight,
            'grace_in_minutes' => $data->graceInMinutes,
            'grace_out_minutes' => $data->graceOutMinutes,
            'half_day_threshold_minutes' => $data->halfDayThresholdMinutes,
            'full_day_threshold_minutes' => $data->fullDayThresholdMinutes,
            'is_break_paid' => $data->isBreakPaid,
            'auto_deduct_break' => $data->autoDeductBreak,
            'auto_deduct_break_minutes' => $data->autoDeductBreakMinutes,
            'auto_deduct_threshold_minutes' => $data->autoDeductThresholdMinutes,
            'is_flexible' => $data->isFlexible,
            'status' => $data->status,
            'notes' => $data->notes,
        ]);
    }

    public function updateShift(HrShift $shift, ShiftData $data): HrShift
    {
        $shift->update([
            'row_version' => $shift->row_version + 1,
            'organization_unit_id' => $data->organizationUnitId ?? $shift->organization_unit_id,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'start_time' => $data->startTime,
            'end_time' => $data->endTime,
            'is_overnight' => $data->isOvernight,
            'grace_in_minutes' => $data->graceInMinutes,
            'grace_out_minutes' => $data->graceOutMinutes,
            'half_day_threshold_minutes' => $data->halfDayThresholdMinutes,
            'full_day_threshold_minutes' => $data->fullDayThresholdMinutes,
            'is_break_paid' => $data->isBreakPaid,
            'auto_deduct_break' => $data->autoDeductBreak,
            'auto_deduct_break_minutes' => $data->autoDeductBreakMinutes,
            'auto_deduct_threshold_minutes' => $data->autoDeductThresholdMinutes,
            'is_flexible' => $data->isFlexible,
            'status' => $data->status,
            'notes' => $data->notes,
        ]);

        return $shift->refresh();
    }

    public function assignShift(int $tenantId, ShiftAssignmentData $data): HrShiftAssignment
    {
        return DB::transaction(fn (): HrShiftAssignment => $this->saveAssignment($tenantId, $data), attempts: 3);
    }

    public function updateAssignment(HrShiftAssignment $assignment, ShiftAssignmentData $data): HrShiftAssignment
    {
        return $this->saveAssignment((int) $assignment->tenant_id, $data, $assignment);
    }

    private function saveAssignment(int $tenantId, ShiftAssignmentData $data, ?HrShiftAssignment $assignment = null): HrShiftAssignment
    {
        if ($assignment?->is_cancelled) {
            throw new InvalidArgumentException('Cannot update a cancelled shift assignment.');
        }

        $employee = HrEmployee::query()
            ->forTenant($tenantId, $data->organizationUnitId)
            ->whereKey($data->employeeId)
            ->lockForUpdate()
            ->firstOrFail();
        if ($employee->status !== EmployeeStatus::Active) {
            throw new InvalidArgumentException('Cannot assign shift to an inactive employee.');
        }

        $shift = HrShift::query()
            ->forTenant($tenantId, $employee->organization_unit_id ?? $data->organizationUnitId)
            ->findOrFail($data->shiftId);
        if ($shift->status !== ShiftStatus::Active) {
            throw new InvalidArgumentException('Cannot assign an inactive shift.');
        }

        $type = $data->assignmentType;
        $start = $data->startDate;
        $end = $type === ShiftAssignmentType::SpecificDate ? $start : $data->endDate;
        if ($type === ShiftAssignmentType::Recurring && ($data->dayOfWeek === null || $data->dayOfWeek < 1 || $data->dayOfWeek > 7)) {
            throw new InvalidArgumentException('A day of the week is required for a recurring shift.');
        }
        if ($type !== ShiftAssignmentType::Recurring && ($start === null || $end === null)) {
            throw new InvalidArgumentException('Start and end dates are required for a dated shift.');
        }
        if ($start !== null && $end !== null && $end < $start) {
            throw new InvalidArgumentException('The end date must be on or after the start date.');
        }
        if ($data->isCustomTiming && ($data->customStartTime === null || $data->customEndTime === null)) {
            throw new InvalidArgumentException('Supply both start and end times for a custom shift.');
        }

        $overlaps = $employee->shiftAssignments()
            ->where('assignment_type', $type)
            ->where('is_cancelled', false)
            ->when($assignment !== null, static fn ($query) => $query->whereKeyNot($assignment->getKey()));
        if ($type === ShiftAssignmentType::SpecificDate) {
            $overlaps->whereDate('start_date', $start);
        } else {
            $overlaps
                ->when($end !== null, static fn ($query) => $query->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $end)))
                ->when($start !== null, static fn ($query) => $query->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $start)));
            if ($type === ShiftAssignmentType::Recurring) {
                $overlaps->where('day_of_week', $data->dayOfWeek);
            }
        }
        if ($overlaps->exists()) {
            throw new InvalidArgumentException(match ($type) {
                ShiftAssignmentType::SpecificDate => "Employee already has an active specific-date shift assignment on {$start}.",
                ShiftAssignmentType::DateRange => 'Employee already has an active overlapping date-range shift assignment.',
                ShiftAssignmentType::Recurring => "Employee already has an overlapping recurring shift assignment for day {$data->dayOfWeek}.",
            });
        }

        if ($type !== ShiftAssignmentType::Recurring && $employee->leaveRequests()->approvedWithin($start, $end)->exists()) {
            throw new InvalidArgumentException('Cannot assign shift: Employee has approved leave within the assignment dates.');
        }

        $fields = [
            'organization_unit_id' => $employee->organization_unit_id ?? $data->organizationUnitId,
            'employee_id' => $data->employeeId,
            'shift_id' => $data->shiftId,
            'assignment_type' => $type,
            'day_of_week' => $type === ShiftAssignmentType::Recurring ? $data->dayOfWeek : null,
            'start_date' => $start,
            'end_date' => $type === ShiftAssignmentType::SpecificDate ? null : $end,
            'is_custom_timing' => $data->isCustomTiming,
            'custom_start_time' => $data->isCustomTiming ? $data->customStartTime : null,
            'custom_end_time' => $data->isCustomTiming ? $data->customEndTime : null,
        ];

        if ($assignment !== null) {
            $assignment->update($fields + ['row_version' => $assignment->row_version + 1]);

            return $assignment->refresh();
        }

        return $employee->shiftAssignments()->create($fields + [
            'tenant_id' => $tenantId,
            'assigned_by' => $data->assignedBy,
            'assigned_at' => now(),
        ])->refresh();
    }

    public function cancelAssignment(HrShiftAssignment $assignment, string $reason): HrShiftAssignment
    {
        if ($assignment->is_cancelled) {
            throw new InvalidArgumentException('Shift assignment is already cancelled.');
        }

        $assignment->update([
            'row_version' => $assignment->row_version + 1,
            'is_cancelled' => true,
            'cancellation_reason' => $reason,
        ]);

        return $assignment->refresh();
    }

    public function requestSwap(int $tenantId, ShiftSwapData $data): HrShiftSwap
    {
        return DB::transaction(fn (): HrShiftSwap => $this->proposeSwap($tenantId, $data), attempts: 3);
    }

    private function proposeSwap(int $tenantId, ShiftSwapData $data): HrShiftSwap
    {
        if ($data->requesterEmployeeId === $data->targetEmployeeId) {
            throw new InvalidArgumentException('Cannot request a shift swap with yourself.');
        }

        $this->lockSwapEmployees($tenantId, $data->requesterEmployeeId, $data->targetEmployeeId, $data->organizationUnitId);

        $requesterOnLeave = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $data->requesterEmployeeId)
            ->approvedWithin($data->swapDate, $data->swapDate)
            ->exists();
        if ($requesterOnLeave) {
            throw new InvalidArgumentException('Requester has approved leave on the requested swap date.');
        }

        $targetOnLeave = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $data->targetEmployeeId)
            ->approvedWithin($data->targetSwapDate, $data->targetSwapDate)
            ->exists();
        if ($targetOnLeave) {
            throw new InvalidArgumentException('Target peer has approved leave on the target swap date.');
        }

        $requesterShift = $this->resolveShift($tenantId, $data->requesterEmployeeId, $data->swapDate);
        if ($requesterShift->shift === null) {
            throw new InvalidArgumentException('Requester does not have a working shift on the requested swap date.');
        }

        $targetShift = $this->resolveShift($tenantId, $data->targetEmployeeId, $data->targetSwapDate);
        if ($targetShift->shift === null) {
            throw new InvalidArgumentException('Target peer does not have a working shift on the target swap date.');
        }

        $activeSwapStatuses = [
            ShiftSwapStatus::PendingPeer->value,
            ShiftSwapStatus::PeerAccepted->value,
            ShiftSwapStatus::ManagerApproved->value,
        ];

        $requesterHasDuplicate = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $activeSwapStatuses)
            ->where(function ($q) use ($data): void {
                $q->where(function ($sub) use ($data): void {
                    $sub->where('requester_employee_id', $data->requesterEmployeeId)
                        ->whereDate('swap_date', $data->swapDate);
                })->orWhere(function ($sub) use ($data): void {
                    $sub->where('target_employee_id', $data->requesterEmployeeId)
                        ->whereDate('target_swap_date', $data->swapDate);
                });
            })
            ->exists();
        if ($requesterHasDuplicate) {
            throw new InvalidArgumentException('Requester already has a pending or approved shift swap on this date.');
        }

        $targetHasDuplicate = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $activeSwapStatuses)
            ->where(function ($q) use ($data): void {
                $q->where(function ($sub) use ($data): void {
                    $sub->where('requester_employee_id', $data->targetEmployeeId)
                        ->whereDate('swap_date', $data->targetSwapDate);
                })->orWhere(function ($sub) use ($data): void {
                    $sub->where('target_employee_id', $data->targetEmployeeId)
                        ->whereDate('target_swap_date', $data->targetSwapDate);
                });
            })
            ->exists();
        if ($targetHasDuplicate) {
            throw new InvalidArgumentException('Target peer already has a pending or approved shift swap on this date.');
        }

        return HrShiftSwap::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'requester_employee_id' => $data->requesterEmployeeId,
            'target_employee_id' => $data->targetEmployeeId,
            'requester_shift_id' => $requesterShift->shift->getKey(),
            'target_shift_id' => $targetShift->shift->getKey(),
            'swap_date' => $data->swapDate,
            'target_swap_date' => $data->targetSwapDate,
            'reason' => $data->reason,
            'status' => ShiftSwapStatus::PendingPeer,
        ]);
    }

    public function peerActionSwap(HrShiftSwap $swap, int $peerEmployeeId, bool $accept): HrShiftSwap
    {
        if ($swap->target_employee_id !== $peerEmployeeId) {
            throw new InvalidArgumentException('Only the designated peer can act on this shift swap.');
        }

        if ($swap->status !== ShiftSwapStatus::PendingPeer) {
            throw new InvalidArgumentException('Shift swap is not in pending peer status.');
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => $accept ? ShiftSwapStatus::PeerAccepted : ShiftSwapStatus::PeerRejected,
            'peer_actioned_at' => now(),
        ]);

        return $swap->refresh();
    }

    public function managerActionSwap(HrShiftSwap $swap, int $managerUserId, bool $approve, ?string $notes = null): HrShiftSwap
    {
        return DB::transaction(function () use ($swap, $managerUserId, $approve, $notes): HrShiftSwap {
            $current = HrShiftSwap::query()->whereKey($swap->getKey())->lockForUpdate()->firstOrFail();

            return $this->applyManagerDecision($current, $managerUserId, $approve, $notes);
        }, attempts: 3);
    }

    private function applyManagerDecision(HrShiftSwap $swap, int $managerUserId, bool $approve, ?string $notes): HrShiftSwap
    {
        if ($swap->status !== ShiftSwapStatus::PeerAccepted) {
            throw new InvalidArgumentException('Shift swap must be accepted by the peer before manager approval.');
        }

        if ($approve) {
            $tenantId = (int) $swap->tenant_id;
            $this->lockSwapEmployees($tenantId, $swap->requester_employee_id, $swap->target_employee_id, $swap->organization_unit_id);

            foreach ([
                [$swap->requester_employee_id, $swap->swap_date->toDateString(), $swap->requester_shift_id],
                [$swap->target_employee_id, $swap->target_swap_date->toDateString(), $swap->target_shift_id],
            ] as [$employeeId, $date, $shiftId]) {
                $shift = $this->resolveShift($tenantId, $employeeId, $date);
                if ($shift->shift?->getKey() !== $shiftId || HrLeaveRequest::query()->where('employee_id', $employeeId)->approvedWithin($date, $date)->exists()) {
                    throw new InvalidArgumentException('The roster or approved leave changed after the swap was requested.');
                }
            }
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => $approve ? ShiftSwapStatus::ManagerApproved : ShiftSwapStatus::ManagerRejected,
            'manager_actioned_by' => $managerUserId,
            'manager_actioned_at' => now(),
            'manager_notes' => $notes,
        ]);

        return $swap->refresh();
    }

    private function lockSwapEmployees(int $tenantId, int $requesterId, int $targetId, ?int $organizationUnitId): void
    {
        $employees = HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->active()
            ->whereIn('id', [$requesterId, $targetId])->orderBy('id')->lockForUpdate()->get();
        if ($employees->count() !== 2) {
            throw new InvalidArgumentException('Both swap participants must be active employees in the selected workspace.');
        }
    }

    public function cancelSwap(HrShiftSwap $swap): HrShiftSwap
    {
        if (! in_array($swap->status, [ShiftSwapStatus::PendingPeer, ShiftSwapStatus::PeerAccepted], true)) {
            throw new InvalidArgumentException('Only pending or peer-accepted shift swaps can be cancelled.');
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => ShiftSwapStatus::Cancelled,
        ]);

        return $swap->refresh();
    }

    public function reallocateCover(int $tenantId, ShiftReallocationData $data): HrShiftReallocation
    {
        return DB::transaction(function () use ($tenantId, $data): HrShiftReallocation {
            $this->assertReallocationAllowed($tenantId, $data);

            return HrShiftReallocation::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $data->organizationUnitId,
                'absent_employee_id' => $data->absentEmployeeId,
                'cover_employee_id' => $data->coverEmployeeId,
                'shift_id' => $data->shiftId,
                'reallocation_date' => $data->reallocationDate,
                'reason_code' => $data->reasonCode,
                'notes' => $data->notes,
                'reallocated_by' => $data->reallocatedBy,
            ]);
        }, attempts: 3);
    }

    public function assertReallocationAllowed(int $tenantId, ShiftReallocationData $data, ?int $currentId = null): void
    {
        if ($data->absentEmployeeId === $data->coverEmployeeId) {
            throw new InvalidArgumentException('Absent employee and cover employee cannot be the same.');
        }

        $participants = [$data->absentEmployeeId, $data->coverEmployeeId];
        $employees = HrEmployee::query()->forTenant($tenantId, $data->organizationUnitId)->active()
            ->whereIn('id', $participants)->orderBy('id')->lockForUpdate()->get();
        if ($employees->count() !== 2) {
            throw new InvalidArgumentException('Both reallocation participants must be active employees in the selected workspace.');
        }

        $shift = HrShift::query()->forTenant($tenantId, $data->organizationUnitId)->findOrFail($data->shiftId);
        if ($shift->status !== ShiftStatus::Active) {
            throw new InvalidArgumentException('Cannot reallocate an inactive shift.');
        }

        if (HrLeaveRequest::query()->where('employee_id', $data->coverEmployeeId)
            ->approvedWithin($data->reallocationDate, $data->reallocationDate)->exists()) {
            throw new InvalidArgumentException('Cover employee has approved leave on the reallocation date.');
        }

        if (HrShiftReallocation::query()->forTenant($tenantId)
            ->when($currentId !== null, fn ($query) => $query->whereKeyNot($currentId))
            ->whereDate('reallocation_date', $data->reallocationDate)
            ->where(fn ($query) => $query->whereIn('absent_employee_id', $participants)->orWhereIn('cover_employee_id', $participants))
            ->exists()) {
            throw new InvalidArgumentException('One of the employees already has a shift reallocation on this date.');
        }
    }

    public function createRotation(int $tenantId, array $data): HrShiftRotation
    {
        return HrShiftRotation::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data['organization_unit_id'] ?? null,
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'cycle_days' => (int) ($data['cycle_days'] ?? 7),
            'status' => $data['status'] ?? 'active',
        ]);
    }

    public function addRotationStep(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?string $notes = null): HrShiftRotationStep
    {
        return DB::transaction(function () use ($rotation, $daySequence, $shiftId, $notes): HrShiftRotationStep {
            $rotation = HrShiftRotation::query()->lockForUpdate()->findOrFail($rotation->id);
            $this->assertRotationStepAllowed($rotation, $daySequence, $shiftId);
            $step = $rotation->steps()->create([
                'tenant_id' => $rotation->tenant_id,
                'organization_unit_id' => $rotation->organization_unit_id,
                'day_sequence' => $daySequence,
                'shift_id' => $shiftId,
                'notes' => $notes,
            ]);
            $rotation->increment('row_version');

            return $step->refresh();
        }, attempts: 3);
    }

    public function assertRotationStepAllowed(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?int $current = null): void
    {
        if ($daySequence < 1 || $daySequence > $rotation->cycle_days || $rotation->steps()->where('day_sequence', $daySequence)
            ->when($current !== null, static fn ($query) => $query->whereKeyNot($current))->exists()) {
            throw ValidationException::withMessages(['day_sequence' => 'Choose an unused day within the rotation’s cycle.']);
        }

        if ($shiftId !== null && ! HrShift::query()->forTenant((int) $rotation->tenant_id, $rotation->organization_unit_id)
            ->when($rotation->organization_unit_id === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->whereKey($shiftId)->where('status', ShiftStatus::Active)->exists()) {
            throw ValidationException::withMessages(['shift_id' => 'Choose an active shift in the rotation’s workspace.']);
        }
    }

    public function assignRotation(
        int $tenantId,
        int $employeeId,
        int $rotationId,
        string $anchorDate,
        ?string $endDate = null,
        ?int $organizationUnitId = null,
    ): HrShiftRotationAssignment {
        return DB::transaction(function () use ($tenantId, $employeeId, $rotationId, $anchorDate, $endDate, $organizationUnitId): HrShiftRotationAssignment {
            $employee = HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($employeeId);
            $rotation = HrShiftRotation::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($rotationId);
            $this->assertRotationAssignmentAllowed($employee, $rotation, $anchorDate, $endDate);

            return HrShiftRotationAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $employee->organization_unit_id,
                'employee_id' => $employeeId,
                'shift_rotation_id' => $rotationId,
                'anchor_date' => $anchorDate,
                'end_date' => $endDate,
                'is_active' => true,
            ]);
        }, attempts: 3);
    }

    public function assertRotationAssignmentAllowed(
        HrEmployee $employee,
        HrShiftRotation $rotation,
        string $anchorDate,
        ?string $endDate,
        bool $isActive = true,
        ?int $currentId = null,
    ): void {
        if ($endDate !== null && CarbonImmutable::parse($endDate)->lessThan(CarbonImmutable::parse($anchorDate))) {
            throw new InvalidArgumentException('Rotation assignment end date cannot be before anchor date.');
        }

        if (! $isActive) {
            return;
        }

        if ($employee->status !== EmployeeStatus::Active || $rotation->status !== 'active') {
            throw new InvalidArgumentException('An active assignment requires an active employee and shift rotation.');
        }

        if (HrShiftRotationAssignment::query()
            ->where('employee_id', $employee->getKey())
            ->where('is_active', true)
            ->when($currentId !== null, fn ($query) => $query->whereKeyNot($currentId))
            ->when($endDate !== null, fn ($query) => $query->whereDate('anchor_date', '<=', $endDate))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $anchorDate))
            ->exists()) {
            throw new InvalidArgumentException('Employee already has an active overlapping shift rotation assignment.');
        }
    }

    public function resolveShift(int $tenantId, int $employeeId, string $civilDate): ResolvedShiftData
    {
        $date = CarbonImmutable::parse($civilDate);

        // 1. Check Shift Reallocation (Cover assignment)
        $reallocation = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->where('cover_employee_id', $employeeId)
            ->whereDate('reallocation_date', $civilDate)
            ->with('shift')
            ->first();

        if ($reallocation !== null && $reallocation->shift !== null) {
            return $this->buildResolvedShift($reallocation->shift, $civilDate, 'reallocation');
        }

        // 1b. Check if employee was reallocated away (absent) on this date
        $absentReallocation = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->where('absent_employee_id', $employeeId)
            ->whereDate('reallocation_date', $civilDate)
            ->exists();

        if ($absentReallocation) {
            return new ResolvedShiftData(
                shift: null,
                shiftDate: $civilDate,
                isWorkingDay: false,
                isRestDay: false,
                isHoliday: false,
                holidayName: null,
                startTime: null,
                endTime: null,
                isOvernight: false,
                scheduledMinutes: 0,
                graceInMinutes: 0,
                graceOutMinutes: 0,
                resolutionSource: 'reallocation_absent',
            );
        }

        // 2. Check Approved Shift Swap
        $swapAsRequester = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->where('requester_employee_id', $employeeId)
            ->whereDate('swap_date', $civilDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with('targetShift')
            ->first();

        if ($swapAsRequester !== null && $swapAsRequester->targetShift !== null) {
            return $this->buildResolvedShift($swapAsRequester->targetShift, $civilDate, 'swap');
        }

        $swapAsTarget = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->where('target_employee_id', $employeeId)
            ->whereDate('target_swap_date', $civilDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with('requesterShift')
            ->first();

        if ($swapAsTarget !== null && $swapAsTarget->requesterShift !== null) {
            return $this->buildResolvedShift($swapAsTarget->requesterShift, $civilDate, 'swap');
        }

        // 3. Check Specific-Date Override
        $specificDate = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::SpecificDate)
            ->whereDate('start_date', $civilDate)
            ->where('is_cancelled', false)
            ->with('shift')
            ->first();

        if ($specificDate !== null && $specificDate->shift !== null) {
            return $this->buildResolvedShift($specificDate->shift, $civilDate, 'specific_date', $specificDate);
        }

        // 4. Check Public Holiday (before date-range, rotation, and recurring schedules)
        $employeeOrgUnitId = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $employeeId)
            ->value('organization_unit_id');

        $holiday = $this->resolveHolidayForEmployee(
            $tenantId,
            $employeeOrgUnitId !== null ? (int) $employeeOrgUnitId : null,
            $civilDate,
        );

        if ($holiday !== null) {
            return new ResolvedShiftData(
                shift: null,
                shiftDate: $civilDate,
                isWorkingDay: false,
                isRestDay: false,
                isHoliday: true,
                holidayName: $holiday->name,
                startTime: null,
                endTime: null,
                isOvernight: false,
                scheduledMinutes: 0,
                graceInMinutes: 0,
                graceOutMinutes: 0,
                resolutionSource: 'holiday',
                holidayCompOffEligible: $holiday->is_comp_off_eligible,
                holidayOvertimeMultiplier: $holiday->overtime_multiplier,
            );
        }

        // 5. Check Date-Range Assignment
        $dateRange = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::DateRange)
            ->whereDate('start_date', '<=', $civilDate)
            ->whereDate('end_date', '>=', $civilDate)
            ->where('is_cancelled', false)
            ->with('shift')
            ->first();

        if ($dateRange !== null && $dateRange->shift !== null) {
            return $this->buildResolvedShift($dateRange->shift, $civilDate, 'date_range', $dateRange);
        }

        // 5b. Check Shift Rotation Assignment (only active rotations)
        $rotationAssignment = HrShiftRotationAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('is_active', true)
            ->whereDate('anchor_date', '<=', $civilDate)
            ->where(function ($q) use ($civilDate): void {
                $q->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $civilDate);
            })
            ->whereHas('rotation', static fn ($q) => $q->where('status', 'active'))
            ->with(['rotation.steps.shift'])
            ->first();

        if ($rotationAssignment !== null && $rotationAssignment->rotation !== null && $rotationAssignment->rotation->status === 'active') {
            $anchor = CarbonImmutable::parse($rotationAssignment->anchor_date);
            $dayDiff = $anchor->diffInDays($date);
            $cycleDays = max(1, (int) $rotationAssignment->rotation->cycle_days);
            $stepSequence = ($dayDiff % $cycleDays) + 1;

            $step = $rotationAssignment->rotation->steps->firstWhere('day_sequence', $stepSequence);
            if ($step !== null) {
                if ($step->shift !== null) {
                    return $this->buildResolvedShift($step->shift, $civilDate, 'rotation');
                }

                // Scheduled rest day in rotation
                return new ResolvedShiftData(
                    shift: null,
                    shiftDate: $civilDate,
                    isWorkingDay: false,
                    isRestDay: true,
                    isHoliday: false,
                    holidayName: null,
                    startTime: null,
                    endTime: null,
                    isOvernight: false,
                    scheduledMinutes: 0,
                    graceInMinutes: 0,
                    graceOutMinutes: 0,
                    resolutionSource: 'rotation_rest',
                );
            }
        }

        // 6. Check Recurring Weekly Assignment (1=Mon ... 7=Sun)
        $dayOfWeek = (int) $date->dayOfWeekIso;
        $recurring = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::Recurring)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_cancelled', false)
            ->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $civilDate))
            ->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $civilDate))
            ->with('shift')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        if ($recurring !== null && $recurring->shift !== null) {
            return $this->buildResolvedShift($recurring->shift, $civilDate, 'recurring', $recurring);
        }

        // 7. Default Rest Day
        return new ResolvedShiftData(
            shift: null,
            shiftDate: $civilDate,
            isWorkingDay: false,
            isRestDay: true,
            isHoliday: false,
            holidayName: null,
            startTime: null,
            endTime: null,
            isOvernight: false,
            scheduledMinutes: 0,
            graceInMinutes: 0,
            graceOutMinutes: 0,
            resolutionSource: 'rest_day',
        );
    }

    /**
     * Batch-resolve shifts for a set of employees across a date range using preloaded data (no N+1 queries).
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, ResolvedShiftData>>
     */
    public function resolveRosterBatch(int $tenantId, array $employeeIds, string $startDate, string $endDate): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $allReallocations = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->where(static function ($q) use ($employeeIds): void {
                $q->whereIn('cover_employee_id', $employeeIds)
                    ->orWhereIn('absent_employee_id', $employeeIds);
            })
            ->whereDate('reallocation_date', '>=', $startDate)
            ->whereDate('reallocation_date', '<=', $endDate)
            ->with('shift')
            ->get();

        $reallocations = $allReallocations
            ->filter(static fn (HrShiftReallocation $item): bool => in_array((int) $item->cover_employee_id, $employeeIds, true))
            ->groupBy(static fn (HrShiftReallocation $item): string => $item->cover_employee_id.'|'.CarbonImmutable::parse($item->reallocation_date)->toDateString());

        $absentReallocations = $allReallocations
            ->filter(static fn (HrShiftReallocation $item): bool => in_array((int) $item->absent_employee_id, $employeeIds, true))
            ->groupBy(static fn (HrShiftReallocation $item): string => $item->absent_employee_id.'|'.CarbonImmutable::parse($item->reallocation_date)->toDateString());

        $swapsAsRequester = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('requester_employee_id', $employeeIds)
            ->whereDate('swap_date', '>=', $startDate)
            ->whereDate('swap_date', '<=', $endDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with('targetShift')
            ->get()
            ->groupBy(static fn (HrShiftSwap $item): string => $item->requester_employee_id.'|'.CarbonImmutable::parse($item->swap_date)->toDateString());

        $swapsAsTarget = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('target_employee_id', $employeeIds)
            ->whereDate('target_swap_date', '>=', $startDate)
            ->whereDate('target_swap_date', '<=', $endDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with('requesterShift')
            ->get()
            ->groupBy(static fn (HrShiftSwap $item): string => $item->target_employee_id.'|'.CarbonImmutable::parse($item->target_swap_date)->toDateString());

        $assignments = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('is_cancelled', false)
            ->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $endDate))
            ->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->with('shift')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id');

        $rotationAssignments = HrShiftRotationAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('is_active', true)
            ->whereDate('anchor_date', '<=', $endDate)
            ->where(static function ($q) use ($startDate): void {
                $q->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $startDate);
            })
            ->whereHas('rotation', static fn ($q) => $q->where('status', 'active'))
            ->with(['rotation.steps.shift'])
            ->get()
            ->groupBy('employee_id');

        $employeeOrgUnits = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $employeeIds)
            ->pluck('organization_unit_id', 'id');

        $startYear = CarbonImmutable::parse($startDate)->year;
        $endYear = CarbonImmutable::parse($endDate)->year;
        $years = range(min($startYear, $endYear), max($startYear, $endYear));

        $calendars = HrHolidayCalendar::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('calendar_year', $years)
            ->get();

        $holidaysByCalendarAndDate = $calendars->isEmpty()
            ? collect()
            : HrHoliday::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('calendar_id', $calendars->pluck('id')->all())
                ->whereDate('holiday_date', '>=', $startDate)
                ->whereDate('holiday_date', '<=', $endDate)
                ->get()
                ->keyBy(static fn (HrHoliday $holiday): string => $holiday->calendar_id.'|'.CarbonImmutable::parse($holiday->holiday_date)->toDateString());

        $period = CarbonPeriod::create($startDate, $endDate);
        $dates = [];
        foreach ($period as $day) {
            $dates[] = $day->toDateString();
        }

        $resolvedByEmployee = [];

        foreach ($employeeIds as $employeeId) {
            $empAssignments = $assignments->get($employeeId, collect());
            $empRotations = $rotationAssignments->get($employeeId, collect());
            $empOrgUnitId = $employeeOrgUnits->get($employeeId);
            $empOrgUnitIdInt = $empOrgUnitId !== null ? (int) $empOrgUnitId : null;
            $empDays = [];

            foreach ($dates as $civilDate) {
                $key = $employeeId.'|'.$civilDate;
                $date = CarbonImmutable::parse($civilDate);

                // 1. Shift Reallocation (Cover or Absent)
                $reallocation = $reallocations->get($key)?->first();
                if ($reallocation !== null && $reallocation->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($reallocation->shift, $civilDate, 'reallocation');

                    continue;
                }

                if ($absentReallocations->has($key)) {
                    $empDays[$civilDate] = new ResolvedShiftData(
                        shift: null,
                        shiftDate: $civilDate,
                        isWorkingDay: false,
                        isRestDay: false,
                        isHoliday: false,
                        holidayName: null,
                        startTime: null,
                        endTime: null,
                        isOvernight: false,
                        scheduledMinutes: 0,
                        graceInMinutes: 0,
                        graceOutMinutes: 0,
                        resolutionSource: 'reallocation_absent',
                    );

                    continue;
                }

                // 2. Approved Shift Swap
                $swapReq = $swapsAsRequester->get($key)?->first();
                if ($swapReq !== null && $swapReq->targetShift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($swapReq->targetShift, $civilDate, 'swap');

                    continue;
                }

                $swapTgt = $swapsAsTarget->get($key)?->first();
                if ($swapTgt !== null && $swapTgt->requesterShift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($swapTgt->requesterShift, $civilDate, 'swap');

                    continue;
                }

                // 3. Specific-Date Override
                $specificDate = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::SpecificDate
                    && $a->start_date !== null
                    && CarbonImmutable::parse($a->start_date)->toDateString() === $civilDate);
                if ($specificDate !== null && $specificDate->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($specificDate->shift, $civilDate, 'specific_date', $specificDate);

                    continue;
                }

                // 4. Public Holiday (scoped to employee org-unit calendar or default calendar)
                $calendarId = $this->resolveCalendarIdForYear($calendars, $empOrgUnitIdInt, $date->year);
                $holiday = $calendarId !== null ? $holidaysByCalendarAndDate->get($calendarId.'|'.$civilDate) : null;
                if ($holiday !== null) {
                    $empDays[$civilDate] = new ResolvedShiftData(
                        shift: null,
                        shiftDate: $civilDate,
                        isWorkingDay: false,
                        isRestDay: false,
                        isHoliday: true,
                        holidayName: $holiday->name,
                        startTime: null,
                        endTime: null,
                        isOvernight: false,
                        scheduledMinutes: 0,
                        graceInMinutes: 0,
                        graceOutMinutes: 0,
                        resolutionSource: 'holiday',
                        holidayCompOffEligible: $holiday->is_comp_off_eligible,
                        holidayOvertimeMultiplier: $holiday->overtime_multiplier,
                    );

                    continue;
                }

                // 5. Date-Range Assignment
                $dateRange = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::DateRange
                    && $a->start_date !== null
                    && $a->end_date !== null
                    && CarbonImmutable::parse($a->start_date)->toDateString() <= $civilDate
                    && CarbonImmutable::parse($a->end_date)->toDateString() >= $civilDate);
                if ($dateRange !== null && $dateRange->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($dateRange->shift, $civilDate, 'date_range', $dateRange);

                    continue;
                }

                // 5b. Shift Rotation Assignment (only active rotations)
                $rotationAssignment = $empRotations->first(static fn (HrShiftRotationAssignment $r): bool => $r->rotation !== null
                    && $r->rotation->status === 'active'
                    && CarbonImmutable::parse($r->anchor_date)->toDateString() <= $civilDate
                    && ($r->end_date === null || CarbonImmutable::parse($r->end_date)->toDateString() >= $civilDate));
                if ($rotationAssignment !== null && $rotationAssignment->rotation !== null) {
                    $anchor = CarbonImmutable::parse($rotationAssignment->anchor_date);
                    $dayDiff = $anchor->diffInDays($date);
                    $cycleDays = max(1, (int) $rotationAssignment->rotation->cycle_days);
                    $stepSequence = ($dayDiff % $cycleDays) + 1;

                    $step = $rotationAssignment->rotation->steps->firstWhere('day_sequence', $stepSequence);
                    if ($step !== null) {
                        if ($step->shift !== null) {
                            $empDays[$civilDate] = $this->buildResolvedShift($step->shift, $civilDate, 'rotation');

                            continue;
                        }

                        $empDays[$civilDate] = new ResolvedShiftData(
                            shift: null,
                            shiftDate: $civilDate,
                            isWorkingDay: false,
                            isRestDay: true,
                            isHoliday: false,
                            holidayName: null,
                            startTime: null,
                            endTime: null,
                            isOvernight: false,
                            scheduledMinutes: 0,
                            graceInMinutes: 0,
                            graceOutMinutes: 0,
                            resolutionSource: 'rotation_rest',
                        );

                        continue;
                    }
                }

                // 6. Recurring Weekly Assignment (1=Mon ... 7=Sun)
                $dayOfWeek = (int) $date->dayOfWeekIso;
                $recurring = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::Recurring
                    && (int) $a->day_of_week === $dayOfWeek
                    && ($a->start_date === null || $a->start_date->toDateString() <= $civilDate)
                    && ($a->end_date === null || $a->end_date->toDateString() >= $civilDate));
                if ($recurring !== null && $recurring->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($recurring->shift, $civilDate, 'recurring', $recurring);

                    continue;
                }

                // 7. Default Rest Day
                $empDays[$civilDate] = new ResolvedShiftData(
                    shift: null,
                    shiftDate: $civilDate,
                    isWorkingDay: false,
                    isRestDay: true,
                    isHoliday: false,
                    holidayName: null,
                    startTime: null,
                    endTime: null,
                    isOvernight: false,
                    scheduledMinutes: 0,
                    graceInMinutes: 0,
                    graceOutMinutes: 0,
                    resolutionSource: 'rest_day',
                );
            }

            $resolvedByEmployee[$employeeId] = $empDays;
        }

        return $resolvedByEmployee;
    }

    private function buildResolvedShift(
        HrShift $shift,
        string $civilDate,
        string $source,
        ?HrShiftAssignment $assignment = null,
    ): ResolvedShiftData {
        $startTime = ($assignment !== null && $assignment->is_custom_timing && $assignment->custom_start_time !== null)
            ? (string) $assignment->custom_start_time
            : (string) $shift->start_time;

        $endTime = ($assignment !== null && $assignment->is_custom_timing && $assignment->custom_end_time !== null)
            ? (string) $assignment->custom_end_time
            : (string) $shift->end_time;

        // Calculate scheduled minutes
        $start = CarbonImmutable::parse("{$civilDate} {$startTime}");
        $end = CarbonImmutable::parse("{$civilDate} {$endTime}");
        $overnight = $end->lessThanOrEqualTo($start) || (! $assignment?->is_custom_timing && $shift->is_overnight);
        if ($overnight) {
            $end = $end->addDay();
        }
        $scheduledMinutes = (int) $start->diffInMinutes($end);

        return new ResolvedShiftData(
            shift: $shift,
            shiftDate: $civilDate,
            isWorkingDay: true,
            isRestDay: false,
            isHoliday: false,
            holidayName: null,
            startTime: $startTime,
            endTime: $endTime,
            isOvernight: $overnight,
            scheduledMinutes: $scheduledMinutes,
            graceInMinutes: (int) $shift->grace_in_minutes,
            graceOutMinutes: (int) $shift->grace_out_minutes,
            resolutionSource: $source,
        );
    }

    private function resolveHolidayForEmployee(int $tenantId, ?int $orgUnitId, string $civilDate): ?HrHoliday
    {
        $year = CarbonImmutable::parse($civilDate)->year;
        $calendars = HrHolidayCalendar::query()
            ->where('tenant_id', $tenantId)
            ->where('calendar_year', $year)
            ->get();

        $calendarId = $this->resolveCalendarIdForYear($calendars, $orgUnitId, $year);
        if ($calendarId === null) {
            return null;
        }

        return HrHoliday::query()
            ->where('tenant_id', $tenantId)
            ->where('calendar_id', $calendarId)
            ->whereDate('holiday_date', $civilDate)
            ->first();
    }

    /**
     * @param  Collection<int, HrHolidayCalendar>  $calendars
     */
    private function resolveCalendarIdForYear(Collection $calendars, ?int $orgUnitId, int $year): ?int
    {
        $yearCalendars = $calendars->where('calendar_year', $year);
        if ($yearCalendars->isEmpty()) {
            return null;
        }

        if ($orgUnitId !== null) {
            $orgCalendar = $yearCalendars
                ->where('organization_unit_id', $orgUnitId)
                ->sortByDesc('is_default')
                ->first();

            if ($orgCalendar !== null) {
                return (int) $orgCalendar->id;
            }
        }

        $defaultCalendar = $yearCalendars->whereNull('organization_unit_id')->where('is_default', true)->first();

        return $defaultCalendar !== null ? (int) $defaultCalendar->id : null;
    }
}
