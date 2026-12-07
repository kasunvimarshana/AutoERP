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

use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;
use Modules\Hr\Enums\CaptureMethod;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Models\HrAttendanceKiosk;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\Capture\AttendanceCaptureService;
use Modules\Hr\Services\Capture\BatchAttendanceImportService;
use Modules\Hr\Services\Capture\DynamicQrSecurityService;
use Modules\Hr\Services\HrAuthorizationService;

final class HrAttendanceCaptureController
{
    public function __construct(
        private readonly AttendanceCaptureService $captureService,
        private readonly BatchAttendanceImportService $importService,
        private readonly DynamicQrSecurityService $qrSecurityService,
        private readonly PermissionCheckerInterface $permissions,
    ) {}

    public function capture(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'capture_method' => ['required', 'string', Rule::enum(CaptureMethod::class)],
            'payload' => ['required', 'array:employee_id,punch_type,punch_time,notes,device_id,device_uuid,latitude,longitude,accuracy_meters,photo_path,geofence_id,card_uid,tag_uid,barcode,credential_value,qr_token,biometric_device_id,device_code,biometric_user_id,punch_state,verify_method'],
            'payload.employee_id' => ['nullable', 'integer', 'min:1'],
            'payload.punch_type' => ['nullable', 'string', Rule::enum(PunchType::class)],
            'payload.punch_time' => ['nullable', 'date'],
            'payload.notes' => ['nullable', 'string', 'max:255'],
            'payload.device_id' => ['nullable', 'string', 'max:64'],
            'payload.device_uuid' => ['nullable', 'string', 'max:128'],
            'payload.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'payload.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'payload.accuracy_meters' => ['nullable', 'integer', 'between:0,4294967295'],
            'payload.photo_path' => ['nullable', 'string', 'max:255'],
            'payload.geofence_id' => ['nullable', 'integer', 'min:1'],
            'payload.card_uid' => ['nullable', 'string', 'max:128'],
            'payload.tag_uid' => ['nullable', 'string', 'max:128'],
            'payload.barcode' => ['nullable', 'string', 'max:128'],
            'payload.credential_value' => ['nullable', 'string', 'max:128'],
            'payload.qr_token' => ['nullable', 'string', 'max:512'],
            'payload.biometric_device_id' => ['nullable', 'integer', 'min:1'],
            'payload.device_code' => ['nullable', 'string', 'max:64'],
            'payload.biometric_user_id' => ['nullable', 'string', 'max:64'],
            'payload.punch_state' => ['nullable', 'string', Rule::enum(BiometricPunchState::class)],
            'payload.verify_method' => ['nullable', 'string', Rule::enum(BiometricVerifyMethod::class)],
        ]);

        $method = CaptureMethod::from($validated['capture_method']);
        $payload = $validated['payload'];
        $canManage = $this->canManageAttendance($request);
        if ($method === CaptureMethod::Biometric) {
            abort_unless($this->permissions->allows((int) $request->userId(), $request->tenantId(), HrAuthorizationService::SYNC_BIOMETRIC_DEVICES), 403);
        } elseif (! $canManage) {
            abort_if(isset($payload['punch_time']) || in_array($method, [CaptureMethod::ManualAdmin, CaptureMethod::FileUpload], true), 403, 'Only attendance managers can enter historical punches.');
        }
        if (isset($payload['employee_id'])) {
            if ($forbidden = $this->authorizeEmployeeCapture($request, (int) $payload['employee_id'])) {
                return $forbidden;
            }
        }

        return $this->captureWithContext($request, $method, $payload);
    }

    public function webPunch(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($forbidden = $this->authorizeEmployeeCapture($request, (int) $validated['employee_id'])) {
            return $forbidden;
        }

        $punch = $this->captureService->recordWebPunch(
            tenantId: $request->tenantId(),
            employeeId: (int) $validated['employee_id'],
            punchType: PunchType::from($validated['punch_type']),
            ipAddress: $request->ip(),
            notes: $validated['notes'] ?? null,
        );

        return response()->json(['data' => $punch], 201);
    }

    public function mobilePunch(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_meters' => ['nullable', 'integer', 'between:0,4294967295'],
            'device_uuid' => ['nullable', 'string', 'max:128'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'geofence_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($forbidden = $this->authorizeEmployeeCapture($request, (int) $validated['employee_id'])) {
            return $forbidden;
        }

        $punch = $this->captureService->recordMobilePunch(
            tenantId: $request->tenantId(),
            employeeId: (int) $validated['employee_id'],
            punchType: PunchType::from($validated['punch_type']),
            latitude: (float) $validated['latitude'],
            longitude: (float) $validated['longitude'],
            accuracyMeters: isset($validated['accuracy_meters']) ? (int) $validated['accuracy_meters'] : null,
            deviceUuid: $validated['device_uuid'] ?? null,
            photoPath: $validated['photo_path'] ?? null,
            notes: $validated['notes'] ?? null,
            ipAddress: $request->ip(),
            geofenceId: isset($validated['geofence_id']) ? (int) $validated['geofence_id'] : null,
        );

        return response()->json(['data' => $punch], 201);
    }

    public function rfidPunch(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'card_uid' => ['required', 'string', 'max:128'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'device_id' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->captureWithContext($request, CaptureMethod::RfidCard, $validated);
    }

    public function nfcPunch(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'tag_uid' => ['required', 'string', 'max:128'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'device_id' => ['nullable', 'string', 'max:64'],
            'device_uuid' => ['nullable', 'string', 'max:128'],
        ]);

        return $this->captureWithContext($request, CaptureMethod::NfcTag, $validated);
    }

    public function barcodePunch(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => ['required', 'string', 'max:128'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'device_id' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->captureWithContext($request, CaptureMethod::Barcode, $validated);
    }

    public function kioskQrToken(TenantScopedRequest $request, int $kiosk): JsonResponse
    {
        $kioskModel = HrAttendanceKiosk::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $kiosk)
            ->where('is_active', true)
            ->firstOrFail();

        $tokenData = $this->qrSecurityService->generateToken($kioskModel);

        return response()->json(['data' => $tokenData]);
    }

    public function scanKioskQr(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'qr_token' => ['required', 'string', 'max:512'],
            'punch_type' => ['required', 'string', Rule::enum(PunchType::class)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'device_uuid' => ['nullable', 'string', 'max:128'],
        ]);

        if ($forbidden = $this->authorizeEmployeeCapture($request, (int) $validated['employee_id'])) {
            return $forbidden;
        }

        return $this->captureWithContext($request, CaptureMethod::TotpQr, $validated);
    }

    public function previewImport(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required_without:csv_content', 'nullable', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
            'csv_content' => ['required_without:file', 'nullable', 'string', 'max:5242880'],
        ]);

        $filePath = null;
        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->getRealPath() ?: null;
            $csvContent = $filePath !== null ? (string) file_get_contents($filePath) : '';
        } else {
            $csvContent = (string) ($validated['csv_content'] ?? '');
        }

        $preview = $this->importService->preview($request->tenantId(), $csvContent, $filePath, $request->organizationUnitId());

        return response()->json(['data' => $preview]);
    }

    public function commitImport(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'file_name' => ['required_without:file', 'nullable', 'string', 'max:255'],
            'file' => ['required_without:csv_content', 'nullable', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
            'csv_content' => ['required_without:file', 'nullable', 'string', 'max:5242880'],
        ]);

        $filePath = null;
        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $filePath = $uploaded->getRealPath() ?: null;
            $fileName = (string) ($validated['file_name'] ?? $uploaded->getClientOriginalName());
            $csvContent = $filePath !== null ? (string) file_get_contents($filePath) : '';
        } else {
            $fileName = (string) $validated['file_name'];
            $csvContent = (string) ($validated['csv_content'] ?? '');
        }

        $result = $this->importService->commit(
            tenantId: $request->tenantId(),
            userId: (int) $request->userId(),
            fileName: $fileName,
            csvContent: $csvContent,
            filePath: $filePath,
            organizationUnitId: $request->organizationUnitId(),
        );

        return response()->json(['data' => $result], 201);
    }

    private function authorizeEmployeeCapture(TenantScopedRequest $request, int $employeeId): ?JsonResponse
    {
        $tenantId = $request->tenantId();
        $currentUserId = (int) $request->currentUserId();

        $employee = HrEmployee::query()->forTenant($tenantId, $request->organizationUnitId())->findOrFail($employeeId);
        if (! $this->canManageAttendance($request) && $employee->user_id !== $currentUserId) {
            return response()->json([
                'message' => 'You can only record attendance punches for your own employee profile.',
            ], 403);
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function captureWithContext(TenantScopedRequest $request, CaptureMethod $method, array $payload): JsonResponse
    {
        $payload['ip_address'] = $request->ip();
        $payload['organization_unit_id'] = $request->organizationUnitId();
        $payload['credential_user_id'] = $this->canManageAttendance($request) ? null : $request->userId();

        return response()->json(['data' => $this->captureService->capture($request->tenantId(), $method, $payload)], 201);
    }

    private function canManageAttendance(TenantScopedRequest $request): bool
    {
        return $this->permissions->allows((int) $request->userId(), $request->tenantId(), HrAuthorizationService::MANAGE_ATTENDANCE);
    }
}
