<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricDeviceStatus;
use Modules\Hr\Enums\CaptureMethod;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\PunchSource;
use Modules\Hr\Enums\RawPunchSyncStatus;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Hr\Models\HrBiometricDeviceUser;
use Modules\Hr\Models\HrBiometricRawPunch;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\AttendanceCalculationEngine;

final class BiometricLogIngestionService
{
    public function __construct(
        private readonly AttendanceCalculationEngine $attendanceEngine,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    /**
     * Ingest a batch of raw punches from a biometric device with deduplication and attendance generation.
     *
     * @param  list<RawBiometricPunchData>  $punches
     * @return array{total: int, processed: int, duplicates: int, unmapped: int, failed: int}
     */
    public function ingest(HrBiometricDevice $device, array $punches): array
    {
        $stats = ['total' => count($punches), 'processed' => 0, 'duplicates' => 0, 'unmapped' => 0, 'failed' => 0];
        $timezone = $this->timezones->resolve((int) $device->tenant_id, $device->organization_unit_id);
        usort($punches, static fn (RawBiometricPunchData $left, RawBiometricPunchData $right): int => CarbonImmutable::parse($left->punchTime, $timezone) <=> CarbonImmutable::parse($right->punchTime, $timezone));

        foreach ($punches as $data) {
            $outcome = DB::transaction(function () use ($device, $data, $timezone): string {
                $currentDevice = HrBiometricDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
                if (! $currentDevice->is_enabled) {
                    return 'failed';
                }

                $fingerprint = $data->generateFingerprint((int) $currentDevice->tenant_id, (int) $currentDevice->getKey());
                $punchTime = CarbonImmutable::parse($data->punchTime, $timezone)->setTimezone(date_default_timezone_get());
                if ($currentDevice->rawPunches()->where('idempotency_hash', $fingerprint)->exists()
                    || $currentDevice->rawPunches()->where('biometric_user_id', $data->biometricUserId)
                        ->where('punch_time', $punchTime)
                        ->where('punch_state', $data->punchState)
                        ->exists()) {
                    return 'duplicates';
                }

                $raw = $currentDevice->rawPunches()->create([
                    'tenant_id' => $currentDevice->tenant_id,
                    'biometric_user_id' => $data->biometricUserId,
                    'punch_time' => $punchTime,
                    'received_at' => now(),
                    'punch_state' => $data->punchState,
                    'verify_method' => $data->verifyMethod,
                    'idempotency_hash' => $fingerprint,
                    'sync_status' => RawPunchSyncStatus::Pending,
                    'raw_payload' => $data->rawPayload,
                ]);

                return $this->processRawPunch($currentDevice, $raw, $data);
            }, attempts: 3);
            $stats[$outcome]++;
        }

        HrBiometricDevice::query()->whereKey($device->getKey())->where('is_enabled', true)
            ->update(['last_sync_at' => now(), 'status' => BiometricDeviceStatus::Active]);

        return $stats;
    }

    public function reprocess(HrBiometricDevice $device, ?string $biometricUserId = null): int
    {
        $rawIds = $device->rawPunches()
            ->whereIn('sync_status', [RawPunchSyncStatus::UnmappedUser, RawPunchSyncStatus::Failed])
            ->when($biometricUserId !== null, static fn ($query) => $query->where('biometric_user_id', $biometricUserId))
            ->orderBy('punch_time')->orderBy('id')->pluck('id');

        $processed = 0;
        foreach ($rawIds as $rawId) {
            $outcome = DB::transaction(function () use ($device, $rawId): ?string {
                $currentDevice = HrBiometricDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
                $raw = $currentDevice->rawPunches()->findOrFail($rawId);
                if ($raw->sync_status === RawPunchSyncStatus::Processed) {
                    return null;
                }

                $payload = json_decode($raw->raw_payload ?? '', associative: true);
                $cardNumber = $payload['card_number'] ?? $payload['cardNo'] ?? $payload['CardNo'] ?? null;
                $data = new RawBiometricPunchData(
                    biometricUserId: $raw->biometric_user_id,
                    punchTime: $raw->punch_time->toIso8601String(),
                    punchState: $raw->punch_state,
                    verifyMethod: $raw->verify_method,
                    cardNumber: is_scalar($cardNumber) ? (string) $cardNumber : null,
                    rawPayload: $raw->raw_payload,
                );

                return $this->processRawPunch($currentDevice, $raw, $data);
            }, attempts: 3);

            if ($outcome === 'processed') {
                $processed++;
            }
        }

        return $processed;
    }

    private function processRawPunch(HrBiometricDevice $device, HrBiometricRawPunch $raw, RawBiometricPunchData $data): string
    {
        $employee = $this->resolveEmployee($device, $data);
        if ($employee === null) {
            $raw->update([
                'sync_status' => RawPunchSyncStatus::UnmappedUser,
                'error_message' => 'The device user has no active employee mapping.',
                'row_version' => $raw->row_version + 1,
            ]);

            return 'unmapped';
        }

        $employee = HrEmployee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
        $time = $raw->punch_time->toIso8601String();
        try {
            $punch = $this->attendanceEngine->recordPunch((int) $device->tenant_id, new PunchData(
                employeeId: (int) $employee->getKey(),
                punchType: $data->punchState->toPunchType() ?? $this->attendanceEngine->inferPunchType($employee, $time),
                punchTime: $time,
                punchSource: PunchSource::BiometricDevice,
                captureMethod: CaptureMethod::Biometric,
                deviceId: $device->device_code,
                notes: "Biometric stamp from [{$device->name}] via [{$device->protocol->value}]",
                organizationUnitId: $employee->organization_unit_id ?? $device->organization_unit_id,
                idempotencyHash: $raw->idempotency_hash,
            ));
        } catch (InvalidArgumentException $exception) {
            $raw->update([
                'employee_id' => $employee->getKey(),
                'sync_status' => RawPunchSyncStatus::Failed,
                'error_message' => mb_substr($exception->getMessage(), 0, 250),
                'row_version' => $raw->row_version + 1,
            ]);

            return 'failed';
        }

        $status = $punch->is_ignored ? RawPunchSyncStatus::Duplicate : RawPunchSyncStatus::Processed;
        $raw->update([
            'employee_id' => $employee->getKey(),
            'attendance_punch_id' => $punch->getKey(),
            'sync_status' => $status,
            'error_message' => null,
            'row_version' => $raw->row_version + 1,
        ]);
        if ($status === RawPunchSyncStatus::Duplicate) {
            return 'duplicates';
        }

        $device->increment('total_punches_synced');

        return 'processed';
    }

    /**
     * Resolve employee mapping for a given biometric punch.
     */
    public function resolveEmployee(HrBiometricDevice $device, RawBiometricPunchData $punchData): ?HrEmployee
    {
        $tenantId = (int) $device->tenant_id;
        $deviceId = (int) $device->id;
        $biometricPin = $punchData->biometricUserId;

        // 1. Direct device mapping
        $mapping = $device->deviceUsers()
            ->where('biometric_user_id', $biometricPin)
            ->first();

        if ($mapping !== null) {
            return $mapping->is_active ? $this->eligibleEmployees($device)->find($mapping->employee_id) : null;
        }

        // 2. Card Number mapping
        if (! empty($punchData->cardNumber)) {
            $cardEmployees = $device->deviceUsers()
                ->where('card_number', $punchData->cardNumber)
                ->where('is_active', true)
                ->distinct()->limit(2)->pluck('employee_id');

            if ($cardEmployees->isNotEmpty()) {
                return $cardEmployees->count() === 1 ? $this->eligibleEmployees($device)->find($cardEmployees->first()) : null;
            }
        }

        // 3. Auto-mapping by employee number if enabled on device
        if ($device->auto_map_users) {
            // Check exact employee_number or numeric match (e.g. 101 or EMP-0101)
            $matches = $this->eligibleEmployees($device)
                ->where(function ($query) use ($biometricPin): void {
                    $query->where('employee_number', $biometricPin)
                        ->orWhere('employee_number', 'EMP-'.str_pad($biometricPin, 4, '0', STR_PAD_LEFT))
                        ->orWhere('employee_number', 'EMP-'.$biometricPin);
                })
                ->limit(2)->get();

            if ($matches->count() === 1) {
                $matchedEmp = $matches->first();
                // Auto-create device mapping for future efficiency
                HrBiometricDeviceUser::create([
                    'tenant_id' => $tenantId,
                    'device_id' => $deviceId,
                    'biometric_user_id' => $biometricPin,
                    'card_number' => $punchData->cardNumber,
                    'employee_id' => $matchedEmp->id,
                    'is_active' => true,
                    'sync_status' => 'auto_mapped',
                ]);

                return $matchedEmp;
            }
        }

        return null;
    }

    private function eligibleEmployees(HrBiometricDevice $device): Builder
    {
        return HrEmployee::query()->forTenant((int) $device->tenant_id, $device->organization_unit_id)
            ->whereIn('status', [EmployeeStatus::Active, EmployeeStatus::OnLeave]);
    }
}
