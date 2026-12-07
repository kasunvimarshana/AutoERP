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
use Illuminate\Validation\Rule;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Services\PayRunExecutionService;

final class PayrollPayRunController
{
    public function __construct(
        private readonly PayRunExecutionService $executionService,
    ) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $tenantId = $request->tenantId();
        $query = PayrollPayRun::query()
            ->with(['period', 'structure', 'calculatedByUser:id,first_name,last_name', 'approvedByUser:id,first_name,last_name', 'replacementSource.original:id,pay_run_number'])
            ->forTenant($tenantId, $request->organizationUnitId());

        if ($request->has('pay_period_id')) {
            $query->where('pay_period_id', (int) $request->input('pay_period_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        return response()->json($query->latest()->orderByDesc('id')->paginate($perPage));
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'pay_period_id' => ['required', 'integer'],
            'salary_structure_id' => ['nullable', 'integer'],
            'pay_run_type' => ['nullable', 'string', Rule::in(PayRunType::values())],
            'notes' => ['nullable', 'string'],
        ]);

        $payRun = $this->executionService->createPayRun(
            tenantId: $request->tenantId(),
            payPeriodId: $validated['pay_period_id'],
            structureId: $validated['salary_structure_id'] ?? null,
            type: $validated['pay_run_type'] ?? 'standard',
            notes: $validated['notes'] ?? null,
            userId: $request->currentUserId(),
            workspaceId: $request->organizationUnitId(),
        );

        return response()->json(['data' => $payRun->fresh(['period', 'structure'])], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $payRun = PayrollPayRun::query()
            ->with(['period', 'structure', 'payslips.employee:'.HrEmployee::DISPLAY_COLUMNS, 'calculatedByUser', 'approvedByUser', 'paidByUser', 'reversedByUser', 'financeJournal', 'replacementSource.original:id,pay_run_number'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        return response()->json(['data' => $payRun]);
    }

    public function replace(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $replacement = $this->executionService->createReplacement(
            $request->tenantId(), $id, (int) $request->currentUserId(), (int) $validated['expected_version'], $request->organizationUnitId(),
        );

        return response()->json(['data' => $replacement->fresh(['period', 'structure', 'replacementSource.original:id,pay_run_number'])], $replacement->wasRecentlyCreated ? 201 : 200);
    }

    public function storeOffCycle(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'pay_period_id' => ['required', 'integer', 'min:1'],
            'pay_run_type' => ['required', Rule::in([PayRunType::Supplementary->value, PayRunType::Bonus->value])],
            'adjustments' => ['required', 'array', 'min:1', 'max:50'],
            'adjustments.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'adjustments.*.expected_version' => ['required', 'integer', 'min:1'],
            'employee_contribution' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'employer_contribution' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'withholding_tax' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'assessment_reference' => ['required', 'string', 'max:200'],
        ]);
        $versions = [];
        foreach ($validated['adjustments'] as $adjustment) {
            $versions[(int) $adjustment['id']] = (int) $adjustment['expected_version'];
        }

        $run = $this->executionService->createOffCycleRun($request->tenantId(), $request->organizationUnitId(), (int) $request->currentUserId(),
            new CreateOffCyclePayRunData(
                payPeriodId: (int) $validated['pay_period_id'],
                type: PayRunType::from($validated['pay_run_type']),
                adjustmentVersions: $versions,
                employeeContribution: (string) $validated['employee_contribution'],
                employerContribution: (string) $validated['employer_contribution'],
                withholdingTax: (string) $validated['withholding_tax'],
                assessmentReference: $validated['assessment_reference'],
            ));

        return response()->json(['data' => $run], 201);
    }

    public function discardOffCycle(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $this->executionService->discardOffCycleDraft($request->tenantId(), $id, (int) $validated['expected_version'], $request->organizationUnitId());

        return response()->json(null, 204);
    }

    public function calculate(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->forTenant($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->calculatePayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run calculated successfully.',
            'data' => $updated,
        ]);
    }

    public function approve(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->forTenant($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->approvePayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run approved successfully.',
            'data' => $updated,
        ]);
    }

    public function pay(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->forTenant($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->payPayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run finalized and posted to General Ledger.',
            'data' => $updated,
        ]);
    }

    public function reverse(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->forTenant($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->reversePayRun((int) $payRun->id, $userId, $validated['reason'], $expectedVersion);

        return response()->json([
            'message' => 'Pay run and linked GL journals reversed successfully.',
            'data' => $updated,
        ]);
    }
}
