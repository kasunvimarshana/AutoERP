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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollRetroactivePaySource;

final class PayrollRetroactivePayService
{
    public function __construct(private readonly DecimalMath $math) {}

    public function calculateSalaryArrears(
        int $tenantId,
        int $employeeId,
        string $effectiveFromDate,
        int $targetPayPeriodId,
        int $userId,
        ?int $workspaceId = null,
    ): ?PayrollAdjustment {
        return DB::transaction(function () use ($tenantId, $employeeId, $effectiveFromDate, $targetPayPeriodId, $userId, $workspaceId): ?PayrollAdjustment {
            $target = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($targetPayPeriodId);
            $effectiveDate = CarbonImmutable::parse($effectiveFromDate)->startOfDay();
            if ($target->is_closed) {
                throw ValidationException::withMessages(['target_pay_period_id' => 'Choose an open pay period for this adjustment.']);
            }
            if ($effectiveDate->isAfter($target->period_start)) {
                throw ValidationException::withMessages(['effective_from_date' => 'The effective date must be on or before the start of the target pay period.']);
            }

            $employee = HrEmployee::query()->forTenant($tenantId, $workspaceId)
                ->when($target->organization_unit_id !== null, fn ($employees) => $employees->where('organization_unit_id', $target->organization_unit_id))
                ->lockForUpdate()
                ->findOrFail($employeeId);

            $assignments = PayrollEmployeeSalaryAssignment::query()
                ->forTenant($tenantId, $employee->organization_unit_id)
                ->whereBelongsTo($employee, 'employee')
                ->where('is_active', true)
                ->whereDate('effective_from', '<=', $target->period_end->toDateString())
                ->where(fn ($dates) => $dates->whereNull('effective_to')->orWhereDate('effective_to', '>=', $target->period_start->toDateString()))
                ->limit(2)->get(['id', 'base_salary']);
            if ($assignments->count() !== 1) {
                throw ValidationException::withMessages(['employee_id' => 'The employee needs exactly one effective salary assignment in the target pay period.']);
            }
            $newBaseSalary = (string) $assignments->first()->base_salary;

            $paidPayslips = PayrollPayslip::query()->where('tenant_id', $tenantId)
                ->whereBelongsTo($employee, 'employee')
                ->where('status', PayslipStatus::Paid)
                ->where('prorated_basic_salary', '>', 0)
                ->whereDate('period_end', '>=', $effectiveDate->toDateString())
                ->whereDate('period_end', '<', $target->period_start->toDateString())
                ->with(['retroactivePaySources' => fn ($sources) => $sources->whereHas('adjustment', fn ($adjustments) => $adjustments
                    ->whereIn('status', [AdjustmentStatus::Pending, AdjustmentStatus::Applied]))])
                ->orderBy('period_start')->orderBy('id')
                ->get(['id', 'base_salary', 'period_start', 'period_end']);

            $total = '0.0000';
            $sources = [];
            $periodSummaries = [];
            foreach ($paidPayslips as $payslip) {
                $newAmount = $this->uncoveredAmount($payslip, $newBaseSalary, $effectiveDate);
                if ($this->math->compare($newAmount, '0') <= 0) {
                    continue;
                }

                $coveredFrom = $effectiveDate->isAfter($payslip->period_start) ? $effectiveDate : $payslip->period_start;
                $sources[] = [
                    'tenant_id' => $tenantId,
                    'historical_payslip_id' => $payslip->id,
                    'covered_from' => $coveredFrom->toDateString(),
                    'amount' => $newAmount,
                ];
                $total = $this->math->add($total, $newAmount, 4);
                $periodSummaries[] = sprintf('%s to %s (+%s)', $coveredFrom->toDateString(), $payslip->period_end->toDateString(), $newAmount);
            }

            if ($sources === []) {
                return null;
            }

            $adjustment = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $employee->organization_unit_id,
                'employee_id' => $employeeId,
                'adjustment_type' => AdjustmentType::RetroPay,
                'amount' => $total,
                'effective_pay_period_id' => $targetPayPeriodId,
                'status' => AdjustmentStatus::Pending,
                'reason' => sprintf('Retroactive salary adjustment effective %s. %s', $effectiveDate->toDateString(), implode(', ', $periodSummaries)),
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);
            $adjustment->retroactivePaySources()->createMany($sources);

            return $adjustment;
        });
    }

    private function uncoveredAmount(PayrollPayslip $payslip, string $newBaseSalary, CarbonImmutable $effectiveDate): string
    {
        $delta = $this->math->sub($newBaseSalary, (string) $payslip->base_salary);
        if ($this->math->compare($delta, '0') <= 0) {
            return '0.0000';
        }

        $start = $payslip->period_start;
        $end = $payslip->period_end;
        $coveredStart = $effectiveDate->isAfter($start) ? $effectiveDate : $start;
        $periodDays = (int) $start->diffInDays($end) + 1;
        $adjustmentDays = (int) $coveredStart->diffInDays($end) + 1;
        $entitlement = $this->math->div($this->math->mul($delta, (string) $adjustmentDays), (string) $periodDays, 4);
        $covered = $payslip->retroactivePaySources->reduce(
            fn (string $sum, PayrollRetroactivePaySource $source): string => $this->math->add($sum, (string) $source->amount, 4),
            '0.0000',
        );

        return $this->math->sub($entitlement, $covered, 4);
    }
}
