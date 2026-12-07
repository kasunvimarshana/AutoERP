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
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Tenant\Models\TenantModel;

final class HrHolidayController
{
    public function indexCalendars(TenantScopedRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'calendar_year' => ['nullable', 'integer', 'between:2000,2100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = HrHolidayCalendar::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->withCount('holidays')
            ->orderByDesc('calendar_year')
            ->orderBy('name');

        if (! empty($validated['calendar_year'])) {
            $query->where('calendar_year', (int) $validated['calendar_year']);
        }

        return response()->json($query->paginate((int) ($validated['per_page'] ?? 25)));
    }

    public function storeCalendar(TenantScopedRequest $request): JsonResponse
    {
        $tenantId = $request->tenantId();
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('hr_holiday_calendars', 'code')->where('tenant_id', $tenantId)],
            'name' => ['required', 'string', 'max:100'],
            'calendar_year' => ['required', 'integer', 'between:2000,2100'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $calendar = DB::transaction(function () use ($request, $tenantId, $validated): HrHolidayCalendar {
            TenantModel::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $isDefault = (bool) ($validated['is_default'] ?? false);
            if ($isDefault) {
                $this->clearDefaultCalendars($tenantId, $request->organizationUnitId(), (int) $validated['calendar_year']);
            }

            return HrHolidayCalendar::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $request->organizationUnitId(),
                'code' => $validated['code'],
                'name' => $validated['name'],
                'calendar_year' => (int) $validated['calendar_year'],
                'is_default' => $isDefault,
                'row_version' => 1,
            ]);
        });

        return response()->json(['data' => $calendar], 201);
    }

    public function showCalendar(TenantScopedRequest $request, int $calendar): JsonResponse
    {
        $model = HrHolidayCalendar::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $calendar)
            ->with(['holidays' => fn ($q) => $q->orderBy('holiday_date')])
            ->firstOrFail();

        return response()->json(['data' => $model]);
    }

    public function updateCalendar(TenantScopedRequest $request, int $calendar): JsonResponse
    {
        $tenantId = $request->tenantId();
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('hr_holiday_calendars', 'code')->where('tenant_id', $tenantId)->ignore($calendar)],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'calendar_year' => ['sometimes', 'required', 'integer', 'between:2000,2100'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $updated = DB::transaction(function () use ($request, $tenantId, $calendar, $validated, $expectedVersion): ?HrHolidayCalendar {
            TenantModel::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $model = HrHolidayCalendar::query()
                ->forTenant($tenantId, $request->organizationUnitId())
                ->where('id', $calendar)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $model->row_version !== $expectedVersion) {
                return null;
            }

            $isDefault = $request->has('is_default') ? (bool) $validated['is_default'] : (bool) $model->is_default;
            $year = $request->has('calendar_year') ? (int) $validated['calendar_year'] : (int) $model->calendar_year;
            if ($year !== $model->calendar_year && $model->holidays()->exists()) {
                throw ValidationException::withMessages(['calendar_year' => ['Move or remove the existing holidays before changing the calendar year.']]);
            }

            if ($isDefault) {
                $this->clearDefaultCalendars($tenantId, $model->organization_unit_id, $year, (int) $model->getKey());
            }

            $model->update([
                'row_version' => $model->row_version + 1,
                'code' => $request->has('code') ? (string) $validated['code'] : $model->code,
                'name' => $request->has('name') ? (string) $validated['name'] : $model->name,
                'calendar_year' => $year,
                'is_default' => $isDefault,
            ]);

            return $model->refresh();
        });

        if ($updated === null) {
            return response()->json(['message' => 'Holiday calendar was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroyCalendar(TenantScopedRequest $request, int $calendar): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $deleted = DB::transaction(function () use ($request, $calendar, $expectedVersion): bool {
            $model = HrHolidayCalendar::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->where('id', $calendar)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $model->row_version !== $expectedVersion) {
                return false;
            }

            $model->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json(['message' => 'Holiday calendar was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(null, 204);
    }

    public function indexHolidays(TenantScopedRequest $request, int $calendar): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        HrHolidayCalendar::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('id', $calendar)
            ->firstOrFail();

        $holidays = HrHoliday::query()
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->where('calendar_id', $calendar)
            ->orderBy('holiday_date')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json($holidays);
    }

    public function storeHoliday(TenantScopedRequest $request, int $calendar): JsonResponse
    {
        $tenantId = $request->tenantId();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'is_mandatory' => ['nullable', 'boolean'],
            'is_comp_off_eligible' => ['nullable', 'boolean'],
            'overtime_multiplier' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'description' => ['nullable', 'string'],
        ]);

        $holiday = DB::transaction(function () use ($request, $calendar, $tenantId, $validated): HrHoliday {
            $model = HrHolidayCalendar::query()->forTenant($tenantId, $request->organizationUnitId())->lockForUpdate()->findOrFail($calendar);
            $this->validateHolidayDate($model, $validated['holiday_date']);

            return $model->holidays()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $model->organization_unit_id,
                'name' => $validated['name'],
                'holiday_date' => $validated['holiday_date'],
                'is_mandatory' => (bool) ($validated['is_mandatory'] ?? true),
                'is_comp_off_eligible' => (bool) ($validated['is_comp_off_eligible'] ?? true),
                'overtime_multiplier' => (string) ($validated['overtime_multiplier'] ?? '2.00'),
                'description' => $validated['description'] ?? null,
            ])->refresh();
        });

        return response()->json(['data' => $holiday], 201);
    }

    public function updateHoliday(TenantScopedRequest $request, int $holiday): JsonResponse
    {
        $tenantId = $request->tenantId();
        $existing = HrHoliday::query()
            ->forTenant($tenantId, $request->organizationUnitId())
            ->where('id', $holiday)
            ->firstOrFail();

        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'holiday_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'is_mandatory' => ['nullable', 'boolean'],
            'is_comp_off_eligible' => ['nullable', 'boolean'],
            'overtime_multiplier' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'description' => ['nullable', 'string'],
        ]);

        $normalizedDate = $validated['holiday_date'] ?? null;
        $expectedVersion = (int) $validated['expected_version'];

        $updated = DB::transaction(function () use ($request, $existing, $holiday, $validated, $expectedVersion, $normalizedDate): ?HrHoliday {
            $calendar = $existing->calendar()->lockForUpdate()->firstOrFail();
            $model = $calendar->holidays()->lockForUpdate()->findOrFail($holiday);

            if ((int) $model->row_version !== $expectedVersion) {
                return null;
            }
            if ($normalizedDate !== null) {
                $this->validateHolidayDate($calendar, $normalizedDate, $holiday);
            }

            $model->update([
                'row_version' => $model->row_version + 1,
                'name' => $request->has('name') ? (string) $validated['name'] : $model->name,
                'holiday_date' => $normalizedDate ?? $model->holiday_date->toDateString(),
                'is_mandatory' => $request->has('is_mandatory') ? (bool) $validated['is_mandatory'] : (bool) $model->is_mandatory,
                'is_comp_off_eligible' => $request->has('is_comp_off_eligible') ? (bool) $validated['is_comp_off_eligible'] : (bool) $model->is_comp_off_eligible,
                'overtime_multiplier' => $request->has('overtime_multiplier') ? (string) ($validated['overtime_multiplier'] ?? '2.00') : (string) $model->overtime_multiplier,
                'description' => $request->has('description') ? ($validated['description'] ?? null) : $model->description,
            ]);

            return $model->refresh();
        });

        if ($updated === null) {
            return response()->json(['message' => 'Holiday was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    public function destroyHoliday(TenantScopedRequest $request, int $holiday): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $deleted = DB::transaction(function () use ($request, $holiday, $expectedVersion): bool {
            $model = HrHoliday::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->where('id', $holiday)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $model->row_version !== $expectedVersion) {
                return false;
            }

            $model->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json(['message' => 'Holiday was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(null, 204);
    }

    private function clearDefaultCalendars(int $tenantId, ?int $organizationUnitId, int $year, ?int $exceptId = null): void
    {
        HrHolidayCalendar::query()->where('tenant_id', $tenantId)
            ->where('organization_unit_id', $organizationUnitId)
            ->where('calendar_year', $year)->where('is_default', true)
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            ->increment('row_version', 1, ['is_default' => false]);
    }

    private function validateHolidayDate(HrHolidayCalendar $calendar, string $date, ?int $exceptId = null): void
    {
        if (CarbonImmutable::parse($date)->year !== $calendar->calendar_year) {
            throw ValidationException::withMessages(['holiday_date' => ['The holiday date must be within the calendar year.']]);
        }
        if ($calendar->holidays()->whereDate('holiday_date', $date)
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))->exists()) {
            throw ValidationException::withMessages(['holiday_date' => ['The holiday date has already been taken for this calendar.']]);
        }
    }
}
