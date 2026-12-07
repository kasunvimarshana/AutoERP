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

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\DTOs\CalculatedLineItemDTO;
use Modules\Payroll\DTOs\CalculatedPayslipDTO;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayslipItem;

final class PayrollOffCycleCalculationService
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @param Collection<int, PayrollAdjustment> $adjustments */
    public function calculate(PayrollEmployeeSalaryAssignment $assignment, Collection $adjustments, CreateOffCyclePayRunData $inputs): CalculatedPayslipDTO
    {
        $gross = '0.000000';
        $deductions = '0.000000';
        $items = [];
        foreach ($adjustments as $adjustment) {
            $deduction = in_array($adjustment->adjustment_type, [AdjustmentType::Deduction, AdjustmentType::Correction], true);
            if ($deduction) {
                $deductions = $this->math->add($deductions, (string) $adjustment->amount);
            } else {
                $gross = $this->math->add($gross, (string) $adjustment->amount);
            }
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Adjustment,
                itemCode: 'OFF_CYCLE_'.$adjustment->adjustment_type->value,
                itemName: $adjustment->adjustment_type->label(),
                rate: (string) $adjustment->amount,
                hoursOrQuantity: '1.00',
                amount: (string) $adjustment->amount,
                isTaxable: ! $deduction,
                isStatutory: false,
                calculationBasis: $adjustment->reason,
            );
        }

        $employee = $this->math->normalize($inputs->employeeContribution);
        $employer = $this->math->normalize($inputs->employerContribution);
        $tax = $this->math->normalize($inputs->withholdingTax);
        if ($this->math->compare($employee, '0') < 0 || $this->math->compare($employer, '0') < 0 || $this->math->compare($tax, '0') < 0
            || trim($inputs->assessmentReference) === '') {
            throw ValidationException::withMessages(['assessment_reference' => 'Provide the reviewed assessment reference and nonnegative amounts.']);
        }
        $requiredDeductions = $this->math->add($employee, $this->math->add($tax, $deductions));
        if ($this->math->compare($gross, '0') <= 0 || $this->math->compare($requiredDeductions, $gross) > 0) {
            throw ValidationException::withMessages(['adjustments' => 'The selected earnings must cover all deductions and employee withholdings.']);
        }

        $reviewedAmounts = [
            [PayslipItemType::Tax, PayrollPayslipItem::OFF_CYCLE_TAX, 'Reviewed withholding tax', $tax],
            [PayslipItemType::EmployeeStatutory, 'OFF_CYCLE_STATUTORY_EE', 'Reviewed employee contributions', $employee],
            [PayslipItemType::EmployerStatutory, 'OFF_CYCLE_STATUTORY_ER', 'Reviewed employer contributions', $employer],
        ];
        foreach ($reviewedAmounts as [$kind, $code, $label, $amount]) {
            $items[] = new CalculatedLineItemDTO(
                itemType: $kind, itemCode: $code, itemName: $label, rate: $amount, hoursOrQuantity: '1.00',
                amount: $amount, isTaxable: false, isStatutory: $kind !== PayslipItemType::Tax,
                calculationBasis: $inputs->assessmentReference,
            );
        }

        return new CalculatedPayslipDTO(
            employeeId: $assignment->employee_id,
            salaryStructureId: $assignment->salary_structure_id,
            eligibleDays: '0.00', standardDays: '0.00', workedDays: '0.00', unpaidLeaveDays: '0.00', absentDays: '0.00',
            overtimeHours: '0.00', doubleTimeHours: '0.00', baseSalary: '0.000000', proratedBasicSalary: '0.000000',
            grossPay: $gross, totalAllowances: '0.000000', totalDeductions: $deductions,
            employeeStatutoryDeductions: $employee, employerStatutoryContributions: $employer, taxDeduction: $tax,
            netPay: $this->math->sub($gross, $requiredDeductions), paymentMethod: $assignment->payment_method->value,
            items: $items, adjustmentVersions: $inputs->adjustmentVersions,
        );
    }
}
