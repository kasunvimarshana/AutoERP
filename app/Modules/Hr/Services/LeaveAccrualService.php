<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Enums\RoundingMode;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Enums\LeaveAccrualFrequency;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveBalance;
use Modules\Hr\Models\HrLeavePolicy;

final class LeaveAccrualService
{
    private const DAY_SCALE = 2;

    private const CALCULATION_SCALE = 12;

    public function __construct(private readonly DecimalMath $math) {}

    /** @return Collection<int, HrLeavePolicy> */
    public function policies(HrEmployee $employee, int $leaveTypeId): Collection
    {
        return HrLeavePolicy::query()
            ->forTenant((int) $employee->tenant_id, $employee->organization_unit_id)
            ->when($employee->organization_unit_id === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->where('leave_type_id', $leaveTypeId)
            ->where(fn ($query) => $query->whereNull('department_id')->orWhere('department_id', $employee->department_id))
            ->where(fn ($query) => $query->whereNull('employment_type_id')->orWhere('employment_type_id', $employee->employment_type_id))
            ->get()
            ->sortByDesc(static fn (HrLeavePolicy $policy): array => [
                $policy->organization_unit_id !== null,
                (int) ($policy->department_id !== null) + (int) ($policy->employment_type_id !== null),
                $policy->effective_from->toDateString(),
                $policy->getKey(),
            ]);
    }

    /** @param Collection<int, HrLeavePolicy> $policies */
    public function policyForDates(Collection $policies, string $from, string $to): ?HrLeavePolicy
    {
        return $policies->first(static fn (HrLeavePolicy $policy): bool => $policy->effective_from->toDateString() <= $from
            && ($policy->effective_to === null || $policy->effective_to->toDateString() >= $to));
    }

    /** @param Collection<int, HrLeavePolicy> $policies */
    public function postInstallments(HrEmployee $employee, HrLeaveBalance $balance, Collection $policies, CarbonImmutable $today): void
    {
        $yearStart = $today->setDate($balance->calendar_year, 1, 1)->startOfDay();
        if ($yearStart->greaterThanOrEqualTo($today)
            || ! $policies->contains(static fn (HrLeavePolicy $policy): bool => in_array($policy->accrual_frequency, [
                LeaveAccrualFrequency::MonthlyProrated,
                LeaveAccrualFrequency::Quarterly,
            ], true))) {
            return;
        }

        $existing = $balance->installments()->get()->keyBy(fn ($entry): string => $entry->period_start->toDateString());
        // Preexisting aggregate credits may represent a manually funded year or an older advance.
        $recorded = $existing->reduce(fn (string $sum, $entry): string => $this->math->add($sum, $entry->earned_days, self::DAY_SCALE), '0.00');
        $advance = $this->math->sub($balance->accrued_days, $recorded, self::DAY_SCALE);
        $advance = $this->math->isPositive($advance, self::DAY_SCALE) ? $advance : '0.00';
        $cumulative = '0';
        $roundedCumulative = '0.00';
        $credited = '0.00';

        for ($month = $yearStart; $month->year === $balance->calendar_year && $month->lessThan($today); $month = $month->addMonth()) {
            $nextMonth = $month->addMonth();
            $quarterStart = $month->startOfQuarter();
            $nextQuarter = $quarterStart->addMonths(3);
            $quarterDays = (int) $quarterStart->diffInDays($nextQuarter);
            $available = $nextMonth;
            $hasAccrual = false;
            $rates = [];

            for ($date = $month; $date->lessThan($nextMonth); $date = $date->addDay()) {
                $civilDate = $date->toDateString();
                if (($employee->joined_date !== null && $civilDate < $employee->joined_date->toDateString())
                    || ($employee->resigned_date !== null && $civilDate > $employee->resigned_date->toDateString())) {
                    continue;
                }
                $policy = $this->policyForDates($policies, $civilDate, $civilDate);
                if ($policy?->accrual_frequency === LeaveAccrualFrequency::MonthlyProrated) {
                    $divisor = 12 * $month->daysInMonth;
                } elseif ($policy?->accrual_frequency === LeaveAccrualFrequency::Quarterly) {
                    $divisor = 4 * $quarterDays;
                    $available = $nextQuarter;
                } else {
                    continue;
                }

                $hasAccrual = true;
                $rateKey = $policy->getKey().':'.$divisor;
                $rates[$rateKey] ??= $this->math->div($policy->annual_allocation_days, $divisor, self::CALCULATION_SCALE);
                $cumulative = $this->math->add($cumulative, $rates[$rateKey], self::CALCULATION_SCALE);
            }

            $roundedTotal = $this->math->round($cumulative, self::DAY_SCALE, RoundingMode::HalfUp);
            $earned = $this->math->sub($roundedTotal, $roundedCumulative, self::DAY_SCALE);
            $roundedCumulative = $roundedTotal;
            $monthDate = $month->toDateString();
            if (! $hasAccrual || $available->greaterThan($today) || $existing->has($monthDate)) {
                continue;
            }

            $covered = $this->math->compare($advance, $earned, self::DAY_SCALE) < 0 ? $advance : $earned;
            $advance = $this->math->sub($advance, $covered, self::DAY_SCALE);
            $amount = $this->math->sub($earned, $covered, self::DAY_SCALE);
            $balance->installments()->create([
                'tenant_id' => $balance->tenant_id,
                'period_start' => $monthDate,
                'available_on' => $available->toDateString(),
                'earned_days' => $earned,
                'credited_days' => $amount,
            ]);
            $credited = $this->math->add($credited, $amount, self::DAY_SCALE);
        }

        if ($this->math->isPositive($credited, self::DAY_SCALE)) {
            $balance->update([
                'row_version' => $balance->row_version + 1,
                'accrued_days' => $this->math->add($balance->accrued_days, $credited, self::DAY_SCALE),
                'current_balance' => $this->math->add($balance->current_balance, $credited, self::DAY_SCALE),
            ]);
        }
    }
}
