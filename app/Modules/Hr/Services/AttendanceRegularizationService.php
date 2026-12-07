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
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\AttendanceAdjustmentData;
use Modules\Hr\DTOs\AttendanceRegularizationData;
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\PunchSource;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Enums\RegularizationStatus;
use Modules\Hr\Enums\RegularizationType;
use Modules\Hr\Models\HrAttendanceAdjustment;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrAttendanceRegularization;
use Modules\Hr\Models\HrEmployee;

final class AttendanceRegularizationService
{
    public function __construct(
        private readonly AttendanceCalculationEngine $calculationEngine,
        private readonly ShiftRosterService $roster,
        private readonly TimezoneResolverInterface $timezones,
        private readonly AttendancePeriodService $periods,
    ) {}

    public function requestRegularization(int $tenantId, AttendanceRegularizationData $data): HrAttendanceRegularization
    {
        return DB::transaction(function () use ($tenantId, $data): HrAttendanceRegularization {
            $this->periods->lockForAttendanceWrite($tenantId);

            return $this->createRegularization($tenantId, $data);
        }, attempts: 3);
    }

    private function createRegularization(int $tenantId, AttendanceRegularizationData $data): HrAttendanceRegularization
    {
        $employee = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $data->employeeId)
            ->firstOrFail();

        $date = CarbonImmutable::parse($data->attendanceDate)->toDateString();
        $record = $employee->attendanceRecords()
            ->whereDate('attendance_date', $date)
            ->first();

        if ($data->attendanceRecordId !== null && $data->attendanceRecordId !== $record?->getKey()) {
            throw new InvalidArgumentException('The attendance record must match the employee and attendance date.');
        }
        if ($record?->lock_status === AttendanceLockStatus::Finalized || $this->periods->includesAny($employee, [$date])) {
            throw new InvalidArgumentException('Cannot submit regularization for a finalized attendance period.');
        }

        [$clockIn, $clockOut] = $this->validateProposedTimes(
            $employee, $date, $data->regularizationType, $data->proposedClockIn, $data->proposedClockOut,
        );

        return HrAttendanceRegularization::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId ?? $employee->organization_unit_id,
            'attendance_record_id' => $data->attendanceRecordId ?? $record?->getKey(),
            'employee_id' => $data->employeeId,
            'attendance_date' => $date,
            'regularization_type' => $data->regularizationType,
            'proposed_clock_in' => $clockIn?->setTimezone(date_default_timezone_get()),
            'proposed_clock_out' => $clockOut?->setTimezone(date_default_timezone_get()),
            'reason_code' => $data->reasonCode,
            'employee_notes' => $data->employeeNotes,
            'status' => RegularizationStatus::Pending,
        ]);
    }

    public function actionRegularization(
        HrAttendanceRegularization $regularization,
        int $managerUserId,
        bool $approve,
        ?string $notes = null,
    ): HrAttendanceRegularization {
        return DB::transaction(function () use ($regularization, $managerUserId, $approve, $notes): HrAttendanceRegularization {
            $regularization = HrAttendanceRegularization::query()->whereKey($regularization->getKey())->lockForUpdate()->firstOrFail();

            return $this->applyRegularizationAction($regularization, $managerUserId, $approve, $notes);
        }, attempts: 3);
    }

    private function applyRegularizationAction(HrAttendanceRegularization $regularization, int $managerUserId, bool $approve, ?string $notes): HrAttendanceRegularization
    {
        if ($regularization->status !== RegularizationStatus::Pending) {
            throw new InvalidArgumentException('Only pending regularizations can be actioned.');
        }

        $tenantId = (int) $regularization->tenant_id;
        $employeeId = (int) $regularization->employee_id;
        $attendanceDate = CarbonImmutable::parse($regularization->attendance_date)->toDateString();
        if ($approve) {
            $this->periods->lockForAttendanceWrite($tenantId);
        }

        $employee = $regularization->employee()->lockForUpdate()->firstOrFail();
        $record = $employee->attendanceRecords()
            ->whereDate('attendance_date', $attendanceDate)
            ->lockForUpdate()
            ->first();

        if ($approve) {
            if ($record?->lock_status === AttendanceLockStatus::Finalized || $this->periods->includesAny($employee, [$attendanceDate])) {
                throw new InvalidArgumentException('Cannot approve regularization for a finalized attendance period.');
            }

            $prevStatus = $record?->status ?? AttendanceStatus::Unresolved;
            $prevWorked = (int) $record?->total_worked_minutes;
            $prevOt = (int) $record?->overtime_minutes;
            [$clockIn, $clockOut] = $this->validateProposedTimes(
                $employee,
                $attendanceDate,
                $regularization->regularization_type,
                $regularization->proposed_clock_in?->toIso8601String(),
                $regularization->proposed_clock_out?->toIso8601String(),
            );
            $effectiveIn = $clockIn ?? $record?->first_punch_in;
            $effectiveOut = $clockOut ?? $record?->last_punch_out;
            if ($effectiveIn !== null && $effectiveOut !== null && $effectiveIn >= $effectiveOut) {
                throw new InvalidArgumentException('Clock-out must occur after clock-in.');
            }

            $record?->manualOverride()->lockForUpdate()->first()?->delete();
            $replace = $regularization->regularization_type === RegularizationType::IncorrectTime;
            foreach ([PunchType::In->value => $clockIn, PunchType::Out->value => $clockOut] as $type => $time) {
                if ($time === null) {
                    continue;
                }
                $this->calculationEngine->recordCorrectionPunch($tenantId, $attendanceDate, new PunchData(
                    employeeId: $employeeId,
                    punchType: PunchType::from($type),
                    punchTime: $time->toIso8601String(),
                    punchSource: PunchSource::SystemResolved,
                    notes: 'Regularization approved by user #'.$managerUserId,
                ), $replace);
            }

            $record = $this->calculationEngine->recalculateDailyRecord($tenantId, $employeeId, $attendanceDate);
            $record->update([
                'row_version' => $record->row_version + 1,
                'is_regularized' => ! $record->requires_regularization,
            ]);

            // Create immutable audit ledger record
            HrAttendanceAdjustment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $regularization->organization_unit_id,
                'attendance_record_id' => $record->getKey(),
                'regularization_id' => $regularization->getKey(),
                'adjusted_by' => $managerUserId,
                'previous_status' => $prevStatus,
                'new_status' => $record->status,
                'previous_worked_minutes' => $prevWorked,
                'new_worked_minutes' => (int) $record->total_worked_minutes,
                'previous_overtime_minutes' => $prevOt,
                'new_overtime_minutes' => (int) $record->overtime_minutes,
                'adjustment_reason' => 'Regularization approved: '.$regularization->reason_code.($notes ? ' - '.$notes : ''),
            ]);
        }

        $regularization->update([
            'row_version' => $regularization->row_version + 1,
            'attendance_record_id' => $record?->getKey(),
            'status' => $approve ? RegularizationStatus::Approved : RegularizationStatus::Rejected,
            'actioned_by' => $managerUserId,
            'actioned_at' => now(),
            'action_notes' => $notes,
        ]);

        return $regularization->refresh();
    }

    public function directAdjust(
        int $tenantId,
        AttendanceAdjustmentData $data,
        int $expectedVersion,
        ?int $organizationUnitId = null,
    ): ?HrAttendanceAdjustment {
        return DB::transaction(function () use ($tenantId, $data, $expectedVersion, $organizationUnitId): ?HrAttendanceAdjustment {
            $record = $this->lockEditableRecord($tenantId, $data->attendanceRecordId, $organizationUnitId);
            if ($record->row_version !== $expectedVersion) {
                return null;
            }

            return $this->applyDirectAdjustment($record, $data);
        }, attempts: 3);
    }

    private function lockEditableRecord(int $tenantId, int $recordId, ?int $organizationUnitId): HrAttendanceRecord
    {
        $this->periods->lockForAttendanceWrite($tenantId);
        $scope = HrAttendanceRecord::query()->forTenant($tenantId, $organizationUnitId)->whereKey($recordId);
        $employee = (clone $scope)->firstOrFail(['employee_id'])->employee()->lockForUpdate()->firstOrFail();
        $record = $scope->lockForUpdate()->firstOrFail();

        if ($record->lock_status === AttendanceLockStatus::Finalized
            || $this->periods->includesAny($employee, [$record->attendance_date->toDateString()])) {
            throw new InvalidArgumentException('Cannot adjust a finalized attendance record.');
        }

        return $record;
    }

    private function applyDirectAdjustment(HrAttendanceRecord $record, AttendanceAdjustmentData $data): HrAttendanceAdjustment
    {
        $tenantId = (int) $record->tenant_id;
        if ($data->adjustedBy === null || $data->newWorkedMinutes < 0 || $data->newWorkedMinutes > 65535
            || $data->newOvertimeMinutes < 0 || $data->newOvertimeMinutes > $data->newWorkedMinutes) {
            throw new InvalidArgumentException('An actor and valid worked and overtime minutes are required.');
        }
        if ($data->regularizationId !== null && ! $record->regularizations()->whereKey($data->regularizationId)->exists()) {
            throw new InvalidArgumentException('The regularization must belong to the attendance record being adjusted.');
        }

        $prevStatus = $record->status;
        $prevWorked = (int) $record->total_worked_minutes;
        $prevOt = (int) $record->overtime_minutes;
        $remainingMinutes = $data->newWorkedMinutes - $data->newOvertimeMinutes;
        $premiumMinutes = $record->double_time_minutes > 0 || $record->holidayRate()->exists()
            || in_array($record->status, [AttendanceStatus::Holiday, AttendanceStatus::RestDay], true) ? $remainingMinutes : 0;
        if ($premiumMinutes > 0 && $record->status === AttendanceStatus::Holiday && ! $record->holidayRate()->exists()) {
            $shift = $this->roster->resolveShift($tenantId, (int) $record->employee_id, $record->attendance_date->toDateString());
            if ($shift->holidayOvertimeMultiplier !== null) {
                $record->holidayRate()->create(['tenant_id' => $tenantId, 'multiplier' => $shift->holidayOvertimeMultiplier]);
            }
        }

        // Apply update directly
        $record->update([
            'row_version' => $record->row_version + 1,
            'status' => $data->newStatus,
            'total_worked_minutes' => $data->newWorkedMinutes,
            'overtime_minutes' => $data->newOvertimeMinutes,
            'regular_minutes' => $remainingMinutes - $premiumMinutes,
            'double_time_minutes' => $premiumMinutes,
            'is_regularized' => true,
            'requires_regularization' => false,
            'anomaly_type' => null,
        ]);

        $adjustment = $record->adjustments()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $record->organization_unit_id,
            'regularization_id' => $data->regularizationId,
            'adjusted_by' => $data->adjustedBy,
            'previous_status' => $prevStatus,
            'new_status' => $data->newStatus,
            'previous_worked_minutes' => $prevWorked,
            'new_worked_minutes' => $data->newWorkedMinutes,
            'previous_overtime_minutes' => $prevOt,
            'new_overtime_minutes' => $data->newOvertimeMinutes,
            'adjustment_reason' => $data->adjustmentReason,
        ]);

        $override = $record->manualOverride()->lockForUpdate()->first() ?? $record->manualOverride()->make();
        $override->fill(['tenant_id' => $tenantId, 'attendance_adjustment_id' => $adjustment->getKey()])->save();

        return $adjustment;
    }

    public function useRecordedPunches(
        int $tenantId,
        int $recordId,
        int $expectedVersion,
        ?int $organizationUnitId,
        int $actorId,
        string $reason,
    ): ?HrAttendanceRecord {
        return DB::transaction(function () use ($tenantId, $recordId, $expectedVersion, $organizationUnitId, $actorId, $reason): ?HrAttendanceRecord {
            $record = $this->lockEditableRecord($tenantId, $recordId, $organizationUnitId);
            if ($record->row_version !== $expectedVersion) {
                return null;
            }

            $override = $record->manualOverride()->lockForUpdate()->first();
            if ($override === null) {
                throw new InvalidArgumentException('This attendance record has no active manual adjustment.');
            }

            $override->delete();
            $recalculated = $this->calculationEngine->recalculateDailyRecord(
                $tenantId, (int) $record->employee_id, $record->attendance_date->toDateString(),
            );
            $recalculated->update(['is_regularized' => false]);
            $recalculated->adjustments()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $record->organization_unit_id,
                'adjusted_by' => $actorId,
                'previous_status' => $record->status,
                'new_status' => $recalculated->status,
                'previous_worked_minutes' => $record->total_worked_minutes,
                'new_worked_minutes' => $recalculated->total_worked_minutes,
                'previous_overtime_minutes' => $record->overtime_minutes,
                'new_overtime_minutes' => $recalculated->overtime_minutes,
                'adjustment_reason' => 'Recalculated from recorded punches: '.$reason,
            ]);

            return $recalculated->loadExists('manualOverride');
        }, attempts: 3);
    }

    public function cancelRegularization(HrAttendanceRegularization $regularization, ?string $notes = null): HrAttendanceRegularization
    {
        if ($regularization->status !== RegularizationStatus::Pending) {
            throw new InvalidArgumentException('Only pending regularizations can be cancelled.');
        }

        $regularization->update([
            'row_version' => ((int) $regularization->row_version) + 1,
            'status' => RegularizationStatus::Cancelled,
            'actioned_at' => now(),
            'action_notes' => $notes,
        ]);

        return $regularization->refresh();
    }

    public function lockRecords(int $tenantId, string $startDate, string $endDate, ?int $organizationUnitId = null, ?int $closedBy = null): int
    {
        return $this->periods->close($tenantId, $startDate, $endDate, $organizationUnitId, $closedBy);
    }

    /** @return array{?CarbonImmutable, ?CarbonImmutable} */
    private function validateProposedTimes(
        HrEmployee $employee,
        string $date,
        RegularizationType $type,
        ?string $in,
        ?string $out,
    ): array {
        if ($in === null && $out === null) {
            throw new InvalidArgumentException('Enter at least one corrected punch time.');
        }
        if ($in === null && in_array($type, [RegularizationType::MissingIn, RegularizationType::BothMissing], true)) {
            throw new InvalidArgumentException('Enter the missing clock-in time.');
        }
        if ($out === null && in_array($type, [RegularizationType::MissingOut, RegularizationType::BothMissing], true)) {
            throw new InvalidArgumentException('Enter the missing clock-out time.');
        }

        $tenantId = (int) $employee->tenant_id;
        $timezone = $this->timezones->resolve($tenantId, $employee->organization_unit_id);
        $inTime = $in === null ? null : CarbonImmutable::parse($in, $timezone)->setTimezone($timezone);
        $outTime = $out === null ? null : CarbonImmutable::parse($out, $timezone)->setTimezone($timezone);
        $now = CarbonImmutable::now($timezone);
        if ($inTime?->greaterThan($now) || $outTime?->greaterThan($now)) {
            throw new InvalidArgumentException('Corrected punch times must be in the past or present.');
        }

        if ($inTime !== null && $inTime->toDateString() !== $date) {
            throw new InvalidArgumentException('Clock-in must match the attendance date.');
        }
        if ($outTime !== null && $outTime->toDateString() !== $date) {
            $shift = $this->roster->resolveShift($tenantId, (int) $employee->getKey(), $date);
            $nextDate = CarbonImmutable::parse($date, $timezone)->addDay()->toDateString();
            if (! $shift->isOvernight || $outTime->toDateString() !== $nextDate) {
                throw new InvalidArgumentException('Clock-out must match the attendance date or the next day for an overnight shift.');
            }
        }
        if ($inTime !== null && $outTime !== null && $inTime->greaterThanOrEqualTo($outTime)) {
            throw new InvalidArgumentException('Clock-out must occur after clock-in.');
        }

        return [$inTime, $outTime];
    }
}
