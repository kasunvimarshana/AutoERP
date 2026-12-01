<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Constants\AgreementFields;

final class VehicleFinanceSchedule
{
    public function __construct(private readonly DecimalMath $math) {}

    public function calculate(array $terms, int $currencyPrecision): array
    {
        // Contract dates are civil dates. Count days without browser, server or DST offsets.
        $start = CarbonImmutable::parse(substr($terms['starts_at'], 0, 10), 'UTC');
        $maturity = CarbonImmutable::parse(substr($terms['matures_at'], 0, 10), 'UTC');
        $count = (int) $terms['installment_count'];
        $deposit = $terms['initial_deposit_amount'] ?? '0';
        $residual = $terms['residual_value'] ?? '0';
        $financed = $this->math->sub((string) $terms['principal_amount'], (string) $deposit);
        $method = $terms['interest_method'] ?? 'flat';
        $schedule = $terms['schedule'] ?? [];
        $precision = min(DecimalMath::SCALE, $currencyPrecision);

        if ($this->math->isNegative($financed)) {
            throw ValidationException::withMessages(['initial_deposit_amount' => ['The deposit cannot exceed the principal.']]);
        }
        if ($this->math->compare((string) $residual, $financed) > 0) {
            throw ValidationException::withMessages(['residual_value' => ['Residual value cannot exceed the principal after the deposit.']]);
        }
        if ($count < 1 || $count > AgreementFields::MAX_FINANCE_INSTALLMENTS) {
            throw ValidationException::withMessages(['installment_count' => ['Enter an installment count within the supported range.']]);
        }

        $days = (int) $start->diffInDays($maturity);
        if ($days < 1) {
            throw ValidationException::withMessages(['matures_at' => ['Maturity must fall on a later date than the start.']]);
        }

        if ($schedule !== []) {
            $rows = $this->lenderRows($schedule, $count, $start->toDateString(), $maturity->toDateString(), $financed, (string) $residual);
        } else {
            if ($method !== 'flat' || ! $this->math->isZero((string) $residual)) {
                throw ValidationException::withMessages(['schedule' => ['Enter the lender schedule for reducing-balance interest or a residual value.']]);
            }
            $rows = $this->automaticRows($start, $maturity, $count, $terms['installment_frequency'], $financed, (string) ($terms['annual_interest_rate'] ?? '0'), $days, $precision);
        }

        $totals = [];
        foreach (['principal_due', 'interest_due', 'fee_due', 'tax_due', 'total_due'] as $component) {
            $totals[$component] = $this->math->sum(array_column($rows, $component));
        }

        return [
            'source' => $schedule === [] ? 'automatic' : 'lender',
            'period_days' => $days,
            'currency_precision' => $precision,
            'financed_principal' => $financed,
            'installments' => $rows,
            'totals' => $totals,
        ];
    }

    private function automaticRows(CarbonImmutable $start, CarbonImmutable $maturity, int $count, string $frequency, string $financed, string $rate, int $days, int $precision): array
    {
        $interest = $this->math->round(
            $this->math->div($this->math->mul($this->math->mul($financed, $rate, 12), (string) $days, 12), '36500', DecimalMath::MAX_SCALE),
            $precision,
        );
        $principalPer = $this->math->div($financed, (string) $count, $precision);
        $interestPer = $this->math->div($interest, (string) $count, $precision);
        $rows = [];
        for ($number = 1; $number <= $count; $number++) {
            $dueDate = match ($frequency) {
                'weekly' => $start->addWeeks($number),
                'quarterly' => $start->addMonthsNoOverflow($number * 3),
                'yearly' => $start->addYearsNoOverflow($number),
                default => $start->addMonthsNoOverflow($number),
            };
            if ($dueDate > $maturity) {
                throw ValidationException::withMessages(['matures_at' => ['Maturity must cover the last scheduled installment.']]);
            }
            $principal = $number === $count ? $this->math->sub($financed, $this->math->mul($principalPer, (string) ($count - 1))) : $principalPer;
            $installmentInterest = $number === $count ? $this->math->sub($interest, $this->math->mul($interestPer, (string) ($count - 1))) : $interestPer;
            $rows[] = $this->row($number, $dueDate->toDateString(), $principal, $installmentInterest, '0', '0');
        }

        return $rows;
    }

    private function lenderRows(array $schedule, int $count, string $start, string $maturity, string $financed, string $residual): array
    {
        if (! array_is_list($schedule) || count($schedule) !== $count) {
            throw ValidationException::withMessages(['schedule' => ['Enter exactly one schedule row per installment.']]);
        }

        $rows = [];
        $previous = null;
        foreach ($schedule as $index => $row) {
            $number = $index + 1;
            if ((int) ($row['installment_number'] ?? $number) !== $number) {
                throw ValidationException::withMessages(["schedule.$index.installment_number" => ['Installment numbers must be consecutive, starting at 1.']]);
            }
            $date = $row['due_date'];
            if ($date < $start || $date > $maturity || ($previous !== null && $date < $previous)) {
                throw ValidationException::withMessages(["schedule.$index.due_date" => ['Enter a due date within the agreement period and on or after the preceding installment date.']]);
            }
            $rows[] = $this->row($number, $date, (string) $row['principal_due'], (string) $row['interest_due'], (string) ($row['fee_due'] ?? '0'), (string) ($row['tax_due'] ?? '0'));
            $previous = $date;
        }

        $scheduledPrincipal = $this->math->sum(array_column($rows, 'principal_due'));
        if ($this->math->compare($scheduledPrincipal, $financed) !== 0
            && $this->math->compare($this->math->add($scheduledPrincipal, $residual), $financed) !== 0) {
            throw ValidationException::withMessages(['schedule' => ['Scheduled principal must account for the principal after the deposit. Include any residual in the schedule or leave exactly that amount outside it.']]);
        }

        return $rows;
    }

    private function row(int $number, string $date, string $principal, string $interest, string $fee, string $tax): array
    {
        $total = $this->math->sum([$principal, $interest, $fee, $tax]);
        if (! preg_match(AgreementFields::DECIMAL_PATTERN, $total)) {
            throw ValidationException::withMessages(['schedule' => ["Installment $number exceeds the supported amount."]]);
        }

        return [
            'installment_number' => $number,
            'due_date' => $date,
            'principal_due' => $this->math->normalize($principal),
            'interest_due' => $this->math->normalize($interest),
            'fee_due' => $this->math->normalize($fee),
            'tax_due' => $this->math->normalize($tax),
            'total_due' => $total,
        ];
    }
}
