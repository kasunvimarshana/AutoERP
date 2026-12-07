<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Services\LeaveManagementService;

final class PayrollAttendanceIntegrationService
{
    public function __construct(private readonly LeaveManagementService $leaves) {}

    /**
     * @return array{
     *     worked_days: string,
     *     absent_days: string,
     *     unpaid_leave_days: string,
     *     overtime_minutes: int,
     *     overtime_hours: string,
     *     double_time_hours: string,
     *     holiday_overtime_minutes_by_multiplier: array<string, int>
     * }
     */
    public function aggregateAttendance(int $tenantId, int $employeeId, string $startDate, string $endDate): array
    {
        // Fetch daily attendance records in range
        $records = HrAttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->whereDate('attendance_date', '>=', $startDate)
            ->whereDate('attendance_date', '<=', $endDate)
            ->with('holidayRate')
            ->get();

        $leaves = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('status', LeaveRequestStatus::Approved)
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->with(['days', 'leaveType'])
            ->get();

        $leaveCoverage = [];
        $unpaidDays = '0.00';
        foreach ($leaves as $leave) {
            $isPaid = $leave->days->first()?->is_paid ?? $leave->leaveType?->is_paid ?? true;
            foreach ($this->leaves->recordedLeaveDays($leave) as $date => $fraction) {
                if ($date < $startDate || $date > $endDate) {
                    continue;
                }
                $leaveCoverage[$date] = bcadd($leaveCoverage[$date] ?? '0.00', $fraction, 2);
                if (! $isPaid) {
                    $unpaidDays = bcadd($unpaidDays, $fraction, 2);
                }
            }
        }

        $workedDays = '0.00';
        $absentDays = '0.00';
        $overtimeMinutes = 0;
        $doubleTimeMinutes = 0;
        $holidayOvertimeMinutes = [];

        foreach ($records as $record) {
            $coverage = $leaveCoverage[$record->attendance_date->toDateString()] ?? '0.00';
            $remaining = bcsub('1.00', $coverage, 2);
            $worked = match ($record->holidayRate !== null ? AttendanceStatus::Holiday : $record->status) {
                AttendanceStatus::Present, AttendanceStatus::Late => '1.00',
                AttendanceStatus::HalfDay => '0.50',
                default => '0.00',
            };
            if (bccomp($remaining, '0.00', 2) > 0) {
                $workedDays = bcadd($workedDays, bccomp($worked, $remaining, 2) <= 0 ? $worked : $remaining, 2);
                if ($record->holidayRate === null && in_array($record->status, [AttendanceStatus::HalfDay, AttendanceStatus::Absent], true)) {
                    $uncoveredAbsence = bcsub($remaining, $worked, 2);
                    if (bccomp($uncoveredAbsence, '0.00', 2) > 0) {
                        $absentDays = bcadd($absentDays, $uncoveredAbsence, 2);
                    }
                }
            }

            $overtimeMinutes += (int) $record->overtime_minutes;
            $premiumMinutes = (int) $record->double_time_minutes;
            if ($premiumMinutes > 0) {
                $multiplier = $record->holidayRate?->multiplier ?? '2.00';
                $holidayOvertimeMinutes[$multiplier] = ($holidayOvertimeMinutes[$multiplier] ?? 0) + $premiumMinutes;
                $doubleTimeMinutes += $premiumMinutes;
            }
        }

        $overtimeHours = bcdiv((string) $overtimeMinutes, '60', 2);
        $doubleTimeHours = bcdiv((string) $doubleTimeMinutes, '60', 2);
        ksort($holidayOvertimeMinutes, SORT_NUMERIC);

        return [
            'worked_days' => $workedDays,
            'absent_days' => $absentDays,
            'unpaid_leave_days' => $unpaidDays,
            'overtime_minutes' => $overtimeMinutes,
            'overtime_hours' => $overtimeHours,
            'double_time_hours' => $doubleTimeHours,
            'holiday_overtime_minutes_by_multiplier' => $holidayOvertimeMinutes,
        ];
    }
}
