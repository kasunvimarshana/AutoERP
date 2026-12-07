<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollSalaryComponent;
use Modules\Payroll\Services\PayrollRetroactivePayService;

final class PayrollAdjustmentController
{
    public function calculateRetroArrears(PayrollRequest $request, PayrollRetroactivePayService $retroService): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'effective_from_date' => ['required', 'date_format:Y-m-d'],
            'target_pay_period_id' => ['required', 'integer'],
        ]);

        $userId = $request->currentUserId();
        if ($userId === null) {
            throw new AuthenticationException('Authenticated user context is required.');
        }

        $adjustment = $retroService->calculateSalaryArrears(
            tenantId: $request->tenantId(),
            employeeId: (int) $validated['employee_id'],
            effectiveFromDate: $validated['effective_from_date'],
            targetPayPeriodId: (int) $validated['target_pay_period_id'],
            userId: $userId,
            workspaceId: $request->organizationUnitId(),
        );

        if ($adjustment === null) {
            return response()->json([
                'message' => 'No additional salary arrears are due for the specified date.',
                'data' => null,
            ]);
        }

        return response()->json([
            'message' => 'Retroactive salary arrears calculated and queued successfully.',
            'data' => $adjustment->fresh(['employee', 'payPeriod']),
        ], 201);
    }

    public function index(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'off_cycle_type' => ['nullable', Rule::in(['supplementary', 'bonus'])],
            'pay_period_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $tenantId = $request->tenantId();
        $query = PayrollAdjustment::query()
            ->with(['employee:'.HrEmployee::DISPLAY_COLUMNS, 'component', 'payPeriod', 'approvedByUser'])
            ->forTenant($tenantId, $request->organizationUnitId());

        if ($request->has('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }
        if (isset($validated['off_cycle_type'])) {
            $query->where('adjustment_type', $validated['off_cycle_type'] === 'bonus' ? '=' : '!=', AdjustmentType::Bonus)
                ->notScheduledForOffCycle();
        }
        if (isset($validated['pay_period_id'])) {
            $query->where(fn ($periods) => $periods->whereNull('effective_pay_period_id')
                ->orWhere('effective_pay_period_id', $validated['pay_period_id']));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        return response()->json($query->latest()->orderByDesc('id')->paginate($perPage));
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'adjustment_type' => ['required', 'string', Rule::in(AdjustmentType::values())],
            'salary_component_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'decimal:0,6', 'min:0.01', 'max:99999999999999'],
            'effective_pay_period_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $userId = $request->currentUserId();
        if ($userId === null) {
            throw new AuthenticationException('Authenticated user context is required.');
        }

        $tenantId = $request->tenantId();
        $workspaceId = $request->organizationUnitId();
        if (! HrEmployee::query()->forTenant($tenantId, $workspaceId)->whereKey($validated['employee_id'])->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'Choose an employee available in this workspace.']);
        }
        if (isset($validated['salary_component_id']) && ! PayrollSalaryComponent::query()
            ->forTenant($tenantId, $workspaceId)->whereKey($validated['salary_component_id'])->exists()) {
            throw ValidationException::withMessages(['salary_component_id' => 'Choose an available salary component.']);
        }
        if (isset($validated['effective_pay_period_id']) && ! PayrollPayPeriod::query()
            ->forTenant($tenantId, $workspaceId)->whereKey($validated['effective_pay_period_id'])->where('is_closed', false)->exists()) {
            throw ValidationException::withMessages(['effective_pay_period_id' => 'Choose an open pay period available in this workspace.']);
        }

        $adjustment = PayrollAdjustment::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $workspaceId,
            'employee_id' => $validated['employee_id'],
            'adjustment_type' => AdjustmentType::from($validated['adjustment_type']),
            'salary_component_id' => $validated['salary_component_id'] ?? null,
            'amount' => $validated['amount'],
            'effective_pay_period_id' => $validated['effective_pay_period_id'] ?? null,
            'status' => AdjustmentStatus::Pending,
            'reason' => $validated['reason'],
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        return response()->json(['data' => $adjustment->fresh(['employee:'.HrEmployee::DISPLAY_COLUMNS, 'component', 'payPeriod'])], 201);
    }

    public function cancel(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        return DB::transaction(function () use ($request, $id, $validated): JsonResponse {
            $adjustment = PayrollAdjustment::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()
                ->findOrFail($id);

            if ($adjustment->row_version !== (int) $validated['expected_version']) {
                return response()->json(['message' => 'Payroll adjustment was changed by someone else. Reload before saving.'], 409);
            }

            if ($adjustment->status === AdjustmentStatus::Applied) {
                return response()->json(['message' => 'Cannot cancel an applied adjustment.'], 422);
            }

            $adjustment->update(['status' => AdjustmentStatus::Cancelled]);

            return response()->json(['data' => $adjustment->fresh()]);
        });
    }
}
