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
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Hr\DTOs\BiometricDeviceData;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\Enums\BiometricDeviceStatus;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Hr\Models\HrBiometricDeviceUser;
use Modules\Hr\Models\HrEmployee;

final class BiometricDeviceService
{
    private const MAX_SYNC_PAGES = 100;

    public function __construct(
        private readonly BiometricAdapterManager $adapterManager,
        private readonly BiometricLogIngestionService $ingestionService,
    ) {}

    public function createDevice(int $tenantId, BiometricDeviceData $data): HrBiometricDevice
    {
        return HrBiometricDevice::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'device_code' => $data->deviceCode,
            'name' => $data->name,
            'protocol' => $data->protocol,
            'ip_address' => $data->ipAddress,
            'port' => $data->port,
            'serial_number' => $data->serialNumber,
            'comm_key' => $data->commKey,
            'auth_token' => $data->authToken,
            'status' => $data->status,
            'is_enabled' => $data->isEnabled,
            'auto_map_users' => $data->autoMapUsers,
            'settings' => $data->settings ?? [],
            'row_version' => 1,
        ]);
    }

    public function updateDevice(HrBiometricDevice $device, BiometricDeviceData $data, int $expectedVersion): HrBiometricDevice
    {
        return DB::transaction(function () use ($device, $data, $expectedVersion): HrBiometricDevice {
            $current = HrBiometricDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();

            return $this->saveDeviceChanges($current, $data, $expectedVersion);
        }, attempts: 3);
    }

    private function saveDeviceChanges(HrBiometricDevice $device, BiometricDeviceData $data, int $expectedVersion): HrBiometricDevice
    {
        if ((int) $device->row_version !== $expectedVersion) {
            throw new LogicException('Concurrency conflict: The device was modified by another session.');
        }

        $device->update([
            'device_code' => $data->deviceCode,
            'name' => $data->name,
            'protocol' => $data->protocol,
            'ip_address' => $data->ipAddress,
            'port' => $data->port,
            'serial_number' => $data->serialNumber,
            'comm_key' => $data->commKey,
            'auth_token' => $data->authToken,
            'status' => $data->status,
            'is_enabled' => $data->isEnabled,
            'auto_map_users' => $data->autoMapUsers,
            'organization_unit_id' => $data->organizationUnitId,
            'settings' => array_replace($device->settings ?? [], $data->settings ?? []),
            'row_version' => $expectedVersion + 1,
        ]);

        return $device->fresh();
    }

    public function deleteDevice(HrBiometricDevice $device, int $expectedVersion): void
    {
        DB::transaction(function () use ($device, $expectedVersion): void {
            $device = HrBiometricDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($device->row_version !== $expectedVersion) {
                throw new LogicException('Concurrency conflict: The device was modified by another session.');
            }

            if ($device->rawPunches()->exists()) {
                $device->update([
                    'status' => BiometricDeviceStatus::Inactive,
                    'is_enabled' => false,
                    'row_version' => $device->row_version + 1,
                ]);

                return;
            }

            $device->deviceUsers()->delete();
            $device->delete();
        }, attempts: 3);
    }

    public function testConnection(HrBiometricDevice $device): DeviceHealthResult
    {
        $adapter = $this->adapterManager->resolve($device);
        $result = $adapter->ping($device);

        $device->update([
            'last_ping_at' => CarbonImmutable::now(),
            'status' => $result->isReachable ? BiometricDeviceStatus::Active : BiometricDeviceStatus::Offline,
        ]);

        return $result;
    }

    public function syncDeviceLogs(HrBiometricDevice $device): DeviceLogSyncResult
    {
        if (! $device->is_enabled) {
            return DeviceLogSyncResult::failure('Device is disabled.');
        }
        if (! $device->protocol->supportsPolling()) {
            return DeviceLogSyncResult::failure('This device sends punches by push or file import.');
        }

        $adapter = $this->adapterManager->resolve($device);
        $punches = [];
        $cursor = null;
        $seenCursors = [];

        for ($page = 0; $page < self::MAX_SYNC_PAGES; $page++) {
            $result = $adapter->fetchLogs($device, $cursor);
            if (! $result->isSuccess) {
                return $this->syncFailure($device, $result);
            }
            array_push($punches, ...$result->punches);

            $cursor = $result->nextCursor;
            if ($cursor === null) {
                $this->ingestionService->ingest($device, $punches);

                return DeviceLogSyncResult::success($punches);
            }

            if (isset($seenCursors[$cursor])) {
                return $this->syncFailure($device, DeviceLogSyncResult::failure('Device log pagination stopped advancing.'));
            }
            $seenCursors[$cursor] = true;
        }

        return $this->syncFailure($device, DeviceLogSyncResult::failure('Device log search exceeded the maximum number of pages.'));
    }

    private function syncFailure(HrBiometricDevice $device, DeviceLogSyncResult $failure): DeviceLogSyncResult
    {
        HrBiometricDevice::query()->whereKey($device->getKey())->where('is_enabled', true)
            ->update(['status' => BiometricDeviceStatus::Error]);

        return $failure;
    }

    public function mapUser(
        HrBiometricDevice $device,
        string $biometricUserId,
        int $employeeId,
        ?string $cardNumber = null,
    ): HrBiometricDeviceUser {
        $tenantId = (int) $device->tenant_id;

        $employee = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $employeeId)
            ->firstOrFail();

        $mapping = HrBiometricDeviceUser::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'device_id' => $device->id,
                'biometric_user_id' => $biometricUserId,
            ],
            [
                'employee_id' => $employee->id,
                'card_number' => $cardNumber,
                'is_active' => true,
                'sync_status' => 'synced',
            ]
        );

        // Auto-reprocess unmapped punches for this user
        $this->ingestionService->reprocess($device, $biometricUserId);

        return $mapping;
    }

    public function unmapUser(HrBiometricDeviceUser $mapping): void
    {
        $mapping->delete();
    }

    /**
     * Reprocesses historical punches previously marked as UnmappedUser.
     */
    public function reprocessUnmappedPunches(HrBiometricDevice $device): int
    {
        return $this->ingestionService->reprocess($device);
    }
}
