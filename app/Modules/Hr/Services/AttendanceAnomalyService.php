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
use Modules\Hr\DTOs\AttendanceRegularizationData;
use Modules\Hr\Enums\AnomalyType;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\RegularizationType;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AttendanceAnomalyService
{
    public function __construct(
        private readonly AttendanceCalculationEngine $calculationEngine,
        private readonly AttendanceRegularizationService $regularizationService,
        private readonly TimezoneResolverInterface $timezones,
        private readonly ShiftRosterService $roster,
        private readonly AttendancePeriodService $periods,
    ) {}

    /**
     * Scan attendance records for a date and detect anomalies (missing in/out, unpaired breaks, excessive hours).
     *
     * @return array{total_scanned: int, anomalies_detected: int, records: list<HrAttendanceRecord>}
     */
    public function scanAnomalies(int $tenantId, ?string $date = null, ?int $employeeId = null, ?int $organizationUnitId = null): array
    {
        $today = $this->timezones->today($tenantId, $organizationUnitId);
        $targetDate = $date ?? $today->subDay()->toDateString();
        if ($targetDate < $today->toDateString()) {
            $this->recordMissingAttendance($tenantId, $targetDate, $employeeId, $organizationUnitId);
        }

        $query = HrAttendanceRecord::query()
            ->forTenant($tenantId, $organizationUnitId)
            ->whereDate('attendance_date', $targetDate)
            ->where('is_regularized', false)
            ->where('lock_status', '!=', AttendanceLockStatus::Finalized);

        if ($employeeId !== null) {
            $query->where('employee_id', $employeeId);
        }

        $records = $query->get();
        $anomalies = [];

        foreach ($records as $record) {
            $empId = (int) $record->employee_id;
            $recalculated = $this->calculationEngine->recalculateDailyRecord($tenantId, $empId, $targetDate, scanAnomalies: true);
            if ($recalculated !== null && $recalculated->lock_status !== AttendanceLockStatus::Finalized && $recalculated->requires_regularization) {
                $anomalies[] = $recalculated;
            }
        }

        return [
            'total_scanned' => $records->count(),
            'anomalies_detected' => count($anomalies),
            'records' => $anomalies,
        ];
    }

    private function recordMissingAttendance(int $tenantId, string $date, ?int $employeeId, ?int $organizationUnitId): void
    {
        HrEmployee::query()->forTenant($tenantId, $organizationUnitId)
            ->whereIn('status', [EmployeeStatus::Active, EmployeeStatus::OnLeave])
            ->when($employeeId !== null, static fn ($query) => $query->whereKey($employeeId))
            ->where(static fn ($dates) => $dates->whereNull('joined_date')->orWhereDate('joined_date', '<=', $date))
            ->where(static fn ($dates) => $dates->whereNull('resigned_date')->orWhereDate('resigned_date', '>=', $date))
            ->whereDoesntHave('attendanceRecords', static fn ($records) => $records->whereDate('attendance_date', $date))
            ->select('id')->chunkById(100, function ($employees) use ($tenantId, $date): void {
                $employeeIds = $employees->modelKeys();
                $roster = $this->roster->resolveRosterBatch($tenantId, $employeeIds, $date, $date);

                foreach ($employeeIds as $id) {
                    if (($roster[$id][$date] ?? null)?->isWorkingDay === true) {
                        $this->calculationEngine->recalculateDailyRecord($tenantId, $id, $date, scanAnomalies: true);
                    }
                }
            });
    }

    /**
     * Admin quick-resolve an anomalous or missing punch attendance record.
     */
    public function quickResolveAnomaly(
        HrAttendanceRecord $record,
        int $resolvedByUserId,
        ?string $inTime,
        ?string $outTime,
        string $resolutionReason,
        ?int $expectedVersion = null,
    ): HrAttendanceRecord {
        return DB::transaction(function () use ($record, $resolvedByUserId, $inTime, $outTime, $resolutionReason, $expectedVersion): HrAttendanceRecord {
            $this->periods->lockForAttendanceWrite((int) $record->tenant_id);
            $record->employee()->lockForUpdate()->firstOrFail();
            $current = HrAttendanceRecord::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && $current->row_version !== $expectedVersion) {
                throw new ConflictHttpException('Attendance record was changed by someone else. Reload before resolving.');
            }

            return $this->applyQuickResolution($current, $resolvedByUserId, $inTime, $outTime, $resolutionReason);
        }, attempts: 3);
    }

    private function applyQuickResolution(HrAttendanceRecord $record, int $resolvedByUserId, ?string $inTime, ?string $outTime, string $resolutionReason): HrAttendanceRecord
    {
        if ($record->lock_status === AttendanceLockStatus::Finalized) {
            throw new InvalidArgumentException('Cannot resolve a finalized attendance record.');
        }
        if ($inTime === null && $outTime === null) {
            throw new InvalidArgumentException('Enter at least one corrected punch time.');
        }

        $tenantId = (int) $record->tenant_id;
        $employeeId = (int) $record->employee_id;
        $attendanceDate = CarbonImmutable::parse($record->attendance_date)->toDateString();

        $regType = RegularizationType::IncorrectTime;
        if ($record->anomaly_type === AnomalyType::MissingOut) {
            $regType = RegularizationType::MissingOut;
        } elseif ($record->anomaly_type === AnomalyType::MissingIn) {
            $regType = RegularizationType::MissingIn;
        }

        // 1. Submit regularization
        $regularization = $this->regularizationService->requestRegularization(
            $tenantId,
            new AttendanceRegularizationData(
                employeeId: $employeeId,
                attendanceDate: $attendanceDate,
                regularizationType: $regType,
                reasonCode: 'admin_resolution',
                employeeNotes: $resolutionReason,
                proposedClockIn: $inTime,
                proposedClockOut: $outTime,
                attendanceRecordId: (int) $record->id,
            ),
        );

        // 2. Action and approve directly
        $this->regularizationService->actionRegularization(
            $regularization,
            $resolvedByUserId,
            true,
            "Quick-resolved by admin: {$resolutionReason}",
        );

        $record->refresh();
        if ($record->requires_regularization) {
            throw new InvalidArgumentException('The corrected punches do not resolve the attendance anomaly.');
        }

        return $record;
    }
}
