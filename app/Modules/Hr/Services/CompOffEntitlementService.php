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

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Enums\CompOffStatus;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrCompOffClaim;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveType;

final class CompOffEntitlementService
{
    public const LEAVE_TYPE_CODE = 'COMP_OFF';

    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    /**
     * Called under the employee lock. Credits are consumed in expiry order, with the worked date as the tie-breaker.
     *
     * @param  array<string, string>  $requestDays
     * @return list<array{comp_off_claim_id: int, allocation_date: string, days: string, calendar_year: int}>
     */
    public function plan(HrEmployee $employee, HrLeaveType $type, array $requestDays): array
    {
        $claims = $this->claims($employee);
        $today = $this->today($employee);
        $this->reconcileClaims($employee, $type, $claims, $today);

        $remainingCredit = [];
        foreach ($claims as $claim) {
            $totals = $this->allocationTotals($claim);
            $remainingCredit[$claim->getKey()] = bcsub((string) $claim->claimed_days, bcadd($totals['reserved'], $totals['expired'], 2), 2);
        }

        $allocations = [];
        foreach ($requestDays as $date => $required) {
            foreach ($claims as $claim) {
                if (bccomp($required, '0.00', 2) <= 0) {
                    break;
                }
                $expiry = $claim->expiry_date?->toDateString();
                $capacity = $remainingCredit[$claim->getKey()];
                if ($claim->status !== CompOffStatus::Approved || $claim->worked_date->toDateString() > $date
                    || $expiry === null || $expiry < max($today, $date) || bccomp($capacity, '0.00', 2) <= 0) {
                    continue;
                }

                $days = bccomp($capacity, $required, 2) < 0 ? $capacity : $required;
                $allocations[] = [
                    'comp_off_claim_id' => (int) $claim->getKey(),
                    'allocation_date' => $date,
                    'days' => $days,
                    'calendar_year' => $claim->worked_date->year,
                ];
                $required = bcsub($required, $days, 2);
                $remainingCredit[$claim->getKey()] = bcsub($capacity, $days, 2);
            }
            if (bccomp($required, '0.00', 2) > 0) {
                throw new InvalidArgumentException("There is insufficient unexpired compensatory off credit for {$date}.");
            }
        }

        return $allocations;
    }

    public function reconcile(HrEmployee $employee, HrLeaveType $type): int
    {
        return $this->reconcileClaims($employee, $type, $this->claims($employee), $this->today($employee));
    }

    public function expireForTenant(int $tenantId): int
    {
        $type = HrLeaveType::query()->forTenant($tenantId)->where('code', self::LEAVE_TYPE_CODE)->where('is_compensatory', true)->first();
        if ($type === null) {
            return 0;
        }

        $expired = 0;
        HrEmployee::query()->forTenant($tenantId)->withTrashed()
            ->whereHas('compOffClaims', static fn ($claims) => $claims->whereIn('status', [CompOffStatus::Approved, CompOffStatus::Used]))
            ->select('id')->chunkById(100, function ($employees) use ($type, &$expired): void {
                foreach ($employees as $employee) {
                    $expired += DB::transaction(function () use ($employee, $type): int {
                        $current = HrEmployee::query()->withTrashed()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();

                        return $this->reconcile($current, $type);
                    }, attempts: 3);
                }
            });

        return $expired;
    }

    /** @return Collection<int, HrCompOffClaim> */
    private function claims(HrEmployee $employee): Collection
    {
        return $employee->compOffClaims()
            ->whereIn('status', [CompOffStatus::Approved, CompOffStatus::Used, CompOffStatus::Expired])
            ->with('allocations.leaveRequest:id,status')->orderBy('expiry_date')->orderBy('worked_date')->orderBy('id')
            ->lockForUpdate()->get();
    }

    private function today(HrEmployee $employee): string
    {
        return $this->timezones->todayDateString((int) $employee->tenant_id, $employee->organization_unit_id);
    }

    /** @param Collection<int, HrCompOffClaim> $claims */
    private function reconcileClaims(HrEmployee $employee, HrLeaveType $type, Collection $claims, string $today): int
    {
        if ($claims->isEmpty()) {
            return 0;
        }

        // A historical leave request without allocations cannot identify which credits it consumed.
        $hasUnallocatedLegacyLeave = $employee->leaveRequests()->where('leave_type_id', $type->getKey())
            ->whereIn('status', [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved])
            ->whereDoesntHave('compOffAllocations')->exists();
        $expiredCount = 0;

        foreach ($claims as $claim) {
            $totals = $this->allocationTotals($claim);
            $hasExpired = $claim->expiry_date !== null && $claim->expiry_date->toDateString() < $today;
            $unallocated = bcsub((string) $claim->claimed_days, bcadd($totals['reserved'], $totals['expired'], 2), 2);
            if ($hasExpired && ! $hasUnallocatedLegacyLeave && bccomp($unallocated, '0.00', 2) > 0) {
                $balance = $employee->leaveBalances()->where('leave_type_id', $type->getKey())
                    ->where('calendar_year', $claim->worked_date->year)->lockForUpdate()->firstOrFail();
                if (bccomp(bcsub((string) $balance->current_balance, (string) $balance->pending_approval_days, 2), $unallocated, 2) < 0) {
                    throw new InvalidArgumentException('The compensatory off balance must be reconciled before expiring credit.');
                }
                $expiration = $claim->allocations()->create([
                    'tenant_id' => $employee->tenant_id,
                    'allocation_date' => $today,
                    'days' => $unallocated,
                ]);
                $claim->allocations->push($expiration);
                $totals['expired'] = bcadd($totals['expired'], $unallocated, 2);
                $balance->update([
                    'current_balance' => bcsub((string) $balance->current_balance, $unallocated, 2),
                    'expired_days' => bcadd((string) $balance->expired_days, $unallocated, 2),
                    'row_version' => $balance->row_version + 1,
                ]);
                $expiredCount++;
            }

            $status = CompOffStatus::Approved;
            if (bccomp($totals['used'], (string) $claim->claimed_days, 2) >= 0) {
                $status = CompOffStatus::Used;
            } elseif ($hasExpired && bccomp(bcadd($totals['used'], $totals['expired'], 2), (string) $claim->claimed_days, 2) >= 0) {
                $status = CompOffStatus::Expired;
            }
            if ($claim->status !== $status && (! $hasUnallocatedLegacyLeave || $claim->status === CompOffStatus::Approved)) {
                $claim->update(['status' => $status, 'row_version' => $claim->row_version + 1]);
            }
        }

        return $expiredCount;
    }

    /** @return array{reserved: string, used: string, expired: string} */
    private function allocationTotals(HrCompOffClaim $claim): array
    {
        $totals = ['reserved' => '0.00', 'used' => '0.00', 'expired' => '0.00'];
        foreach ($claim->allocations as $allocation) {
            if ($allocation->leave_request_id === null) {
                $totals['expired'] = bcadd($totals['expired'], $allocation->days, 2);

                continue;
            }
            $status = $allocation->leaveRequest?->status;
            if ($status === LeaveRequestStatus::Approved) {
                $totals['used'] = bcadd($totals['used'], $allocation->days, 2);
            }
            if ($status === LeaveRequestStatus::Approved || $status === LeaveRequestStatus::Pending) {
                $totals['reserved'] = bcadd($totals['reserved'], $allocation->days, 2);
            }
        }

        return $totals;
    }
}
