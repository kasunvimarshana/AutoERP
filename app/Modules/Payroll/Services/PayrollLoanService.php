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

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\LoanRepaymentStatus;
use Modules\Payroll\Enums\LoanStatus;
use Modules\Payroll\Enums\LoanType;
use Modules\Payroll\Models\PayrollEmployeeLoan;
use Modules\Payroll\Models\PayrollLoanRepayment;
use Modules\Payroll\Models\PayrollPayPeriod;

final class PayrollLoanService
{
    public function __construct(private readonly DecimalMath $math) {}

    /**
     * @param array{
     *     tenant_id: int,
     *     organization_unit_id?: ?int,
     *     employee_id: int,
     *     loan_type: LoanType|string,
     *     principal_amount: string|float,
     *     annual_interest_rate?: string|float,
     *     term_months?: int,
     *     deduction_start_period_id?: ?int,
     *     notes?: ?string
     * } $data
     */
    public function applyLoan(array $data): PayrollEmployeeLoan
    {
        $tenantId = (int) $data['tenant_id'];
        $workspaceId = $data['organization_unit_id'] ?? null;
        if (! HrEmployee::query()->forTenant($tenantId, $workspaceId)->whereKey($data['employee_id'])->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'Choose an employee available in this workspace.']);
        }
        if (isset($data['deduction_start_period_id']) && ! PayrollPayPeriod::query()
            ->forTenant($tenantId, $workspaceId)->whereKey($data['deduction_start_period_id'])->exists()) {
            throw ValidationException::withMessages(['deduction_start_period_id' => 'Choose an available deduction start period.']);
        }
        $type = $data['loan_type'] instanceof LoanType ? $data['loan_type'] : LoanType::from((string) $data['loan_type']);
        $principal = (string) $data['principal_amount'];

        if (bccomp($principal, '0.0000', 4) <= 0) {
            throw new InvalidArgumentException('Principal amount must be greater than zero.');
        }

        $termMonths = $type === LoanType::Advance ? 1 : max(1, (int) ($data['term_months'] ?? 1));
        $interestRate = $type === LoanType::Advance ? '0.00' : (string) ($data['annual_interest_rate'] ?? '0.00');

        // Simple interest calculation: Total Interest = Principal * (Rate / 100) * (Months / 12)
        $totalInterest = '0.0000';
        if (bccomp($interestRate, '0.00', 2) > 0) {
            $rateDecimal = bcdiv($interestRate, '100', 6);
            $yearFraction = bcdiv((string) $termMonths, '12', 6);
            $totalInterest = bcmul($principal, bcmul($rateDecimal, $yearFraction, 6), 4);
        }

        $totalPayable = bcadd($principal, $totalInterest, 4);
        $installment = bcdiv($totalPayable, (string) $termMonths, 4);

        $prefix = $type === LoanType::Advance ? 'ADV' : 'LN';
        $ref = sprintf('%s-%s-%s', $prefix, now()->format('Ym'), strtoupper(bin2hex(random_bytes(3))));

        return PayrollEmployeeLoan::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $workspaceId,
            'employee_id' => (int) $data['employee_id'],
            'loan_reference' => $ref,
            'loan_type' => $type,
            'principal_amount' => $principal,
            'annual_interest_rate' => $interestRate,
            'term_months' => $termMonths,
            'monthly_installment' => $installment,
            'total_payable' => $totalPayable,
            'total_paid' => '0.0000',
            'balance_remaining' => $totalPayable,
            'deduction_start_period_id' => $data['deduction_start_period_id'] ?? null,
            'status' => LoanStatus::Draft,
            'notes' => $data['notes'] ?? null,
        ]);
    }

    public function approveLoan(PayrollEmployeeLoan $loan, int $userId, ?int $expectedVersion = null): PayrollEmployeeLoan
    {
        return $this->transitionLoan($loan, $expectedVersion, static function (PayrollEmployeeLoan $locked) use ($userId): array {
            abort_unless($locked->status === LoanStatus::Draft, 409, 'Only a draft loan can be approved.');

            return ['status' => LoanStatus::Approved, 'approved_by' => $userId, 'approved_at' => now()];
        });
    }

    public function disburseLoan(PayrollEmployeeLoan $loan, string $disbursedDate, ?int $startPeriodId = null, ?int $expectedVersion = null): PayrollEmployeeLoan
    {
        return $this->transitionLoan($loan, $expectedVersion, static function (PayrollEmployeeLoan $locked) use ($disbursedDate, $startPeriodId): array {
            abort_unless($locked->status === LoanStatus::Approved, 409, 'Approve the loan before disbursement.');

            if ($startPeriodId !== null && ! PayrollPayPeriod::query()
                ->forTenant((int) $locked->tenant_id, $locked->organization_unit_id)
                ->whereKey($startPeriodId)
                ->exists()) {
                throw ValidationException::withMessages(['deduction_start_period_id' => 'Choose an available deduction start period.']);
            }

            return [
                'status' => LoanStatus::Active,
                'disbursed_date' => $disbursedDate,
                'deduction_start_period_id' => $startPeriodId ?? $locked->deduction_start_period_id,
            ];
        });
    }

    public function cancelLoan(PayrollEmployeeLoan $loan, string $reason, ?int $expectedVersion = null): PayrollEmployeeLoan
    {
        return $this->transitionLoan($loan, $expectedVersion, function (PayrollEmployeeLoan $locked) use ($reason): array {
            abort_if(in_array($locked->status, [LoanStatus::Completed, LoanStatus::Cancelled], true), 409, 'A completed or cancelled loan cannot be cancelled.');
            abort_if($this->math->compare((string) $locked->total_paid, '0') > 0, 409, 'A loan with existing repayments cannot be cancelled.');

            return ['status' => LoanStatus::Cancelled, 'notes' => trim($locked->notes."\nCancelled: ".$reason)];
        });
    }

    /** @param Closure(PayrollEmployeeLoan): array<string, mixed> $nextState */
    private function transitionLoan(PayrollEmployeeLoan $loan, ?int $expectedVersion, Closure $nextState): PayrollEmployeeLoan
    {
        return DB::transaction(static function () use ($loan, $expectedVersion, $nextState): PayrollEmployeeLoan {
            $locked = PayrollEmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);
            abort_unless($locked->row_version === ($expectedVersion ?? $loan->row_version), 409, 'This loan changed. Refresh the list before trying again.');
            $locked->update($nextState($locked));

            return $loan->refresh();
        });
    }

    /**
     * @return Collection<int, PayrollEmployeeLoan>
     */
    public function getActiveLoansForEmployee(int $tenantId, int $employeeId, ?int $payPeriodId = null): Collection
    {
        $query = PayrollEmployeeLoan::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('status', LoanStatus::Active)
            ->where('balance_remaining', '>', 0)
            ->withCount(['repayments as deducted_installment_count' => fn ($repayments) => $repayments->where('status', LoanRepaymentStatus::Deducted)]);

        if ($payPeriodId !== null) {
            $period = PayrollPayPeriod::query()->where('tenant_id', $tenantId)->find($payPeriodId);
            if ($period !== null) {
                $query->forTenant($tenantId, $period->organization_unit_id)
                    ->whereDate('disbursed_date', '<=', $period->payout_date->toDateString())
                    ->where(fn ($eligible) => $eligible->whereNull('deduction_start_period_id')
                        ->orWhereHas('deductionStartPeriod', fn ($start) => $start->whereDate('period_start', '<=', $period->period_start->toDateString())))
                    ->whereDoesntHave('repayments', fn ($repayments) => $repayments
                        ->where('status', LoanRepaymentStatus::Deducted)
                        ->whereRelation('payRun', 'pay_period_id', $payPeriodId));
            }
        }

        return $query->get();
    }

    public function calculatedInstallment(PayrollEmployeeLoan $loan): string
    {
        $balance = (string) $loan->balance_remaining;
        $installment = (string) $loan->monthly_installment;

        return (int) $loan->deducted_installment_count >= $loan->term_months - 1
            || $this->math->compare($installment, $balance) > 0
            ? $balance
            : $installment;
    }

    public function assertCanRecordDeduction(PayrollEmployeeLoan $loan, string $amount, int $expectedVersion): void
    {
        abort_if($loan->row_version !== $expectedVersion
            || $loan->status !== LoanStatus::Active
            || $this->math->compare($amount, '0') <= 0
            || $this->math->compare($amount, (string) $loan->balance_remaining) > 0, 409,
            'A loan or salary advance on this pay run changed. Recalculate a draft run, or reverse an approved run and create a replacement.');
    }

    public function recordDeduction(
        PayrollEmployeeLoan $loan,
        string $amount,
        int $payRunId,
        int $payslipId,
        string $civilDate,
    ): PayrollLoanRepayment {
        return DB::transaction(function () use ($loan, $amount, $payRunId, $payslipId, $civilDate): PayrollLoanRepayment {
            /** @var PayrollEmployeeLoan $lockedLoan */
            $lockedLoan = PayrollEmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);
            $this->assertCanRecordDeduction($lockedLoan, $amount, $loan->row_version);

            $newPaid = $this->math->add((string) $lockedLoan->total_paid, $amount);
            $newBalance = $this->math->sub((string) $lockedLoan->balance_remaining, $amount);

            $repayment = PayrollLoanRepayment::create([
                'tenant_id' => $lockedLoan->tenant_id,
                'organization_unit_id' => $lockedLoan->organization_unit_id,
                'payroll_employee_loan_id' => $lockedLoan->id,
                'pay_run_id' => $payRunId,
                'payslip_id' => $payslipId,
                'repayment_date' => $civilDate,
                'principal_amount' => $amount,
                'interest_amount' => '0.0000',
                'total_repaid' => $amount,
                'balance_after' => $newBalance,
                'status' => LoanRepaymentStatus::Deducted,
            ]);

            $isCompleted = $this->math->compare($newBalance, '0') === 0;

            $lockedLoan->update([
                'row_version' => $lockedLoan->row_version + 1,
                'total_paid' => $newPaid,
                'balance_remaining' => $newBalance,
                'status' => $isCompleted ? LoanStatus::Completed : LoanStatus::Active,
            ]);

            return $repayment;
        });
    }

    public function reverseRepayment(PayrollLoanRepayment $repayment, string $reason): void
    {
        DB::transaction(function () use ($repayment, $reason): void {
            /** @var PayrollEmployeeLoan $lockedLoan */
            $lockedLoan = PayrollEmployeeLoan::query()->lockForUpdate()->findOrFail($repayment->payroll_employee_loan_id);
            /** @var PayrollLoanRepayment $repayment */
            $repayment = $lockedLoan->repayments()->lockForUpdate()->findOrFail($repayment->id);
            if ($repayment->status === LoanRepaymentStatus::Reversed) {
                return;
            }

            $repaymentAmount = (string) $repayment->total_repaid;
            $restoredBalance = $this->math->add((string) $lockedLoan->balance_remaining, $repaymentAmount);
            $restoredPaid = $this->math->sub((string) $lockedLoan->total_paid, $repaymentAmount);
            abort_if($this->math->compare($restoredPaid, '0') < 0, 409,
                'The recorded repayment exceeds the amount paid on this loan. Review the repayment history before reversing.');

            $lockedLoan->update([
                'row_version' => $lockedLoan->row_version + 1,
                'total_paid' => $restoredPaid,
                'balance_remaining' => $restoredBalance,
                'status' => LoanStatus::Active,
            ]);

            $repayment->update([
                'row_version' => $repayment->row_version + 1,
                'status' => LoanRepaymentStatus::Reversed,
                'notes' => trim($repayment->notes."\nReversed: ".$reason),
            ]);
        });
    }
}
