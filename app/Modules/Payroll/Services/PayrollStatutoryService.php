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

use Modules\Core\Services\DecimalMath;
use Modules\Payroll\DTOs\CalculatedLineItemDTO;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\StatutoryContributionBasis;
use Modules\Payroll\Models\PayrollStatutoryRule;

final class PayrollStatutoryService
{
    public function __construct(private readonly DecimalMath $math) {}

    /**
     * @return array{
     *     total_employee_deduction: string,
     *     total_employer_contribution: string,
     *     items: list<CalculatedLineItemDTO>
     * }
     */
    public function calculateStatutory(int $tenantId, string $statutoryBase, string $basicSalary, ?int $workspaceId = null): array
    {
        $rules = PayrollStatutoryRule::query()
            ->forTenant($tenantId, $workspaceId)
            ->when($workspaceId === null, fn ($query) => $query->whereNull('organization_unit_id'))
            ->where('is_active', true)
            ->get();

        $totalEmployee = '0.0000';
        $totalEmployer = '0.0000';
        $items = [];

        foreach ($rules as $rule) {
            $basis = $rule->applies_to_component_types === StatutoryContributionBasis::BasicSalary->value ? $basicSalary : $statutoryBase;
            $eeAmount = $this->math->div($this->math->mul($basis, (string) $rule->employee_rate_percentage), '100', 4);
            $erAmount = $this->math->div($this->math->mul($basis, (string) $rule->employer_rate_percentage), '100', 4);

            if ($this->math->compare($eeAmount, '0', 4) > 0) {
                $totalEmployee = $this->math->add($totalEmployee, $eeAmount, 4);
                $items[] = new CalculatedLineItemDTO(
                    itemType: PayslipItemType::EmployeeStatutory,
                    itemCode: $rule->code.'_EE',
                    itemName: $rule->name.' (Employee)',
                    rate: (string) $rule->employee_rate_percentage,
                    hoursOrQuantity: '1.00',
                    amount: $eeAmount,
                    isTaxable: false,
                    isStatutory: true,
                    calculationBasis: sprintf('%s%% of %s', $rule->employee_rate_percentage, $basis),
                );
            }

            if ($this->math->compare($erAmount, '0', 4) > 0) {
                $totalEmployer = $this->math->add($totalEmployer, $erAmount, 4);
                $items[] = new CalculatedLineItemDTO(
                    itemType: PayslipItemType::EmployerStatutory,
                    itemCode: $rule->code.'_ER',
                    itemName: $rule->name.' (Employer Liability)',
                    rate: (string) $rule->employer_rate_percentage,
                    hoursOrQuantity: '1.00',
                    amount: $erAmount,
                    isTaxable: false,
                    isStatutory: true,
                    calculationBasis: sprintf('%s%% of %s', $rule->employer_rate_percentage, $basis),
                );
            }
        }

        return [
            'total_employee_deduction' => $totalEmployee,
            'total_employer_contribution' => $totalEmployer,
            'items' => $items,
        ];
    }
}
