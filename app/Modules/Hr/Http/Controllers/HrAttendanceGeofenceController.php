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

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Models\HrAttendanceGeofence;
use Modules\Hr\Models\HrAttendanceKiosk;

final class HrAttendanceGeofenceController
{
    public function indexGeofences(TenantScopedRequest $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 25)));

        $geofences = HrAttendanceGeofence::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->orderBy('name')->orderBy('id')
            ->paginate($perPage);

        return response()->json($geofences);
    }

    public function storeGeofence(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:32'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_meters' => ['required', 'integer', 'min:10', 'max:50000'],
            'ip_whitelist' => ['bail', 'nullable', 'string', 'max:10000', $this->validateAllowlist(...)],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $geofence = HrAttendanceGeofence::create([
            'tenant_id' => $request->tenantId(),
            'organization_unit_id' => $request->organizationUnitId(),
            'name' => $validated['name'],
            'code' => strtoupper($validated['code']),
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'radius_meters' => $validated['radius_meters'],
            'ip_whitelist' => $validated['ip_whitelist'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'notes' => $validated['notes'] ?? null,
        ]);

        return response()->json(['data' => $geofence], 201);
    }

    public function updateGeofence(TenantScopedRequest $request, int $geofence): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:32'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_meters' => ['required', 'integer', 'min:10', 'max:50000'],
            'ip_whitelist' => ['bail', 'nullable', 'string', 'max:10000', $this->validateAllowlist(...)],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $updated = DB::transaction(function () use ($request, $geofence, $validated, $expectedVersion): ?HrAttendanceGeofence {
            $model = HrAttendanceGeofence::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->where('id', $geofence)
                ->lockForUpdate()
                ->firstOrFail();

            if ($model->row_version !== $expectedVersion) {
                return null;
            }

            $model->update([
                'row_version' => ((int) $model->row_version) + 1,
                'name' => $validated['name'],
                'code' => strtoupper($validated['code']),
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'radius_meters' => $validated['radius_meters'],
                'ip_whitelist' => $request->has('ip_whitelist') ? $validated['ip_whitelist'] : $model->ip_whitelist,
                'is_active' => ($request->has('is_active') && $validated['is_active'] !== null)
                    ? (bool) $validated['is_active']
                    : $model->is_active,
                'notes' => $request->has('notes') ? $validated['notes'] : $model->notes,
            ]);

            return $model->refresh();
        });

        if ($updated === null) {
            return response()->json(['message' => 'Geofence was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroyGeofence(TenantScopedRequest $request, int $geofence): JsonResponse
    {
        $version = (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1']])['expected_version'];
        $deleted = DB::transaction(function () use ($request, $geofence, $version): bool {
            $model = HrAttendanceGeofence::query()->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()->findOrFail($geofence);
            if ($model->row_version !== $version) {
                return false;
            }
            if ($model->kiosks()->exists()) {
                throw ValidationException::withMessages(['geofence' => 'Remove the geofence from its kiosks before deleting it.']);
            }
            $model->delete();

            return true;
        }, attempts: 3);
        if (! $deleted) {
            return response()->json(['message' => 'Geofence was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(null, 204);
    }

    public function indexKiosks(TenantScopedRequest $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 25)));

        $kiosks = HrAttendanceKiosk::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->with(['geofence'])
            ->orderBy('name')->orderBy('id')
            ->paginate($perPage);

        return response()->json($kiosks);
    }

    public function storeKiosk(TenantScopedRequest $request): JsonResponse
    {
        $tenantId = $request->tenantId();
        $validated = $request->validate([
            'kiosk_code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'secret_key' => ['nullable', 'string', 'max:64'],
            'rotation_seconds' => ['nullable', 'integer', 'min:10', 'max:300'],
            'geofence_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $kiosk = DB::transaction(function () use ($tenantId, $request, $validated): HrAttendanceKiosk {
            $org = $request->organizationUnitId();
            $fence = isset($validated['geofence_id']) ? (int) $validated['geofence_id'] : null;
            $this->assertKioskGeofence($tenantId, $org, $fence);

            return HrAttendanceKiosk::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $org,
                'kiosk_code' => strtoupper($validated['kiosk_code']),
                'name' => $validated['name'],
                'secret_key' => $validated['secret_key'] ?? bin2hex(random_bytes(16)),
                'rotation_seconds' => $validated['rotation_seconds'] ?? 20,
                'geofence_id' => $fence,
                'is_active' => $validated['is_active'] ?? true,
            ]);
        }, attempts: 3);

        return response()->json(['data' => $kiosk], 201);
    }

    public function updateKiosk(TenantScopedRequest $request, int $kiosk): JsonResponse
    {
        $tenantId = $request->tenantId();
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'kiosk_code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'secret_key' => ['nullable', 'string', 'max:64'],
            'rotation_seconds' => ['nullable', 'integer', 'min:10', 'max:300'],
            'geofence_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $updated = DB::transaction(function () use ($request, $tenantId, $kiosk, $validated, $expectedVersion): ?HrAttendanceKiosk {
            $model = HrAttendanceKiosk::query()
                ->forTenant($tenantId, $request->organizationUnitId())
                ->where('id', $kiosk)
                ->lockForUpdate()
                ->firstOrFail();

            if ($model->row_version !== $expectedVersion) {
                return null;
            }
            $geofence = $model->geofence_id;
            if (array_key_exists('geofence_id', $validated)) {
                $geofence = isset($validated['geofence_id']) ? (int) $validated['geofence_id'] : null;
                $this->assertKioskGeofence($tenantId, $model->organization_unit_id, $geofence);
            }

            $model->update([
                'row_version' => ((int) $model->row_version) + 1,
                'kiosk_code' => strtoupper($validated['kiosk_code']),
                'name' => $validated['name'],
                'secret_key' => ($request->has('secret_key') && $validated['secret_key'] !== null)
                    ? $validated['secret_key']
                    : $model->secret_key,
                'rotation_seconds' => ($request->has('rotation_seconds') && $validated['rotation_seconds'] !== null)
                    ? $validated['rotation_seconds']
                    : $model->rotation_seconds,
                'geofence_id' => $geofence,
                'is_active' => ($request->has('is_active') && $validated['is_active'] !== null)
                    ? (bool) $validated['is_active']
                    : $model->is_active,
            ]);

            return $model->refresh();
        }, attempts: 3);

        if ($updated === null) {
            return response()->json(['message' => 'Kiosk was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroyKiosk(TenantScopedRequest $request, int $kiosk): JsonResponse
    {
        $version = (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1']])['expected_version'];
        $deleted = DB::transaction(function () use ($request, $kiosk, $version): bool {
            $model = HrAttendanceKiosk::query()->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()->findOrFail($kiosk);
            if ($model->row_version !== $version) {
                return false;
            }
            $model->delete();

            return true;
        }, attempts: 3);
        if (! $deleted) {
            return response()->json(['message' => 'Kiosk was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(null, 204);
    }

    private function assertKioskGeofence(int $tenant, ?int $workspace, ?int $geofence): void
    {
        if ($geofence !== null && HrAttendanceGeofence::query()->forTenant($tenant, $workspace)
            ->when($workspace === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->whereKey($geofence)->lockForUpdate()->first() === null) {
            throw ValidationException::withMessages(['geofence_id' => 'Select a geofence in the kiosk’s workspace.']);
        }
    }

    private function validateAllowlist(string $attribute, string $value, Closure $fail): void
    {
        foreach (array_filter(array_map('trim', explode(',', $value)), static fn (string $entry): bool => $entry !== '') as $entry) {
            [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
            $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            if ((! $isV4 && ! $isV6) || ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix > ($isV4 ? 32 : 128)))) {
                $fail('Enter comma-separated IP addresses or CIDR ranges.');

                return;
            }
        }
    }
}
