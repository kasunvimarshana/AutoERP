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

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Models\PayrollTaxTable;

final class PayrollTaxService
{
    public function __construct(
        private readonly DecimalMath $math,
    ) {}

    /**
     * Calculate progressive tax for taxable income.
     */
    public function calculateTax(int $tenantId, string $taxableIncome, int $year, ?int $workspaceId = null): string
    {
        $zero = $this->math->normalize('0', DecimalMath::SCALE);
        if ($this->math->compare($taxableIncome, $zero, DecimalMath::SCALE) <= 0) {
            return $zero;
        }

        $applicable = PayrollTaxTable::query()
            ->where('tenant_id', $tenantId)
            ->where('effective_year', '<=', $year)
            ->where('is_active', true)
            ->orderByDesc('effective_year')
            ->orderByDesc('id');
        $local = $workspaceId === null ? null : (clone $applicable)->where('organization_unit_id', $workspaceId)->first();
        $shared = $applicable->whereNull('organization_unit_id')->first();
        $taxTable = $local !== null && ($shared === null || $local->effective_year >= $shared->effective_year) ? $local : $shared;

        if ($taxTable === null) {
            return $zero;
        }
        if (PayrollTaxTable::query()->where('organization_unit_id', $taxTable->organization_unit_id)
            ->where('effective_year', $taxTable->effective_year)->where('is_active', true)->whereKeyNot($taxTable->id)->exists()) {
            throw ValidationException::withMessages(['tax_table' => "More than one tax table is active for {$taxTable->effective_year} in the same workspace."]);
        }
        $taxTable->load('brackets');
        if ($taxTable->brackets->isEmpty()) {
            throw ValidationException::withMessages(['tax_table' => "Tax table {$taxTable->code} needs at least one tax bracket."]);
        }

        // Apply personal relief
        $relief = (string) $taxTable->standard_personal_relief;
        $netTaxable = $this->math->sub($taxableIncome, $relief, DecimalMath::SCALE);

        if ($this->math->compare($netTaxable, $zero, DecimalMath::SCALE) <= 0) {
            return $zero;
        }

        $totalTax = $zero;

        foreach ($taxTable->brackets as $bracket) {
            $from = (string) $bracket->threshold_from;
            $to = $bracket->threshold_to !== null ? (string) $bracket->threshold_to : null;
            $rate = $this->math->div((string) $bracket->rate_percentage, '100', DecimalMath::SCALE);

            if ($this->math->compare($netTaxable, $from, DecimalMath::SCALE) <= 0) {
                // Income does not reach this bracket
                continue;
            }

            $remaining = $this->math->sub($netTaxable, $from, DecimalMath::SCALE);
            if ($to !== null) {
                $bracketCap = $this->math->sub($to, $from, DecimalMath::SCALE);
                $taxableInBracket = $this->math->compare($remaining, $bracketCap, DecimalMath::SCALE) <= 0
                    ? $remaining
                    : $bracketCap;
            } else {
                // Unbounded upper bracket
                $taxableInBracket = $remaining;
            }

            if ($this->math->compare($taxableInBracket, $zero, DecimalMath::SCALE) > 0) {
                $bracketTax = $this->math->mul($taxableInBracket, $rate, DecimalMath::SCALE);
                $totalTax = $this->math->add($totalTax, $bracketTax, DecimalMath::SCALE);
            }
        }

        return $totalTax;
    }
}
