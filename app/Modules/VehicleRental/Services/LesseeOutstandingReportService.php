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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Payment\Contracts\HistoricalReceivableBalancesInterface;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;

final class LesseeOutstandingReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalBillingDocumentService $documents,
        private readonly HistoricalReceivableBalancesInterface $historicalBalances,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    /**
     * @param  array{as_of_date?: ?string, customer_id?: ?int, agreement_id?: ?int, aging_bucket?: ?string}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $today = $this->timezones->todayDateString($context->tenantId, $context->organizationUnitId);
        $asOfDate = CarbonImmutable::parse($params['as_of_date'] ?? $today)->startOfDay();
        $date = $asOfDate->toDateString();
        if ($date > $today) {
            throw ValidationException::withMessages(['as_of_date' => ['The report date cannot be in the future.']]);
        }

        $selectedCustomerId = isset($params['customer_id']) ? (int) $params['customer_id'] : null;
        $selectedAgreementId = isset($params['agreement_id']) ? (int) $params['agreement_id'] : null;
        $agingBucket = $params['aging_bucket'] ?? 'all';
        $liveStatuses = [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid];

        $invoices = $this->documents->baseRentalInvoiceQuery($context)
            ->where('invoices.direction', InvoiceDirection::Outbound)
            ->where('invoices.party_type', 'customer')
            ->where('invoices.invoice_type', '!=', InvoiceType::Credit)
            ->where('invoices.invoice_date', '<=', $date)
            ->when($selectedCustomerId !== null, fn (Builder $query) => $query->where('invoices.party_id', $selectedCustomerId))
            ->with(['balance', 'customer.contacts', 'documentSnapshot', 'sources'])
            ->select('invoices.*');

        if ($date < $today) {
            $invoiceIds = (clone $invoices)->select('invoices.id')->toBase();
            $this->historicalBalances->assertCoverage(
                $context->tenantId,
                $date,
                fn ($query) => $query->whereIn('invoices.id', $invoiceIds),
            );

            if ((clone $invoices)->whereHas('adjustmentAllocations')->exists()) {
                throw ValidationException::withMessages(['as_of_date' => ['Historical balances for invoices with adjustment allocations cannot be verified. Select today.']]);
            }

            $invoices->joinSub($this->historicalBalances->balances($context->tenantId, $date), 'historical', 'historical.invoice_id', '=', 'invoices.id')
                ->leftJoinSub($this->historicalBalances->invoiceReversalDates($context->tenantId), 'reversals', 'reversals.invoice_id', '=', 'invoices.id')
                ->where(function (Builder $query) use ($liveStatuses, $date): void {
                    $query->whereIn('invoices.status', $liveStatuses)
                        ->orWhere(fn (Builder $reversed) => $reversed
                            ->where('invoices.status', InvoiceStatus::Reversed)
                            ->where('reversals.reversal_date', '>', $date));
                })
                ->where('historical.remaining_amount', '>', 0)
                ->addSelect('historical.remaining_amount as historical_balance');
        } else {
            $invoices->whereIn('invoices.status', $liveStatuses)
                ->whereRelation('balance', 'remaining_amount', '>', 0);
        }

        $rawInvoices = $invoices->orderBy('invoices.invoice_date')->orderBy('invoices.invoice_number')->orderBy('invoices.id')->get();
        $contexts = $this->documents->bulkLoadRentalContexts($context, $rawInvoices);

        $groups = [];
        $grandTotalOriginal = '0.00';
        $grandTotalBalance = '0.00';
        $totalInvoicesCount = 0;

        foreach ($rawInvoices as $inv) {
            $rental = $contexts[$inv->id] ?? [];
            $agreement = $rental['agreement'] ?? null;
            if ($selectedAgreementId !== null && ($agreement['id'] ?? null) !== $selectedAgreementId) {
                continue;
            }

            $invoiceDate = $inv->invoice_date->startOfDay();
            $ageDays = (int) $invoiceDate->diffInDays($asOfDate);
            $bucket = match (true) {
                $ageDays <= 30 => '0_30',
                $ageDays <= 60 => '31_60',
                $ageDays <= 90 => '61_90',
                default => '90_plus',
            };
            if ($agingBucket !== 'all' && $agingBucket !== $bucket) {
                continue;
            }

            $snapshot = $inv->documentSnapshot;
            $from = $snapshot?->supply_period_start?->toDateString() ?? ($agreement['starts_on'] ?? null);
            $until = $snapshot?->supply_period_end?->toDateString() ?? ($agreement['ends_on'] ?? null);
            $agreementRef = $agreement['reference'] ?? '-';
            $periodLabel = $from !== null && $until !== null
                ? CarbonImmutable::parse($from)->format('d/m/Y').' To '.CarbonImmutable::parse($until)->format('d/m/Y')
                : $agreementRef;

            $customer = $inv->customer;
            $primaryContact = $customer?->contacts->first();
            $customerId = (int) $inv->party_id;
            if (! isset($groups[$customerId])) {
                $groups[$customerId] = [
                    'customer_id' => $customerId,
                    'lessee_code' => ($inv->party_code_snapshot ?: $customer?->code) ?? 'CUST',
                    'lessee_name' => ($inv->party_name_snapshot ?: $customer?->name) ?? 'Customer',
                    'phone' => $primaryContact?->phone ?? $customer?->phone ?? $inv->party_phone_snapshot ?? '',
                    'contact_person' => $primaryContact?->name ?? '',
                    'subtotal_original_amount' => '0.00',
                    'subtotal_balance_amount' => '0.00',
                    'invoices' => [],
                ];
            }

            $originalAmount = $this->math->round($inv->grand_total, 2);
            $balanceAmount = $this->math->round((string) ($inv->historical_balance ?? $inv->balance->remaining_amount), 2);

            $groups[$customerId]['subtotal_original_amount'] = $this->math->add($groups[$customerId]['subtotal_original_amount'], $originalAmount, 2);
            $groups[$customerId]['subtotal_balance_amount'] = $this->math->add($groups[$customerId]['subtotal_balance_amount'], $balanceAmount, 2);

            $groups[$customerId]['invoices'][] = [
                'invoice_id' => $inv->id,
                'txn_type' => 'Invoice',
                'invoice_date' => $invoiceDate->format('d/m/Y'),
                'raw_invoice_date' => $invoiceDate->toDateString(),
                'invoice_number' => $inv->invoice_number,
                'agreement_duration' => $periodLabel,
                'agreement_reference' => $agreementRef,
                'vehicle_no' => ($rental['vehicle']['registration_number'] ?? null) ?: '-',
                'original_amount' => $originalAmount,
                'balance_amount' => $balanceAmount,
                'age_days' => $ageDays,
            ];

            $grandTotalOriginal = $this->math->add($grandTotalOriginal, $originalAmount, 2);
            $grandTotalBalance = $this->math->add($grandTotalBalance, $balanceAmount, 2);
            $totalInvoicesCount++;
        }

        $lesseeGroups = array_values($groups);
        usort($lesseeGroups, static fn (array $left, array $right): int => strcasecmp($left['lessee_name'], $right['lessee_name']));
        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        return [
            'header' => [
                'company_name' => $tenantName,
                'system_title' => 'INTEGRATED RENT A CAR SYSTEM',
                'report_title' => "Lessee's Outstanding Age Analysis - 2 as at ".$asOfDate->format('d/m/Y'),
                'as_of_date' => $asOfDate->toDateString(),
                'generated_at' => now()->toIso8601String(),
            ],
            'summary' => [
                'total_lessees_count' => count($lesseeGroups),
                'total_invoices_count' => $totalInvoicesCount,
                'grand_total_original_amount' => $grandTotalOriginal,
                'grand_total_balance_amount' => $grandTotalBalance,
            ],
            'groups' => $lesseeGroups,
        ];
    }
}
