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
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrLeaveBalance;
use Modules\Hr\Models\HrLeaveCarryover;
use Modules\Hr\Models\HrLeavePolicy;
use Modules\Hr\Models\HrLeaveRequestDay;

final class LeaveCarryForwardService
{
    private const SCALE = 2;

    public function __construct(private readonly DecimalMath $math) {}

    public function transfer(HrLeaveBalance $source, HrLeaveBalance $target, HrLeavePolicy $policy, CarbonImmutable $yearStart): void
    {
        if ($this->math->isPositive($target->carried_forward_days, self::SCALE)
            || $target->carryover()->exists() || $source->carriedToNextYear()->exists()
            || ! $this->math->isPositive($policy->max_carry_forward_days, self::SCALE)) {
            return;
        }

        $previous = $source->carryover()->first();
        $unreservedPriorCarry = $previous !== null
            ? $this->unreservedCarry($source, $previous)
            : $source->carried_forward_days;
        $sourceAvailable = $this->math->sub($this->available($source), $unreservedPriorCarry, self::SCALE);
        $targetCapacity = $this->math->sub('999.99', $this->minimum(
            '999.99',
            $this->math->add($target->opening_balance, $policy->annual_allocation_days, self::SCALE),
        ), self::SCALE);
        $days = $this->minimum($targetCapacity, $this->minimum($sourceAvailable, $policy->max_carry_forward_days));
        if (! $this->math->isPositive($days, self::SCALE)) {
            return;
        }

        $months = $policy->carry_forward_expiry_months;
        $expiresOn = $yearStart->addMonths($months > 0 ? min($months, 12) : 12)->toDateString();
        $target->carryover()->create([
            'tenant_id' => $target->tenant_id,
            'source_balance_id' => $source->id,
            'days' => $days,
            'expires_on' => $expiresOn,
        ]);
        $source->update([
            'row_version' => $source->row_version + 1,
            'current_balance' => $this->math->sub($source->current_balance, $days, self::SCALE),
        ]);
        $target->update([
            'row_version' => $target->row_version + 1,
            'carried_forward_days' => $days,
            'current_balance' => $this->math->add($target->current_balance, $days, self::SCALE),
        ]);
    }

    public function expire(HrLeaveBalance $balance, CarbonImmutable $today): void
    {
        $credit = $balance->carryover()->first();
        if ($credit === null || $credit->expires_on->toDateString() > $today->toDateString()) {
            return;
        }

        $unused = $this->unreservedCarry($balance, $credit);
        if (! $this->math->isPositive($unused, self::SCALE)) {
            return;
        }

        $credit->update([
            'row_version' => $credit->row_version + 1,
            'expired_days' => $this->math->add($credit->expired_days, $unused, self::SCALE),
        ]);
        $balance->update([
            'row_version' => $balance->row_version + 1,
            'expired_days' => $this->math->add($balance->expired_days, $unused, self::SCALE),
            'current_balance' => $this->math->sub($balance->current_balance, $unused, self::SCALE),
        ]);
    }

    /**
     * @param  array<string, string>  $requestDays
     * @return array<string, string>
     */
    public function reserve(HrLeaveBalance $balance, array $requestDays, string $totalDays): array
    {
        $credit = $balance->carryover()->first();
        $unreserved = $credit === null ? '0.00' : $this->unreservedCarry($balance, $credit);
        $regular = $this->math->sub($this->available($balance), $unreserved, self::SCALE);
        $remaining = $unreserved;
        $draws = [];
        $expiresOn = $credit?->expires_on->toDateString();

        foreach ($requestDays as $date => $days) {
            if (! str_starts_with($date, $balance->calendar_year.'-') || $expiresOn === null || $date >= $expiresOn
                || ! $this->math->isPositive($remaining, self::SCALE)) {
                continue;
            }

            $draws[$date] = $this->minimum($remaining, $days);
            $remaining = $this->math->sub($remaining, $draws[$date], self::SCALE);
        }

        $carryApplied = $this->math->sub($unreserved, $remaining, self::SCALE);
        $availableForDates = $this->math->add($regular, $carryApplied, self::SCALE);
        if ($this->math->compare($availableForDates, $totalDays, self::SCALE) < 0) {
            throw new InvalidArgumentException("Insufficient leave balance for {$balance->calendar_year}. Available for those dates: {$availableForDates}, Requested: {$totalDays}");
        }

        return $draws;
    }

    private function unreservedCarry(HrLeaveBalance $balance, HrLeaveCarryover $credit): string
    {
        $year = $balance->calendar_year;
        $charged = HrLeaveRequestDay::query()
            ->whereDate('leave_date', '>=', "{$year}-01-01")
            ->whereDate('leave_date', '<=', "{$year}-12-31")
            ->where('carried_forward_days', '>', 0)
            ->whereHas('request', static fn ($query) => $query
                ->where('employee_id', $balance->employee_id)->where('leave_type_id', $balance->leave_type_id)
                ->whereIn('status', [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved]))
            ->get(['carried_forward_days'])
            ->reduce(fn (string $sum, HrLeaveRequestDay $day): string => $this->math->add($sum, $day->carried_forward_days, self::SCALE), '0.00');

        return $this->math->sub($this->math->sub($credit->days, $credit->expired_days, self::SCALE), $charged, self::SCALE);
    }

    private function available(HrLeaveBalance $balance): string
    {
        return $this->math->sub($balance->current_balance, $balance->pending_approval_days, self::SCALE);
    }

    private function minimum(string $first, string $second): string
    {
        return $this->math->compare($first, $second, self::SCALE) <= 0 ? $first : $second;
    }
}
