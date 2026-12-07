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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\PayrollPaymentMethod;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Payroll\Services\PayrollAuthorizationService;

final class PayrollAssignmentController
{
    private const EMPLOYEE_IDENTITY = 'employee:'.HrEmployee::DISPLAY_COLUMNS;

    public function __construct(private readonly PermissionCheckerInterface $permissions) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $query = $this->assignments($request)->with([
            'employee' => fn ($employee) => $employee->withTrashed()->select(explode(',', HrEmployee::DISPLAY_COLUMNS)),
            'structure',
        ]);

        if ($request->has('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->has('structure_id')) {
            $query->where('salary_structure_id', (int) $request->input('structure_id'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $assignments = $query->latest('effective_from')->orderByDesc('id')->paginate($perPage);
        $assignments->getCollection()->makeHidden(['bank_name', 'bank_account_number']);

        return response()->json($assignments);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'salary_structure_id' => ['required', 'integer'],
            'base_salary' => ['required', 'numeric', 'min:0'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', Rule::in(PayrollPaymentMethod::values())],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'is_active' => ['boolean'],
        ]);

        $assignment = DB::transaction(function () use ($request, $validated): PayrollEmployeeSalaryAssignment {
            $employee = HrEmployee::query()->where('tenant_id', $request->tenantId())
                ->when($request->organizationUnitId() !== null, fn ($query) => $query->where('organization_unit_id', $request->organizationUnitId()))
                ->whereKey($validated['employee_id'])->lockForUpdate()->first();
            if ($employee === null) {
                throw ValidationException::withMessages(['employee_id' => 'Select an employee in your workspace.']);
            }
            $this->validateStructure($request, (int) $validated['salary_structure_id']);

            $assignment = PayrollEmployeeSalaryAssignment::query()->make($validated + [
                'tenant_id' => $request->tenantId(),
                'organization_unit_id' => $request->organizationUnitId(),
                'hourly_rate' => 0,
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'is_active' => true,
            ]);
            $assignment->hourly_rate ??= 0;
            $assignment->payment_method ??= PayrollPaymentMethod::BankTransfer;
            $this->validateDates($assignment);
            $assignment->save();

            return $assignment->refresh()->load([self::EMPLOYEE_IDENTITY, 'structure']);
        }, attempts: 3);

        return response()->json(['data' => $assignment], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $assignment = $this->assignments($request)
            ->with([
                'employee' => fn ($employee) => $employee->withTrashed()->select(explode(',', HrEmployee::DISPLAY_COLUMNS)),
                'structure.items.component',
            ])
            ->findOrFail($id);
        if (! $this->permissions->allows((int) $request->currentUserId(), $request->tenantId(), PayrollAuthorizationService::ASSIGN_SALARY)) {
            $assignment->makeHidden(['bank_name', 'bank_account_number']);
        }

        return response()->json(['data' => $assignment]);
    }

    public function update(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'salary_structure_id' => ['sometimes', 'integer'],
            'base_salary' => ['sometimes', 'numeric', 'min:0'],
            'hourly_rate' => ['sometimes', 'numeric', 'min:0'],
            'payment_method' => ['sometimes', 'string', Rule::in(PayrollPaymentMethod::values())],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'effective_from' => ['sometimes', 'date'],
            'effective_to' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['payment_method'])) {
            $validated['payment_method'] = PayrollPaymentMethod::from($validated['payment_method']);
        }

        $expectedVersion = (int) $validated['expected_version'];
        unset($validated['expected_version']);

        $updated = DB::transaction(function () use ($request, $id, $expectedVersion, $validated): ?PayrollEmployeeSalaryAssignment {
            $scope = $this->assignments($request)->whereKey($id);
            (clone $scope)->firstOrFail(['employee_id'])->employee()->withTrashed()->lockForUpdate()->firstOrFail();
            $assignment = $scope->lockForUpdate()->firstOrFail();

            if ($assignment->row_version !== $expectedVersion) {
                return null;
            }

            if (isset($validated['salary_structure_id'])) {
                $this->validateStructure($request, (int) $validated['salary_structure_id']);
            }
            $validated['row_version'] = ((int) $assignment->row_version) + 1;
            $assignment->fill($validated);
            $this->validateDates($assignment);
            $assignment->save();

            return $assignment->refresh()->load([
                'employee' => fn ($employee) => $employee->withTrashed()->select(explode(',', HrEmployee::DISPLAY_COLUMNS)),
                'structure',
            ]);
        }, attempts: 3);

        if ($updated === null) {
            return response()->json(['message' => 'Salary assignment was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $updated]);
    }

    /** @return Builder<PayrollEmployeeSalaryAssignment> */
    private function assignments(PayrollRequest $request): Builder
    {
        $workspaceId = $request->organizationUnitId();

        return PayrollEmployeeSalaryAssignment::query()->forTenant($request->tenantId(), $workspaceId)
            ->whereHas('employee', fn ($employee) => $employee->withTrashed()
                ->when($workspaceId !== null, fn ($query) => $query->where('organization_unit_id', $workspaceId)));
    }

    private function validateStructure(PayrollRequest $request, int $structureId): void
    {
        $structure = PayrollSalaryStructure::query()->forTenant($request->tenantId(), $request->organizationUnitId())
            ->whereKey($structureId)->where('is_active', true)->sharedLock()->first(['id']);
        if ($structure === null) {
            throw ValidationException::withMessages(['salary_structure_id' => 'Select an active salary structure in your workspace.']);
        }
    }

    private function validateDates(PayrollEmployeeSalaryAssignment $assignment): void
    {
        $startsOn = $assignment->effective_from->toDateString();
        $endsOn = $assignment->effective_to?->toDateString();
        if ($endsOn !== null && $endsOn < $startsOn) {
            throw ValidationException::withMessages(['effective_to' => 'The end date must be on or after the start date.']);
        }
        if (! $assignment->is_active) {
            return;
        }

        $overlap = PayrollEmployeeSalaryAssignment::query()->where('employee_id', $assignment->employee_id)
            ->where('is_active', true)
            ->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()))
            ->when($endsOn !== null, fn ($query) => $query->where('effective_from', '<=', $endsOn))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $startsOn))
            ->sharedLock()->first(['id']);
        if ($overlap !== null) {
            throw ValidationException::withMessages(['effective_from' => 'These dates overlap an active salary assignment for this employee.']);
        }
    }
}
