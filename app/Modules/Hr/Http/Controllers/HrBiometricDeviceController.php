<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Biometric\Jobs\SyncBiometricDeviceJob;
use Modules\Hr\Biometric\Services\BiometricDeviceService;
use Modules\Hr\DTOs\BiometricDeviceData;
use Modules\Hr\Enums\BiometricDeviceStatus;
use Modules\Hr\Enums\BiometricProtocol;
use Modules\Hr\Enums\RawPunchSyncStatus;
use Modules\Hr\Models\HrBiometricDevice;

final class HrBiometricDeviceController
{
    public function __construct(
        private readonly BiometricDeviceService $deviceService,
    ) {}

    public function index(TenantScopedRequest $request): JsonResponse
    {
        $query = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId());

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('protocol')) {
            $query->where('protocol', (string) $request->input('protocol'));
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('device_code', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")
                    ->orWhere('serial_number', 'like', "%{$search}%");
            });
        }

        $devices = $query->orderBy('name')->orderBy('id')->paginate($request->perPage());

        return response()->json($devices);
    }

    public function store(TenantScopedRequest $request): JsonResponse
    {
        $tenantId = $request->tenantId();

        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:32', Rule::unique('hr_biometric_devices')->where('tenant_id', $tenantId)],
            'name' => ['required', 'string', 'max:100'],
            'protocol' => ['required', Rule::enum(BiometricProtocol::class)],
            'ip_address' => ['nullable', 'ip', 'max:45'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'serial_number' => ['nullable', 'string', 'max:64'],
            'comm_key' => ['nullable', 'string', 'max:64'],
            'auth_token' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', Rule::enum(BiometricDeviceStatus::class)],
            'is_enabled' => ['boolean'],
            'auto_map_users' => ['boolean'],
            'organization_unit_id' => ['nullable', 'integer'],
            'settings' => ['nullable', 'array:push_version'],
            'settings.push_version' => ['nullable', 'string', 'max:32'],
        ]);

        $data = new BiometricDeviceData(
            deviceCode: $validated['device_code'],
            name: $validated['name'],
            protocol: BiometricProtocol::from($validated['protocol']),
            ipAddress: $validated['ip_address'] ?? null,
            port: isset($validated['port']) ? (int) $validated['port'] : null,
            serialNumber: $validated['serial_number'] ?? null,
            commKey: $validated['comm_key'] ?? null,
            authToken: $validated['auth_token'] ?? null,
            status: isset($validated['status']) ? BiometricDeviceStatus::from($validated['status']) : BiometricDeviceStatus::Active,
            isEnabled: (bool) ($validated['is_enabled'] ?? true),
            autoMapUsers: (bool) ($validated['auto_map_users'] ?? true),
            organizationUnitId: isset($validated['organization_unit_id']) ? (int) $validated['organization_unit_id'] : $request->organizationUnitId(),
            settings: $validated['settings'] ?? [],
        );

        $this->validatePushIdentity($data);
        $device = $this->deviceService->createDevice($tenantId, $data);

        return response()->json(['data' => $device], 201);
    }

    public function show(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->withCount(['deviceUsers', 'rawPunches'])
            ->firstOrFail();

        return response()->json(['data' => $device]);
    }

    public function update(TenantScopedRequest $request, int $id): JsonResponse
    {
        $tenantId = $request->tenantId();

        $device = HrBiometricDevice::query()
            ->forTenant($tenantId, $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:32', Rule::unique('hr_biometric_devices')->where('tenant_id', $tenantId)->ignore($device->id)],
            'name' => ['required', 'string', 'max:100'],
            'protocol' => ['required', Rule::enum(BiometricProtocol::class)],
            'ip_address' => ['nullable', 'ip', 'max:45'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'serial_number' => ['nullable', 'string', 'max:64'],
            'comm_key' => ['nullable', 'string', 'max:64'],
            'auth_token' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', Rule::enum(BiometricDeviceStatus::class)],
            'is_enabled' => ['boolean'],
            'auto_map_users' => ['boolean'],
            'organization_unit_id' => ['nullable', 'integer'],
            'settings' => ['nullable', 'array:push_version'],
            'settings.push_version' => ['nullable', 'string', 'max:32'],
            'expected_version' => ['required', 'integer'],
        ]);

        $data = new BiometricDeviceData(
            deviceCode: $validated['device_code'],
            name: $validated['name'],
            protocol: BiometricProtocol::from($validated['protocol']),
            ipAddress: $validated['ip_address'] ?? null,
            port: isset($validated['port']) ? (int) $validated['port'] : null,
            serialNumber: $validated['serial_number'] ?? null,
            commKey: $request->has('comm_key') ? $validated['comm_key'] : $device->comm_key,
            authToken: $request->has('auth_token') ? $validated['auth_token'] : $device->auth_token,
            status: isset($validated['status']) ? BiometricDeviceStatus::from($validated['status']) : $device->status,
            isEnabled: (bool) ($validated['is_enabled'] ?? $device->is_enabled),
            autoMapUsers: (bool) ($validated['auto_map_users'] ?? $device->auto_map_users),
            organizationUnitId: $device->organization_unit_id,
            settings: $validated['settings'] ?? null,
        );

        $this->validatePushIdentity($data);
        try {
            $updated = $this->deviceService->updateDevice($device, $data, (int) $validated['expected_version']);
        } catch (LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroy(TenantScopedRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        try {
            $this->deviceService->deleteDevice($device, (int) $validated['expected_version']);
        } catch (LogicException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['message' => 'Device processed successfully.']);
    }

    public function ping(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $health = $this->deviceService->testConnection($device);

        return response()->json(['data' => $health]);
    }

    public function sync(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        if ($request->boolean('async', false)) {
            if (! $device->is_enabled || ! $device->protocol->supportsPolling()) {
                return response()->json(['message' => 'Select an enabled biometric device that supports polling.'], 422);
            }
            SyncBiometricDeviceJob::dispatch((int) $device->id, (int) $device->tenant_id)->afterCommit();

            return response()->json(['message' => 'Device synchronization queued successfully.']);
        }

        $result = $this->deviceService->syncDeviceLogs($device);

        return response()->json(['data' => [
            'isSuccess' => $result->isSuccess,
            'fetchedCount' => $result->fetchedCount,
            'errorMessage' => $result->errorMessage,
        ]]);
    }

    public function users(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $users = $device->deviceUsers()
            ->whereHas('employee', fn ($query) => $query->withTrashed()->forTenant($request->tenantId(), $request->organizationUnitId()))
            ->with(['employee:id,employee_number,first_name,last_name,display_name'])
            ->orderBy('biometric_user_id')->orderBy('id')
            ->get();

        return response()->json(['data' => $users]);
    }

    public function storeUser(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $validated = $request->validate([
            'biometric_user_id' => ['required', 'string', 'max:64'],
            'employee_id' => ['required', 'integer'],
            'card_number' => ['nullable', 'string', 'max:64'],
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $mapping = $this->deviceService->mapUser(
            $device,
            $validated['biometric_user_id'],
            (int) $validated['employee_id'],
            $validated['card_number'] ?? null,
            $request->organizationUnitId(),
            isset($validated['expected_version']) ? (int) $validated['expected_version'] : null,
        );

        return response()->json(['data' => $mapping], 201);
    }

    public function destroyUser(TenantScopedRequest $request, int $id, int $mappingId): JsonResponse
    {
        $expectedVersion = (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1']])['expected_version'];
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);
        $mapping = $device->deviceUsers()
            ->whereHas('employee', fn ($query) => $query->withTrashed()->forTenant($request->tenantId(), $request->organizationUnitId()))
            ->findOrFail($mappingId);

        $this->deviceService->unmapUser($mapping, $expectedVersion);

        return response()->json(['message' => 'Biometric user mapping deleted.']);
    }

    public function rawLogs(TenantScopedRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'sync_status' => ['nullable', Rule::enum(RawPunchSyncStatus::class)],
        ]);

        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $query = $device->rawPunches()
            ->where(fn ($scope) => $scope->whereNull('employee_id')
                ->orWhereHas('employee', fn ($employee) => $employee->withTrashed()->forTenant($request->tenantId(), $request->organizationUnitId())))
            ->with(['employee:id,employee_number,first_name,last_name,display_name', 'attendancePunch:id,punch_type,punch_time']);

        if (isset($validated['sync_status'])) {
            $query->where('sync_status', $validated['sync_status']);
        }

        if (isset($validated['date'])) {
            $start = CarbonImmutable::parse($validated['date'], $request->workspaceTimezone());
            $storageTimezone = date_default_timezone_get();
            $query->where('punch_time', '>=', $start->setTimezone($storageTimezone))
                ->where('punch_time', '<', $start->addDay()->setTimezone($storageTimezone));
        }

        $logs = $query->orderByDesc('punch_time')->orderByDesc('id')->paginate($request->perPage());

        return response()->json($logs);
    }

    public function reprocess(TenantScopedRequest $request, int $id): JsonResponse
    {
        $device = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $id)
            ->firstOrFail();

        $reprocessed = $this->deviceService->reprocessUnmappedPunches($device);

        return response()->json([
            'message' => "Reprocessed {$reprocessed} punches.",
            'count' => $reprocessed,
        ]);
    }

    public function lookup(TenantScopedRequest $request): JsonResponse
    {
        $devices = HrBiometricDevice::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('is_enabled', true)
            ->select(['id', 'device_code', 'name', 'protocol', 'status', 'ip_address'])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $devices]);
    }

    private function validatePushIdentity(BiometricDeviceData $device): void
    {
        if ($device->isEnabled && ($device->authToken === null || $device->authToken === '')
            && ($device->protocol === BiometricProtocol::GenericWebhook
                || (in_array($device->protocol, [BiometricProtocol::ZkTecoPush, BiometricProtocol::HikvisionIsapi], true) && $device->ipAddress === null))) {
            throw ValidationException::withMessages(['auth_token' => ['Configure a device token, or register the source IP for supported native devices.']]);
        }
    }
}
