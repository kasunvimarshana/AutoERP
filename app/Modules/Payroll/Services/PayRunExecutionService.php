<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedPayslipDTO;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\LoanRepaymentStatus;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeLoan;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollLoanRepayment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipAdjustmentSource;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollPayslipLoanSource;
use Modules\Payroll\Models\PayrollRetroactivePaySource;

final class PayRunExecutionService
{
    public function __construct(
        private readonly PayrollCalculationEngine $calculationEngine,
        private readonly PayrollJournalPostingService $journalPostingService,
        private readonly PayrollLoanService $loanService,
        private readonly DecimalMath $math,
        private readonly PayrollOffCycleCalculationService $offCycleCalculation,
    ) {}

    public function createPayRun(
        int $tenantId,
        int $payPeriodId,
        ?int $structureId = null,
        string $type = 'standard',
        ?string $notes = null,
        ?int $userId = null,
        ?int $workspaceId = null,
    ): PayrollPayRun {
        $runType = PayRunType::from($type);
        if ($runType === PayRunType::Correction) {
            throw ValidationException::withMessages(['pay_run_type' => 'Start a correction from the reversed pay run.']);
        }
        if ($runType->isOffCycle()) {
            throw ValidationException::withMessages(['pay_run_type' => 'Use the off-cycle workflow to select adjustments and record the reviewed amounts.']);
        }
        $period = PayrollPayPeriod::query()
            ->forTenant($tenantId, $workspaceId)
            ->findOrFail($payPeriodId);

        return $this->createDraftRun($period, $structureId, $runType, $notes, $userId);
    }

    public function createReplacement(int $tenantId, int $originalRunId, int $userId, int $expectedVersion, ?int $workspaceId = null): PayrollPayRun
    {
        return DB::transaction(function () use ($tenantId, $originalRunId, $userId, $expectedVersion, $workspaceId): PayrollPayRun {
            $original = PayrollPayRun::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($originalRunId);
            $this->assertExpectedVersion($original, $expectedVersion);
            abort_unless($original->status === PayRunStatus::Reversed, 409, 'Reverse the original pay run before starting a replacement.');
            abort_unless(in_array($original->pay_run_type, [PayRunType::Standard, PayRunType::Correction], true), 409,
                'A standard replacement requires a reversed standard or correction run.');
            abort_unless($original->payslips()->exists(), 409, 'The reversed run has no payslips to replace.');

            $existing = $original->replacements()->with('replacement')
                ->whereRelation('replacement', 'status', '!=', PayRunStatus::Reversed)
                ->first();
            if ($existing !== null) {
                return $existing->replacement;
            }

            $replacement = $this->createDraftRun($original->period()->firstOrFail(), $original->salary_structure_id, PayRunType::Correction, null, $userId);
            $original->replacements()->create(['tenant_id' => $tenantId, 'replacement_pay_run_id' => $replacement->id]);

            return $replacement;
        });
    }

    public function createOffCycleRun(int $tenantId, ?int $workspaceId, int $userId, CreateOffCyclePayRunData $inputs): PayrollPayRun
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $userId, $inputs): PayrollPayRun {
            $period = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($inputs->payPeriodId);
            if (! $inputs->type->isOffCycle() || $period->is_closed || $inputs->adjustmentVersions === []) {
                throw ValidationException::withMessages(['pay_period_id' => 'Choose an open pay period and select adjustments for the off-cycle payment.']);
            }

            $adjustments = PayrollAdjustment::query()->forTenant($tenantId, $workspaceId)->whereKey(array_keys($inputs->adjustmentVersions))
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($adjustments->count() !== count($inputs->adjustmentVersions), 409, 'One or more selected adjustments are no longer available.');
            $employeeId = $adjustments->first()->employee_id;

            foreach ($adjustments as $adjustment) {
                abort_if($adjustment->employee_id !== $employeeId || $adjustment->status !== AdjustmentStatus::Pending
                    || $adjustment->row_version !== $inputs->adjustmentVersions[$adjustment->id]
                    || ($adjustment->effective_pay_period_id !== null && $adjustment->effective_pay_period_id !== $period->id), 409,
                    'Select current pending adjustments for one employee and the chosen pay period.');
                if (($inputs->type === PayRunType::Bonus) !== ($adjustment->adjustment_type === AdjustmentType::Bonus)) {
                    throw ValidationException::withMessages(['adjustments' => 'Bonus runs accept bonus adjustments. Select other adjustments for a supplementary run.']);
                }
            }

            $availableCount = PayrollAdjustment::query()->whereKey($adjustments->modelKeys())->notScheduledForOffCycle()->count();
            abort_if($availableCount !== $adjustments->count(), 409, 'At least one selected adjustment is already part of an active off-cycle run.');

            $employee = HrEmployee::query()->forTenant($tenantId, $workspaceId)->findOrFail($employeeId);
            $postingWorkspaceId = $period->organization_unit_id ?? $employee->organization_unit_id ?? $workspaceId;
            if ($postingWorkspaceId === null) {
                throw ValidationException::withMessages(['pay_period_id' => 'Choose a workspace for posting the off-cycle payment.']);
            }
            $assignments = PayrollEmployeeSalaryAssignment::query()->forTenant($tenantId, $postingWorkspaceId)
                ->whereBelongsTo($employee, 'employee')->where('is_active', true)
                ->whereDate('effective_from', '<=', $period->period_end->toDateString())
                ->where(fn ($dates) => $dates->whereNull('effective_to')->orWhereDate('effective_to', '>=', $period->period_start->toDateString()))
                ->limit(2)->get();
            if ($assignments->count() !== 1) {
                throw ValidationException::withMessages(['adjustments' => 'The selected employee needs one effective salary assignment for the payment method.']);
            }

            $calculated = $this->offCycleCalculation->calculate($assignments->first(), $adjustments, $inputs);
            $run = $this->createDraftRun($period, $calculated->salaryStructureId, $inputs->type, $inputs->assessmentReference, $userId, $postingWorkspaceId);
            $this->storeCalculatedPayslip($run, $period, $calculated);
            $run->update([
                'status' => PayRunStatus::Calculated,
                'total_gross_pay' => $calculated->grossPay,
                'total_deductions' => $calculated->totalDeductions,
                'total_employee_statutory' => $calculated->employeeStatutoryDeductions,
                'total_employer_statutory' => $calculated->employerStatutoryContributions,
                'total_tax' => $calculated->taxDeduction,
                'total_net_pay' => $calculated->netPay,
                'total_employees' => 1,
                'calculated_at' => now(),
            ]);

            return $run->fresh(['period', 'structure', 'payslips.items']);
        });
    }

    public function discardOffCycleDraft(int $tenantId, int $id, int $expectedVersion, ?int $workspaceId = null): void
    {
        DB::transaction(function () use ($tenantId, $id, $expectedVersion, $workspaceId): void {
            $run = PayrollPayRun::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($id);
            $this->assertExpectedVersion($run, $expectedVersion);
            abort_unless($run->pay_run_type->isOffCycle() && in_array($run->status, [PayRunStatus::Draft, PayRunStatus::Calculated, PayRunStatus::Verified], true), 409,
                'Only an unapproved off-cycle draft can be discarded.');
            $this->removeDraftPayslips($run);
            $run->delete();
        });
    }

    private function createDraftRun(PayrollPayPeriod $period, ?int $structureId, PayRunType $type, ?string $notes, ?int $userId, ?int $workspaceId = null): PayrollPayRun
    {
        $runNumber = sprintf('PR-%s-%s', CarbonImmutable::parse($period->period_start)->format('Ym'), strtoupper(bin2hex(random_bytes(3))));

        return PayrollPayRun::create([
            'tenant_id' => $period->tenant_id,
            'organization_unit_id' => $workspaceId ?? $period->organization_unit_id,
            'pay_run_number' => $runNumber,
            'pay_period_id' => $period->id,
            'salary_structure_id' => $structureId,
            'pay_run_type' => $type,
            'status' => PayRunStatus::Draft,
            'notes' => $notes,
            'calculated_by' => $userId,
        ]);
    }

    public function calculatePayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->with(['period'])->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);
            abort_if($payRun->pay_run_type->isOffCycle(), 409, 'Discard this unapproved off-cycle run and create a new one with the reviewed inputs.');

            if (in_array($payRun->status, [PayRunStatus::Approved, PayRunStatus::Paid, PayRunStatus::Reversed], true)) {
                throw new LogicException(sprintf('Cannot recalculate a pay run with status "%s".', $payRun->status->value));
            }

            $period = $payRun->period;
            if ($period === null) {
                throw new LogicException('Pay run period not found.');
            }
            $replaces = $this->originalRunForCorrection($payRun);

            $this->removeDraftPayslips($payRun);

            $workspaceId = $payRun->organization_unit_id;
            $startsOn = $period->period_start->toDateString();
            $endsOn = $period->period_end->toDateString();
            $query = PayrollEmployeeSalaryAssignment::query()
                ->forTenant((int) $payRun->tenant_id, $workspaceId)
                ->with('structure.items.component')
                ->withWhereHas('employee', static fn ($employees) => $employees
                    ->when($replaces !== null, static fn ($historical) => $historical->withTrashed())
                    ->when($workspaceId !== null, static fn ($scoped) => $scoped->where('organization_unit_id', $workspaceId)))
                ->where('is_active', true)
                ->whereDate('effective_from', '<=', $endsOn)
                ->where(static function ($q) use ($startsOn): void {
                    $q->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $startsOn);
                });

            if ($payRun->salary_structure_id !== null) {
                $query->where('salary_structure_id', $payRun->salary_structure_id);
            }
            if ($replaces !== null) {
                $query->whereIn('employee_id', $replaces->payslips()->select('employee_id'));
            }

            $assignments = $query->get();
            $duplicateEmployee = $assignments->pluck('employee_id')->duplicates()->first();
            if ($duplicateEmployee !== null) {
                $number = $assignments->firstWhere('employee_id', $duplicateEmployee)->employee->employee_number;
                throw ValidationException::withMessages([
                    'salary_assignments' => "Employee {$number} has more than one active salary assignment in this pay period. Review the effective dates and salary structure.",
                ]);
            }

            $totalGross = '0.0000';
            $totalDeductions = '0.0000';
            $totalEeStatutory = '0.0000';
            $totalErStatutory = '0.0000';
            $totalTax = '0.0000';
            $totalNet = '0.0000';
            $employeeCount = 0;

            foreach ($assignments as $assignment) {
                $employee = $assignment->employee;
                $structure = $assignment->structure;

                if ($employee === null || $structure === null) {
                    continue;
                }

                $calculated = $this->calculationEngine->calculateForEmployee($employee, $period, $structure, $assignment);
                if ($calculated === null) {
                    continue;
                }

                $this->storeCalculatedPayslip($payRun, $period, $calculated);

                $totalGross = bcadd($totalGross, $calculated->grossPay, 4);
                $totalDeductions = bcadd($totalDeductions, $calculated->totalDeductions, 4);
                $totalEeStatutory = bcadd($totalEeStatutory, $calculated->employeeStatutoryDeductions, 4);
                $totalErStatutory = bcadd($totalErStatutory, $calculated->employerStatutoryContributions, 4);
                $totalTax = bcadd($totalTax, $calculated->taxDeduction, 4);
                $totalNet = bcadd($totalNet, $calculated->netPay, 4);
                $employeeCount++;
            }

            $payRun->update([
                'status' => PayRunStatus::Calculated,
                'total_gross_pay' => $totalGross,
                'total_deductions' => $totalDeductions,
                'total_employee_statutory' => $totalEeStatutory,
                'total_employer_statutory' => $totalErStatutory,
                'total_tax' => $totalTax,
                'total_net_pay' => $totalNet,
                'total_employees' => $employeeCount,
                'calculated_by' => $userId,
                'calculated_at' => now(),
            ]);

            return $payRun->fresh(['period', 'structure', 'payslips.items']);
        });
    }

    private function removeDraftPayslips(PayrollPayRun $payRun): void
    {
        // Remove existing draft payslips and line items
        $draftPayslipIds = $payRun->payslips()
            ->where('status', PayslipStatus::Draft->value)
            ->pluck('id');

        if ($draftPayslipIds->isNotEmpty()) {
            PayrollPayslipLoanSource::query()
                ->whereHas('item', static fn ($items) => $items->whereIn('payslip_id', $draftPayslipIds))
                ->with('item:id,payslip_id', 'item.payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipAdjustmentSource::query()
                ->where('tenant_id', $payRun->tenant_id)
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipItem::query()
                ->where('tenant_id', $payRun->tenant_id)
                ->whereIn('payslip_id', $draftPayslipIds)
                ->delete();

            PayrollPayslip::query()
                ->whereIn('id', $draftPayslipIds)
                ->delete();
        }
    }

    private function storeCalculatedPayslip(PayrollPayRun $payRun, PayrollPayPeriod $period, CalculatedPayslipDTO $calculated): void
    {
        $payslipNumber = sprintf('PS-%s-%04d', $payRun->pay_run_number, $calculated->employeeId);

        /** @var PayrollPayslip $payslip */
        $payslip = $payRun->payslips()->create([
            'tenant_id' => $payRun->tenant_id,
            'organization_unit_id' => $payRun->organization_unit_id,
            'payslip_number' => $payslipNumber,
            'employee_id' => $calculated->employeeId,
            'salary_structure_id' => $calculated->salaryStructureId,
            'period_start' => $period->period_start,
            'period_end' => $period->period_end,
            'status' => PayslipStatus::Draft,
            'eligible_days' => $calculated->eligibleDays,
            'standard_days' => $calculated->standardDays,
            'worked_days' => $calculated->workedDays,
            'unpaid_leave_days' => $calculated->unpaidLeaveDays,
            'absent_days' => $calculated->absentDays,
            'overtime_hours' => $calculated->overtimeHours,
            'double_time_hours' => $calculated->doubleTimeHours,
            'base_salary' => $calculated->baseSalary,
            'prorated_basic_salary' => $calculated->proratedBasicSalary,
            'gross_pay' => $calculated->grossPay,
            'total_allowances' => $calculated->totalAllowances,
            'total_deductions' => $calculated->totalDeductions,
            'employee_statutory_deductions' => $calculated->employeeStatutoryDeductions,
            'employer_statutory_contributions' => $calculated->employerStatutoryContributions,
            'tax_deduction' => $calculated->taxDeduction,
            'net_pay' => $calculated->netPay,
            'payment_method' => $calculated->paymentMethod,
        ]);

        foreach ($calculated->items as $item) {
            $savedItem = $payslip->items()->create([
                'tenant_id' => $payRun->tenant_id,
                'organization_unit_id' => $payRun->organization_unit_id,
                'salary_component_id' => $item->salaryComponentId,
                'item_type' => $item->itemType,
                'item_code' => $item->itemCode,
                'item_name' => $item->itemName,
                'rate' => $item->rate,
                'hours_or_quantity' => $item->hoursOrQuantity,
                'amount' => $item->amount,
                'is_taxable' => $item->isTaxable,
                'is_statutory' => $item->isStatutory,
                'calculation_basis' => $item->calculationBasis === null ? null : Str::limit($item->calculationBasis, 255),
            ]);

            if ($item->loanId !== null) {
                $savedItem->loanSource()->create([
                    'tenant_id' => $payRun->tenant_id,
                    'loan_id' => $item->loanId,
                    'loan_version' => $item->loanVersion,
                ]);
            }
        }

        foreach ($calculated->adjustmentVersions as $adjustmentId => $version) {
            $payslip->adjustmentSources()->create([
                'tenant_id' => $payRun->tenant_id,
                'adjustment_id' => $adjustmentId,
                'adjustment_version' => $version,
            ]);
        }
    }

    public function approvePayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if ($payRun->status !== PayRunStatus::Calculated && $payRun->status !== PayRunStatus::Verified) {
                throw new LogicException(sprintf('Pay run in status "%s" cannot be approved.', $payRun->status->value));
            }
            $this->originalRunForCorrection($payRun);

            $payslips = $payRun->payslips()->with(['items.loanSource', 'adjustmentSources'])->get();
            $this->assertReviewedOffCycleInputs($payRun, $payslips);
            $this->lockIncludedAdjustments($payRun, $payslips);
            $this->lockIncludedLoans($payRun, $payslips);

            // Update all child payslips to Approved
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Approved->value]);

            $payRun->update([
                'status' => PayRunStatus::Approved,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            return $payRun->fresh();
        });
    }

    public function payPayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->with(['period'])->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if ($payRun->status !== PayRunStatus::Approved) {
                throw new LogicException(sprintf('Only approved pay runs can be paid. Current status: "%s".', $payRun->status->value));
            }
            $this->originalRunForCorrection($payRun);

            $payslips = $payRun->payslips()->with(['items.loanSource', 'adjustmentSources'])->get();
            $this->assertReviewedOffCycleInputs($payRun, $payslips);
            $duplicateSalaryEmployee = $this->employeeWithPaidBasicSalary($payRun, $payslips);
            $adjustments = $this->lockIncludedAdjustments($payRun, $payslips);
            $loans = $this->lockIncludedLoans($payRun, $payslips);
            abort_if($duplicateSalaryEmployee !== null, 409, "Employee {$duplicateSalaryEmployee}'s basic salary has already been paid in an overlapping period. Review the paid run before posting a replacement.");

            // Post General Ledger journal entries
            $journalId = $this->journalPostingService->postPayRun($payRun, $userId);

            // Update all payslips to Paid
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Paid->value]);

            $payoutDate = $payRun->period?->payout_date?->toDateString() ?? now()->toDateString();

            foreach ($payslips as $slip) {
                foreach ($slip->adjustmentSources as $source) {
                    $adjustments->get($source->adjustment_id)->update([
                        'status' => AdjustmentStatus::Applied->value,
                        'applied_payslip_id' => $slip->id,
                    ]);
                }

                foreach ($slip->items as $item) {
                    if ($item->loanSource !== null) {
                        $loan = $loans->get($item->loanSource->loan_id);
                        $this->loanService->recordDeduction($loan, (string) $item->amount, (int) $payRun->id, (int) $slip->id, $payoutDate);
                    }
                }
            }

            $payRun->update([
                'status' => PayRunStatus::Paid,
                'finance_journal_id' => $journalId,
                'paid_by' => $userId,
                'paid_at' => now(),
            ]);

            return $payRun->fresh();
        });
    }

    public function reversePayRun(int $payRunId, int $userId, string $reason, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $reason, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->with(['period'])->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if (! in_array($payRun->status, [PayRunStatus::Approved, PayRunStatus::Paid], true)) {
                throw new LogicException(sprintf('Only approved or paid pay runs can be reversed. Current status: "%s".', $payRun->status->value));
            }

            $payslipIds = $payRun->payslips()->orderBy('id')->lockForUpdate()->pluck('id');
            $dependentAdjustment = PayrollAdjustment::query()
                ->where('status', AdjustmentStatus::Applied)
                ->whereHas('retroactivePaySources', fn ($sources) => $sources->whereIn('historical_payslip_id', $payslipIds))
                ->lockForUpdate()
                ->first(['id']);
            abort_if($dependentAdjustment !== null, 409, 'A paid retroactive adjustment depends on this run. Reverse the dependent pay run before reversing its source.');

            // Reset applied adjustments back to pending
            $appliedAdjustments = PayrollAdjustment::query()
                ->whereHas('appliedPayslip', fn ($q) => $q->where('pay_run_id', $payRun->id))
                ->where('status', AdjustmentStatus::Applied)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($appliedAdjustments as $adjustment) {
                $adjustment->update([
                    'status' => AdjustmentStatus::Pending->value,
                    'applied_payslip_id' => null,
                ]);
            }

            $repayments = PayrollLoanRepayment::query()
                ->where('pay_run_id', $payRun->id)
                ->where('status', LoanRepaymentStatus::Deducted)
                ->orderBy('payroll_employee_loan_id')
                ->orderBy('id')
                ->get();
            foreach ($repayments as $repayment) {
                $this->loanService->reverseRepayment($repayment, 'Pay run '.$payRun->pay_run_number.' reversed: '.$reason);
            }

            if ($payRun->finance_journal_id !== null) {
                $reversalDate = now()->toDateString();
                $this->journalPostingService->reversePayRun($payRun, $reversalDate, $userId, $reason);
            }

            // Update payslips to reversed
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Reversed->value]);

            $payRun->update([
                'status' => PayRunStatus::Reversed,
                'reversed_by' => $userId,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            return $payRun->fresh();
        });
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @return Collection<int, PayrollAdjustment>
     */
    private function lockIncludedAdjustments(PayrollPayRun $payRun, Collection $payslips): Collection
    {
        $ids = $payslips->flatMap(static fn (PayrollPayslip $slip) => $slip->adjustmentSources->pluck('adjustment_id'));
        $retroactiveSources = PayrollRetroactivePaySource::query()->whereIn('adjustment_id', $ids)->get();
        $historicalPayslips = PayrollPayslip::query()
            ->whereKey($retroactiveSources->pluck('historical_payslip_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get(['id', 'employee_id', 'status'])->keyBy('id');
        $retroactiveSourcesByAdjustment = $retroactiveSources->groupBy('adjustment_id');
        $adjustments = PayrollAdjustment::query()
            ->forTenant((int) $payRun->tenant_id, $payRun->organization_unit_id)
            ->whereKey($ids->unique()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($payslips as $slip) {
            $lineCount = $slip->items->whereStrict('item_type', PayslipItemType::Adjustment)->count();
            abort_if($lineCount !== $slip->adjustmentSources->count(), 409,
                'This pay run has adjustment lines without matching source records. Recalculate a draft run, or reverse an approved run and create a replacement.');

            foreach ($slip->adjustmentSources as $source) {
                $adjustment = $adjustments->get($source->adjustment_id);
                abort_if($adjustment === null
                    || $adjustment->employee_id !== $slip->employee_id
                    || $adjustment->row_version !== $source->adjustment_version
                    || $adjustment->status !== AdjustmentStatus::Pending
                    || $adjustment->applied_payslip_id !== null
                    || ($adjustment->effective_pay_period_id !== null && $adjustment->effective_pay_period_id !== $payRun->pay_period_id), 409,
                    'An adjustment on this pay run changed. Recalculate a draft run, or reverse an approved run and create a replacement.');

                foreach ($retroactiveSourcesByAdjustment->get($source->adjustment_id, []) as $retroactiveSource) {
                    $historical = $historicalPayslips->get($retroactiveSource->historical_payslip_id);
                    abort_if($historical === null || $historical->status !== PayslipStatus::Paid || $historical->employee_id !== $slip->employee_id, 409,
                        'A historical payslip included in retroactive pay has changed. Cancel and calculate the adjustment again.');
                }
            }
        }

        return $adjustments;
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @return Collection<int, PayrollEmployeeLoan>
     */
    private function lockIncludedLoans(PayrollPayRun $payRun, Collection $payslips): Collection
    {
        $items = $payslips->flatMap(static fn (PayrollPayslip $slip) => $slip->items);
        $ids = $items->pluck('loanSource.loan_id')->filter()->values();
        abort_if($ids->duplicates()->isNotEmpty(), 409, 'This pay run contains more than one deduction for the same loan or salary advance. Recalculate or replace the run.');

        $loans = PayrollEmployeeLoan::query()
            ->forTenant((int) $payRun->tenant_id, $payRun->organization_unit_id)
            ->whereKey($ids->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($payslips as $slip) {
            foreach ($slip->items as $item) {
                $source = $item->loanSource;
                abort_if($item->isLoanDeduction() !== ($source !== null), 409,
                    'This pay run has a loan or salary advance deduction without a matching source record. Recalculate a draft run, or reverse an approved run and create a replacement.');
                if ($source === null) {
                    continue;
                }

                $loan = $loans->get($source->loan_id);
                abort_if($loan === null || (int) $loan->employee_id !== $slip->employee_id, 409,
                    'The loan or salary advance no longer matches this payslip. Recalculate or replace the run.');
                $this->loanService->assertCanRecordDeduction($loan, (string) $item->amount, $source->loan_version);
            }
        }

        return $loans;
    }

    private function assertExpectedVersion(PayrollPayRun $payRun, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $payRun->row_version !== $expectedVersion) {
            abort(409, 'Pay run was changed by someone else. Reload before saving.');
        }
    }

    private function originalRunForCorrection(PayrollPayRun $payRun): ?PayrollPayRun
    {
        if ($payRun->pay_run_type !== PayRunType::Correction) {
            return null;
        }

        $original = $payRun->replacementSource()->with('original')->first()?->original;
        abort_if($original?->status !== PayRunStatus::Reversed || $original->pay_period_id !== $payRun->pay_period_id, 409,
            'This correction needs a link to its reversed source run. Start the replacement from the original run.');

        return $original;
    }

    /** @param Collection<int, PayrollPayslip> $payslips */
    private function assertReviewedOffCycleInputs(PayrollPayRun $payRun, Collection $payslips): void
    {
        if (! $payRun->pay_run_type->isOffCycle()) {
            return;
        }

        abort_unless($payslips->count() === 1 && $payslips->first()->items->contains('item_code', PayrollPayslipItem::OFF_CYCLE_TAX), 409,
            'This off-cycle run lacks a reviewed assessment. Replace it through the off-cycle workflow.');
    }

    /** @param Collection<int, PayrollPayslip> $payslips */
    private function employeeWithPaidBasicSalary(PayrollPayRun $payRun, Collection $payslips): ?string
    {
        $employeeIds = $payslips->filter(fn (PayrollPayslip $slip) => $this->math->compare((string) $slip->prorated_basic_salary, '0') > 0)
            ->pluck('employee_id');
        if ($employeeIds->isEmpty()) {
            return null;
        }

        // Serialize the check across different pay runs and pay-period records.
        $employees = HrEmployee::query()->withTrashed()
            ->where('tenant_id', $payRun->tenant_id)
            ->whereKey($employeeIds->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'employee_number'])
            ->keyBy('id');

        $period = $payRun->period;
        $paid = PayrollPayslip::query()
            ->where('tenant_id', $payRun->tenant_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', PayslipStatus::Paid)
            ->where('prorated_basic_salary', '>', 0)
            ->whereDate('period_start', '<=', $period->period_end->toDateString())
            ->whereDate('period_end', '>=', $period->period_start->toDateString())
            ->lockForUpdate()
            ->first(['id', 'employee_id']);

        return $paid === null ? null : $employees->get($paid->employee_id)->employee_number;
    }
}
