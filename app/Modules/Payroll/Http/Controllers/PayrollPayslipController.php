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

use Illuminate\Http\JsonResponse;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayslip;

final class PayrollPayslipController
{
    public function index(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $tenantId = $request->tenantId();
        $query = PayrollPayslip::query()
            ->with(['employee:'.HrEmployee::DISPLAY_COLUMNS, 'payRun.period', 'structure'])
            ->forTenant($tenantId, $request->organizationUnitId());

        $search = trim($validated['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $query->where(fn ($slips) => $slips->where('payslip_number', 'like', $pattern)
                ->orWhereRelation('payRun', 'pay_run_number', 'like', $pattern)
                ->orWhereHas('employee', fn ($employees) => $employees->where(fn ($identity) => $identity
                    ->where('employee_number', 'like', $pattern)
                    ->orWhere('display_name', 'like', $pattern))));
        }

        if ($request->has('pay_run_id')) {
            $query->where('pay_run_id', (int) $request->input('pay_run_id'));
        }

        if ($request->has('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        return response()->json($query->latest()->orderByDesc('id')->paginate($perPage));
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $payslip = PayrollPayslip::query()
            ->with(['employee:'.HrEmployee::DISPLAY_COLUMNS, 'payRun.period', 'structure', 'items.component'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        return response()->json(['data' => $payslip]);
    }
}
