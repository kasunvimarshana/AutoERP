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
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\Enums\AnomalyType;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\CredentialStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Models\HrAttendancePunch;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrShiftBreak;

final class AttendanceCalculationEngine
{
    public function __construct(
        private readonly ShiftRosterService $rosterService,
        private readonly TimezoneResolverInterface $timezones,
        private readonly AttendancePeriodService $periods,
    ) {}

    public function recordPunch(int $tenantId, PunchData $data): HrAttendancePunch
    {
        return DB::transaction(function () use ($tenantId, $data): HrAttendancePunch {
            $this->periods->lockForAttendanceWrite($tenantId);
            $employee = $this->lockEmployee($tenantId, $data->employeeId);

            return $this->storePunch($employee, $data);
        }, attempts: 3);
    }

    public function recordCorrectionPunch(int $tenantId, string $attendanceDate, PunchData $data, bool $replace): HrAttendancePunch
    {
        return DB::transaction(function () use ($tenantId, $attendanceDate, $data, $replace): HrAttendancePunch {
            $this->periods->lockForAttendanceWrite($tenantId);
            $employee = $this->lockEmployee($tenantId, $data->employeeId);
            if ($replace) {
                $employee->attendancePunches()
                    ->whereDate('attendance_date', $attendanceDate)
                    ->where('punch_type', $data->punchType)
                    ->where('is_ignored', false)
                    ->get()
                    ->each(static fn (HrAttendancePunch $punch) => $punch->update([
                        'is_ignored' => true,
                        'row_version' => $punch->row_version + 1,
                    ]));
            }

            return $this->storePunch($employee, $data, $attendanceDate);
        }, attempts: 3);
    }

    public function inferPunchType(HrEmployee $employee, string $timestamp): PunchType
    {
        $timezone = $this->timezones->resolve((int) $employee->tenant_id, $employee->organization_unit_id);
        $time = CarbonImmutable::parse($timestamp, $timezone)->setTimezone($timezone);
        $date = $this->resolvePunchDate($employee, $time, PunchType::Out);
        $lastPunch = $employee->attendancePunches()->whereDate('attendance_date', $date)
            ->where('punch_time', '<=', $time->setTimezone(date_default_timezone_get()))
            ->whereIn('punch_type', [PunchType::In, PunchType::Out])
            ->where('is_ignored', false)
            ->orderByDesc('punch_time')->orderByDesc('id')->first();

        return $lastPunch?->punch_type === PunchType::In ? PunchType::Out : PunchType::In;
    }

    private function storePunch(HrEmployee $employee, PunchData $data, ?string $attendanceDate = null): HrAttendancePunch
    {
        $tenantId = (int) $employee->tenant_id;
        $timezone = $this->timezones->resolve($tenantId, $employee->organization_unit_id);
        $punchTimestamp = $data->punchTime !== null
            ? CarbonImmutable::parse($data->punchTime, $timezone)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);
        $civilDate = $attendanceDate ?? $this->resolvePunchDate($employee, $punchTimestamp, $data->punchType);
        $storageTime = $punchTimestamp->setTimezone(date_default_timezone_get());

        if ($data->idempotencyHash !== null) {
            $hashDuplicate = $employee->attendancePunches()
                ->where('idempotency_hash', $data->idempotencyHash)
                ->first();
            if ($hashDuplicate !== null) {
                return $hashDuplicate;
            }
        }

        if ($data->organizationUnitId !== null && $employee->organization_unit_id !== null
            && $employee->organization_unit_id !== $data->organizationUnitId) {
            throw new InvalidArgumentException('The employee is outside the attendance workspace.');
        }
        if (($employee->joined_date !== null && $civilDate < $employee->joined_date->toDateString())
            || ($employee->resigned_date !== null && $civilDate > $employee->resigned_date->toDateString())
            || ($civilDate >= $this->timezones->todayDateString($tenantId, $employee->organization_unit_id)
                && ! in_array($employee->status, [EmployeeStatus::Active, EmployeeStatus::OnLeave], true))) {
            throw new InvalidArgumentException('This employee is ineligible for attendance on the requested date.');
        }
        if ($data->credentialId !== null) {
            $credential = $employee->attendanceCredentials()->lockForUpdate()->find($data->credentialId);
            if ($credential?->status !== CredentialStatus::Active || $credential->expires_at?->isPast()) {
                throw new InvalidArgumentException('The employee credential is unavailable for attendance.');
            }
        }

        $record = $this->findDailyRecord($employee, $civilDate);
        if ($record?->lock_status === AttendanceLockStatus::Finalized || $this->periods->includesAny($employee, [$civilDate])) {
            throw new InvalidArgumentException('Cannot record a punch for finalized attendance.');
        }

        // A near-identical tap is only a duplicate if no other punch separates the two.
        $nearbyPunches = $employee->attendancePunches()
            ->whereDate('attendance_date', $civilDate)
            ->where('is_ignored', false)
            ->whereBetween('punch_time', [$storageTime->subSeconds(120), $storageTime->addSeconds(120)]);
        $previous = (clone $nearbyPunches)->where('punch_time', '<=', $storageTime)
            ->orderByDesc('punch_time')->orderByDesc('id')->first(['punch_type']);
        $recentDuplicate = $previous?->punch_type === $data->punchType
            || $nearbyPunches->where('punch_time', '>', $storageTime)
                ->orderBy('punch_time')->orderBy('id')->first(['punch_type'])?->punch_type === $data->punchType;

        $punch = $employee->attendancePunches()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $employee->organization_unit_id ?? $data->organizationUnitId,
            'attendance_record_id' => $record?->getKey(),
            'attendance_date' => $civilDate,
            'punch_time' => $storageTime,
            'punch_type' => $data->punchType,
            'punch_source' => $data->punchSource,
            'capture_method' => $data->captureMethod,
            'credential_id' => $data->credentialId,
            'accuracy_meters' => $data->accuracyMeters,
            'device_fingerprint' => $data->deviceFingerprint,
            'photo_path' => $data->photoPath,
            'geofence_id' => $data->geofenceId,
            'idempotency_hash' => $data->idempotencyHash,
            'device_id' => $data->deviceId,
            'ip_address' => $data->ipAddress,
            'latitude' => $data->latitude,
            'longitude' => $data->longitude,
            'is_verified' => true,
            'is_ignored' => $recentDuplicate,
            'notes' => $data->notes,
        ]);

        if (! $recentDuplicate) {
            $this->calculateDailyRecord($employee, $civilDate, $record, punchRecorded: true);
        }

        return $punch->refresh();
    }

    public function recalculateDailyRecord(int $tenantId, int $employeeId, string $attendanceDate, bool $scanAnomalies = false): ?HrAttendanceRecord
    {
        $date = CarbonImmutable::parse($attendanceDate)->toDateString();

        return DB::transaction(function () use ($tenantId, $employeeId, $date, $scanAnomalies): ?HrAttendanceRecord {
            $this->periods->lockForAttendanceWrite($tenantId);
            $employee = $this->lockEmployee($tenantId, $employeeId);
            $record = $this->findDailyRecord($employee, $date);
            if ($this->periods->includesAny($employee, [$date])) {
                if ($scanAnomalies) {
                    return $record;
                }

                throw new InvalidArgumentException('Cannot recalculate finalized attendance.');
            }
            if ($scanAnomalies && ($record?->is_regularized || $record?->lock_status === AttendanceLockStatus::Finalized)) {
                return $record;
            }

            return $this->calculateDailyRecord($employee, $date, $record, $scanAnomalies);
        }, attempts: 3);
    }

    private function resolvePunchDate(HrEmployee $employee, CarbonImmutable $punchTime, PunchType $type): string
    {
        $today = $punchTime->toDateString();
        $yesterday = $punchTime->subDay()->toDateString();
        $previousShift = $this->rosterService->resolveShift((int) $employee->tenant_id, (int) $employee->getKey(), $yesterday);
        if (! $previousShift->isOvernight || $previousShift->endTime === null) {
            return $today;
        }

        $end = CarbonImmutable::parse("{$today} {$previousShift->endTime}", $punchTime->getTimezone());
        $currentShift = $this->rosterService->resolveShift((int) $employee->tenant_id, (int) $employee->getKey(), $today);
        $nextStart = $currentShift->startTime === null ? null
            : CarbonImmutable::parse("{$today} {$currentShift->startTime}", $punchTime->getTimezone());

        if ($punchTime->lessThanOrEqualTo($end->addMinutes($previousShift->graceOutMinutes))
            && ($nextStart === null || $punchTime->lessThan($nextStart))) {
            return $yesterday;
        }
        if ($type === PunchType::In) {
            return $today;
        }

        // A recorded overnight session can continue past the scheduled end.
        $records = $employee->attendanceRecords()->whereDate('attendance_date', '>=', $yesterday)
            ->whereDate('attendance_date', '<=', $today)->get()
            ->keyBy(static fn (HrAttendanceRecord $record): string => $record->attendance_date->toDateString());
        $previousRecord = $records->get($yesterday);
        $currentRecord = $records->get($today);
        if ($previousRecord?->first_punch_in !== null && $previousRecord?->last_punch_out === null
            && $currentRecord?->first_punch_in === null && ($nextStart === null || $punchTime->lessThanOrEqualTo($nextStart))) {
            return $yesterday;
        }

        return $today;
    }

    private function lockEmployee(int $tenantId, int $employeeId): HrEmployee
    {
        return HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($employeeId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function findDailyRecord(HrEmployee $employee, string $date): ?HrAttendanceRecord
    {
        return $employee->attendanceRecords()
            ->whereDate('attendance_date', $date)
            ->lockForUpdate()
            ->first();
    }

    private function calculateDailyRecord(
        HrEmployee $employee,
        string $attendanceDate,
        ?HrAttendanceRecord $record,
        bool $scanAnomalies = false,
        bool $punchRecorded = false,
    ): HrAttendanceRecord {
        $tenantId = (int) $employee->tenant_id;
        $employeeId = (int) $employee->getKey();
        $timezone = $this->timezones->resolve($tenantId, $employee->organization_unit_id);
        if ($record === null) {
            $record = $employee->attendanceRecords()->create([
                'tenant_id' => $tenantId,
                'attendance_date' => $attendanceDate,
                'organization_unit_id' => $employee->organization_unit_id,
                'status' => AttendanceStatus::Unresolved,
                'lock_status' => AttendanceLockStatus::Open,
            ]);
        }

        if ($record->lock_status === AttendanceLockStatus::Finalized) {
            throw new InvalidArgumentException('Cannot recalculate finalized attendance records.');
        }

        if ($record->manualOverride()->sharedLock()->first(['id']) !== null) {
            if ($punchRecorded) {
                $record->update(['row_version' => $record->row_version + 1]);
            }

            return $record;
        }

        $resolvedShift = $this->rosterService->resolveShift($tenantId, $employeeId, $attendanceDate);
        $shift = $resolvedShift->shift;
        $recordedHoliday = $record->holidayRate()->first();

        // Check if employee has an approved leave covering this date
        $hasApprovedLeave = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->whereDate('start_date', '<=', $attendanceDate)
            ->whereDate('end_date', '>=', $attendanceDate)
            ->where('status', LeaveRequestStatus::Approved)
            ->where(static function ($query) use ($attendanceDate): void {
                $query->whereHas('days', static fn ($days) => $days->whereDate('leave_date', $attendanceDate)->where('days', '1.00'))
                    ->orWhere(static fn ($legacy) => $legacy->whereDoesntHave('days')->where('duration_type', LeaveDurationType::FullDay));
            })
            ->exists();

        // Get non-ignored punches sorted by punch_time
        $punches = $employee->attendancePunches()
            ->whereDate('attendance_date', $attendanceDate)
            ->where('is_ignored', false)
            ->orderBy('punch_time', 'asc')
            ->orderBy('id')
            ->get();

        // Link punches to this record
        foreach ($punches as $punch) {
            if ($punch->attendance_record_id !== $record->getKey()) {
                $punch->update(['attendance_record_id' => $record->getKey(), 'row_version' => $punch->row_version + 1]);
            }
        }

        $organizationUnitId = $record->organization_unit_id ?? $employee->organization_unit_id;
        $shiftBreaks = $shift?->breaks()
            ->forTenant($tenantId, $organizationUnitId)
            ->when($organizationUnitId === null, static fn ($breaks) => $breaks->whereNull('organization_unit_id'))
            ->orderBy('id')
            ->get() ?? collect();

        $firstIn = null;
        $lastOut = null;
        $activeIn = null;
        $elapsedMinutes = 0;
        $breakMinutes = 0;
        $unpaidBreakMinutes = 0;
        $activeBreak = null;
        $hasUnpairedBreak = false;
        $hasUnmatchedOut = false;

        foreach ($punches as $punch) {
            $time = CarbonImmutable::instance($punch->punch_time)->setTimezone($timezone);
            $type = $punch->punch_type;

            if ($type === PunchType::In) {
                $firstIn ??= $time;
                $activeIn ??= $time;

                continue;
            }

            if ($type === PunchType::Out) {
                $lastOut = $time;
                if ($activeIn === null || $time->lessThanOrEqualTo($activeIn)) {
                    $hasUnmatchedOut = true;

                    continue;
                }

                $elapsedMinutes += (int) $activeIn->diffInMinutes($time);
                $activeIn = null;
                $hasUnpairedBreak = $hasUnpairedBreak || $activeBreak !== null;
                $activeBreak = null;

                continue;
            }

            if (in_array($type, [PunchType::BreakOut, PunchType::MealOut], true)) {
                if ($activeIn === null || $activeBreak !== null) {
                    $hasUnpairedBreak = true;
                } else {
                    $activeBreak = ['time' => $time, 'is_meal' => $type === PunchType::MealOut];
                }

                continue;
            }

            $isMeal = $type === PunchType::MealIn;
            if ($activeBreak === null || $activeBreak['is_meal'] !== $isMeal) {
                $hasUnpairedBreak = true;

                continue;
            }

            $duration = (int) $activeBreak['time']->diffInMinutes($time);
            $breakMinutes += $duration;
            $eligibleBreaks = $shiftBreaks->filter(static fn (HrShiftBreak $break): bool => ($break->break_type === 'meal') === $isMeal);
            $breakStartTime = $activeBreak['time']->toTimeString();
            $scheduledBreaks = $eligibleBreaks->filter(static fn (HrShiftBreak $break): bool => $break->includesStartTime($breakStartTime));
            $matchedBreak = $scheduledBreaks->count() === 1 ? $scheduledBreaks->first() : $eligibleBreaks->first();
            if (! ($matchedBreak?->is_paid ?? $shift?->is_break_paid ?? false)) {
                $unpaidBreakMinutes += $duration;
            }
            $activeBreak = null;
        }

        $scheduledMinutes = $resolvedShift->scheduledMinutes;
        $totalWorkedMinutes = 0;
        $lateArrivalMinutes = 0;
        $earlyDepartureMinutes = 0;
        $overtimeMinutes = 0;
        $doubleTimeMinutes = 0;

        if ($elapsedMinutes > 0 && $firstIn !== null && $lastOut !== null) {
            $totalWorkedMinutes = max(0, $elapsedMinutes - $unpaidBreakMinutes);

            // Auto deduct mandatory configured shift breaks or legacy auto_deduct_break when no break was punched
            if ($breakMinutes === 0 && $shift !== null) {
                $mandatoryBreaks = $shiftBreaks->where('is_mandatory', true);
                if ($mandatoryBreaks->isNotEmpty()) {
                    $mandatoryTotal = (int) $mandatoryBreaks->sum('duration_minutes');
                    $mandatoryUnpaid = (int) $mandatoryBreaks->where('is_paid', false)->sum('duration_minutes');
                    if ($totalWorkedMinutes >= (int) $shift->auto_deduct_threshold_minutes && $totalWorkedMinutes > $mandatoryTotal) {
                        $totalWorkedMinutes = max(0, $totalWorkedMinutes - $mandatoryUnpaid);
                        $unpaidBreakMinutes += $mandatoryUnpaid;
                        $breakMinutes += $mandatoryTotal;
                    }
                } elseif ($shift->auto_deduct_break && $totalWorkedMinutes >= (int) $shift->auto_deduct_threshold_minutes) {
                    $deduction = (int) $shift->auto_deduct_break_minutes;
                    $totalWorkedMinutes = max(0, $totalWorkedMinutes - $deduction);
                    $unpaidBreakMinutes += $deduction;
                    $breakMinutes += $deduction;
                }
            }

            // Tardiness calculation
            if ($resolvedShift->isWorkingDay && ! $shift?->is_flexible && $resolvedShift->startTime !== null) {
                $scheduledStart = CarbonImmutable::parse("{$attendanceDate} {$resolvedShift->startTime}", $timezone);
                $graceStart = $scheduledStart->addMinutes($resolvedShift->graceInMinutes);
                if ($firstIn->greaterThan($graceStart)) {
                    $lateArrivalMinutes = (int) $scheduledStart->diffInMinutes($firstIn);
                }
            }

            // Early departure calculation
            if ($resolvedShift->isWorkingDay && ! $shift?->is_flexible && $resolvedShift->endTime !== null) {
                $scheduledEnd = CarbonImmutable::parse("{$attendanceDate} {$resolvedShift->endTime}", $timezone);
                if ($resolvedShift->isOvernight) {
                    $scheduledEnd = $scheduledEnd->addDay();
                }
                $graceEnd = $scheduledEnd->subMinutes($resolvedShift->graceOutMinutes);
                if ($lastOut->lessThan($graceEnd)) {
                    $earlyDepartureMinutes = (int) $lastOut->diffInMinutes($scheduledEnd);
                }
            }

            // Overtime & Double time
            if ($recordedHoliday !== null || $resolvedShift->isHoliday || $resolvedShift->isRestDay) {
                $doubleTimeMinutes = $totalWorkedMinutes;
                $regularMinutes = 0;

                if ($recordedHoliday === null && $resolvedShift->holidayOvertimeMultiplier !== null && $totalWorkedMinutes > 0) {
                    $record->holidayRate()->create([
                        'tenant_id' => $tenantId,
                        'multiplier' => $resolvedShift->holidayOvertimeMultiplier,
                    ]);
                }
            } else {
                $regularMinutes = min($totalWorkedMinutes, $scheduledMinutes);
                if ($totalWorkedMinutes > $scheduledMinutes && $scheduledMinutes > 0) {
                    $overtimeMinutes = $totalWorkedMinutes - $scheduledMinutes;
                }
            }
        } else {
            $regularMinutes = 0;
        }

        $anomalyType = null;
        $requiresRegularization = false;

        // Attendance Status Determination
        if ($hasApprovedLeave) {
            $status = AttendanceStatus::OnLeave;
        } elseif ($punches->isEmpty()) {
            if ($resolvedShift->isHoliday) {
                $status = AttendanceStatus::Holiday;
            } elseif ($resolvedShift->isRestDay) {
                $status = AttendanceStatus::RestDay;
            } elseif ($attendanceDate < $this->timezones->todayDateString($tenantId, $employee->organization_unit_id)) {
                $status = AttendanceStatus::Absent;
            } else {
                $status = AttendanceStatus::Unresolved;
            }
        } else {
            // Punches exist
            if ($firstIn === null || $lastOut === null || $activeIn !== null || $hasUnmatchedOut) {
                $status = AttendanceStatus::Unresolved;
                $anomalyType = $firstIn === null || $hasUnmatchedOut ? AnomalyType::MissingIn : AnomalyType::MissingOut;
                $requiresRegularization = true;
            } else {
                if ($hasUnpairedBreak || $activeBreak !== null) {
                    $anomalyType = AnomalyType::UnpairedBreak;
                    $requiresRegularization = true;
                } elseif ($totalWorkedMinutes > 16 * 60) {
                    $anomalyType = AnomalyType::ExcessiveHours;
                    $requiresRegularization = true;
                }

                $halfDayThreshold = $shift?->half_day_threshold_minutes ?? 240;
                $fullDayThreshold = $shift?->full_day_threshold_minutes ?? 480;

                if ($recordedHoliday !== null || $resolvedShift->isHoliday) {
                    $status = AttendanceStatus::Holiday;
                } elseif ($totalWorkedMinutes < $halfDayThreshold) {
                    $status = AttendanceStatus::HalfDay;
                } elseif ($lateArrivalMinutes > 0) {
                    $status = AttendanceStatus::Late;
                } elseif ($totalWorkedMinutes >= $fullDayThreshold || $totalWorkedMinutes >= $scheduledMinutes) {
                    $status = AttendanceStatus::Present;
                } else {
                    $status = AttendanceStatus::HalfDay;
                }
            }
        }

        if ($scanAnomalies && ! $hasApprovedLeave) {
            if ($anomalyType === null && $scheduledMinutes > 240 && $totalWorkedMinutes > 0 && $totalWorkedMinutes < 60) {
                $anomalyType = AnomalyType::ShortShift;
                $requiresRegularization = true;
            }
            if ($anomalyType !== null) {
                $status = in_array($anomalyType, [AnomalyType::MissingIn, AnomalyType::MissingOut], true)
                    ? AttendanceStatus::MissingPunch : AttendanceStatus::Anomalous;
            }
        }

        $record->update([
            'row_version' => $record->row_version + 1,
            'shift_id' => $shift?->getKey(),
            'first_punch_in' => $firstIn?->setTimezone(date_default_timezone_get()),
            'last_punch_out' => $lastOut?->setTimezone(date_default_timezone_get()),
            'scheduled_minutes' => $scheduledMinutes,
            'total_worked_minutes' => $totalWorkedMinutes,
            'total_break_minutes' => $breakMinutes,
            'unpaid_break_minutes' => $unpaidBreakMinutes,
            'regular_minutes' => $regularMinutes,
            'overtime_minutes' => $overtimeMinutes,
            'double_time_minutes' => $doubleTimeMinutes,
            'late_arrival_minutes' => $lateArrivalMinutes,
            'early_departure_minutes' => $earlyDepartureMinutes,
            'status' => $status,
            'anomaly_type' => $anomalyType,
            'requires_regularization' => $requiresRegularization,
        ]);

        return $record->refresh();
    }
}
