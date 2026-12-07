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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Enums\CredentialStatus;
use Modules\Hr\Enums\CredentialType;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeAttendanceCredential;

final class HrAttendanceCredentialController
{
    public function index(TenantScopedRequest $request, int $employee): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 25)));

        $credentials = $this->employee($request, $employee)->attendanceCredentials()
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($credentials);
    }

    public function store(TenantScopedRequest $request, int $employee): JsonResponse
    {
        $validated = $request->validate([
            'credential_type' => ['required', 'string', Rule::enum(CredentialType::class)],
            'credential_value' => ['required', 'string', 'max:128'],
            'label' => ['nullable', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $credential = DB::transaction(function () use ($request, $employee, $validated): HrEmployeeAttendanceCredential {
            $emp = $this->employee($request, $employee, lock: true);
            $value = trim($validated['credential_value']);
            $type = CredentialType::from($validated['credential_type']);
            if ($value === '' || HrEmployeeAttendanceCredential::query()
                ->where('credential_type', $type)->where('credential_value', $value)->exists()) {
                throw ValidationException::withMessages(['credential_value' => 'Enter a nonempty value that has never been assigned to this credential type.']);
            }

            return $emp->attendanceCredentials()->create([
                'tenant_id' => $emp->tenant_id,
                'organization_unit_id' => $emp->organization_unit_id,
                'credential_type' => $type,
                'credential_value' => $value,
                'label' => $validated['label'] ?? null,
                'status' => CredentialStatus::Active,
                'issued_at' => CarbonImmutable::now(),
                'expires_at' => $validated['expires_at'] ?? null,
            ]);
        }, attempts: 3);

        return response()->json(['data' => $credential], 201);
    }

    public function updateStatus(TenantScopedRequest $request, int $employee, int $credential): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::enum(CredentialStatus::class)],
            'revocation_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];
        $newStatus = CredentialStatus::from($validated['status']);

        $updated = DB::transaction(function () use ($request, $employee, $credential, $expectedVersion, $newStatus, $validated): ?HrEmployeeAttendanceCredential {
            $cred = $this->employee($request, $employee, lock: true)->attendanceCredentials()->lockForUpdate()->findOrFail($credential);

            if ($cred->row_version !== $expectedVersion) {
                return null;
            }
            if ($cred->status === $newStatus) {
                return $cred;
            }
            if ($cred->status === CredentialStatus::Revoked) {
                throw ValidationException::withMessages(['status' => 'A revoked credential cannot be reactivated. Issue a replacement credential.']);
            }

            $updates = [
                'status' => $newStatus,
                'row_version' => ((int) $cred->row_version) + 1,
            ];

            if (in_array($newStatus, [CredentialStatus::Revoked, CredentialStatus::Lost], true)) {
                $updates['revoked_at'] = CarbonImmutable::now();
                $updates['revocation_reason'] = $validated['revocation_reason'] ?? null;
            } else {
                $updates['revoked_at'] = null;
                $updates['revocation_reason'] = null;
            }

            $cred->update($updates);

            return $cred->refresh();
        }, attempts: 3);

        if ($updated === null) {
            return response()->json(['message' => 'Credential was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroy(TenantScopedRequest $request, int $employee, int $credential): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $deleted = DB::transaction(function () use ($request, $employee, $credential, $expectedVersion): bool {
            $emp = $this->employee($request, $employee, lock: true);
            $cred = $emp->attendanceCredentials()->lockForUpdate()->findOrFail($credential);

            if ($cred->row_version !== $expectedVersion) {
                return false;
            }
            if ($emp->attendancePunches()->where('credential_id', $credential)->exists()) {
                throw ValidationException::withMessages(['credential' => 'Revoke this credential to retain its attendance history.']);
            }

            $cred->delete();

            return true;
        }, attempts: 3);

        if (! $deleted) {
            return response()->json(['message' => 'Credential was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(null, 204);
    }

    private function employee(TenantScopedRequest $request, int $employee, bool $lock = false): HrEmployee
    {
        return HrEmployee::query()->forTenant($request->tenantId(), $request->organizationUnitId())
            ->when($lock, static fn ($query) => $query->lockForUpdate())->findOrFail($employee);
    }
}
