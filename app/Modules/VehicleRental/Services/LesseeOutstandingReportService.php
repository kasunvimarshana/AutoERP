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
use Modules\Invoice\Enums\InvoicePostingPlanStatus;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\InvoiceCreditAllocation;
use Modules\Payment\Contracts\HistoricalReceivableBalancesInterface;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Models\CustomerAgreement;

final class LesseeOutstandingReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalBillingDocumentService $documents,
        private readonly HistoricalReceivableBalancesInterface $historicalBalances,
        private readonly TimezoneResolverInterface $timezones,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly RentalReportDocuments $money,
    ) {}

    /**
     * @param  array{as_of_date?: ?string, customer_id?: ?int, agreement_id?: ?int, aging_bucket?: ?string}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $generatedAt = $this->timezones->now($context->tenantId, $context->organizationUnitId);
        $today = $generatedAt->toDateString();
        $asOfDate = CarbonImmutable::parse($params['as_of_date'] ?? $today)->startOfDay();
        $date = $asOfDate->toDateString();
        $nextDate = $asOfDate->addDay()->toDateString();
        if ($date > $today) {
            throw ValidationException::withMessages(['as_of_date' => ['The report date cannot be in the future.']]);
        }

        $selectedCustomerId = isset($params['customer_id']) ? (int) $params['customer_id'] : null;
        $selectedAgreementId = isset($params['agreement_id']) ? (int) $params['agreement_id'] : null;
        $agingBucket = $params['aging_bucket'] ?? 'all';
        $liveStatuses = [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid];

        $agreement = $selectedAgreementId === null ? null : CustomerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)->find($selectedAgreementId);
        $scope = $agreement === null ? $this->documents->baseRentalInvoiceQuery($context) : $this->rentalInvoices->forAgreement($context, $agreement);
        if ($selectedAgreementId !== null && $agreement === null) {
            $scope->whereKey([]);
        }
        $invoices = $scope
            ->where('invoices.direction', InvoiceDirection::Outbound)
            ->where('invoices.party_type', 'customer')
            ->where('invoices.invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('invoices.status', [...$liveStatuses, InvoiceStatus::Reversed])
            ->where('invoices.grand_total', '>', 0)
            ->where('invoices.invoice_date', '<', $nextDate)
            ->whereDoesntHave('postingPlan', fn (Builder $plan) => $plan
                ->whereColumn('invoice_posting_plans.organization_unit_id', 'invoices.organization_unit_id')
                ->where('posting_date', '>=', $nextDate))
            ->when($selectedCustomerId !== null, fn (Builder $query) => $query->where('invoices.party_id', $selectedCustomerId))
            ->with(['balance', 'customer.contacts', 'documentSnapshot', 'sources', 'currency'])
            ->select('invoices.*');

        $invoiceIds = (clone $invoices)->select('invoices.id')->toBase();
        $invoiceReversals = $this->historicalBalances->invoiceReversalDates($context->tenantId);
        // Rental credits issued and allocated atomically take effect on their posting plan's business date.
        $rentalCredits = InvoiceCreditAllocation::query()
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('credit_source_type', 'invoice')
            ->whereHas('creditNote', fn (Builder $credit) => $credit->where('invoice_type', InvoiceType::Credit)
                ->where('direction', InvoiceDirection::Outbound)
                ->whereColumn('invoices.organization_unit_id', 'invoice_credit_allocations.organization_unit_id')
                ->whereIn('status', $liveStatuses)
                ->whereRelation('postingPlan', 'status', InvoicePostingPlanStatus::Posted)
                ->whereHas('sources', fn (Builder $source) => $source->whereIn('source_type', [
                    RentalInvoiceQuery::ADJUSTMENT, 'vehicle_rental_billing_cycle_credit_note',
                ])));
        // Today's stored balance can already include a journal or settlement dated after the cutoff.
        $useHistorical = $date < $today
            || $this->money->hasSettlementsAfter($context, $invoiceIds, $nextDate)
            || (clone $invoices)->where('invoices.status', InvoiceStatus::Reversed)
                ->joinSub($invoiceReversals, 'reversals', 'reversals.invoice_id', '=', 'invoices.id')
                ->where('reversals.reversal_date', '>=', $nextDate)->exists()
            || (clone $rentalCredits)->whereIn('invoice_id', $invoiceIds)
                ->whereRelation('creditNote.postingPlan', 'posting_date', '>=', $nextDate)->exists();

        if ($useHistorical) {
            $rentalCreditIds = $rentalCredits->select('invoice_credit_allocations.id')->toBase();
            $this->historicalBalances->assertCoverage(
                $context->tenantId,
                $date,
                fn ($query) => $query->whereIn('invoices.id', $invoiceIds),
                $rentalCreditIds,
            );

            $invoices->joinSub($this->historicalBalances->balances($context->tenantId, $date), 'historical', 'historical.invoice_id', '=', 'invoices.id')
                ->leftJoinSub($invoiceReversals, 'reversals', 'reversals.invoice_id', '=', 'invoices.id')
                ->where(function (Builder $query) use ($liveStatuses, $nextDate): void {
                    $query->whereIn('invoices.status', $liveStatuses)
                        ->orWhere(fn (Builder $reversed) => $reversed
                            ->where('invoices.status', InvoiceStatus::Reversed)
                            ->where('reversals.reversal_date', '>=', $nextDate));
                })
                ->addSelect('historical.paid_amount as historical_paid', 'historical.credit_allocated_amount as historical_credits')
                ->withCasts(['historical_paid' => 'decimal:6', 'historical_credits' => 'decimal:6'])
                ->with(['creditAllocations' => fn ($credits) => $credits->whereIn('invoice_credit_allocations.id', $rentalCreditIds)->with('creditNote.postingPlan')]);
        } else {
            $invoices->whereIn('invoices.status', $liveStatuses)
                ->whereRelation('balance', 'remaining_amount', '>', 0);
        }

        $batches = $invoices->lazyById(200, 'invoices.id', 'id')->chunk(200);

        $groups = [];
        $totals = [];
        $customers = [];
        $totalInvoicesCount = 0;

        foreach ($batches as $batch) {
            $rawInvoices = $batch->collect();
            $contexts = $this->documents->bulkLoadRentalContexts($context, $rawInvoices);
            foreach ($rawInvoices as $inv) {
                $rental = $contexts[$inv->id] ?? [];
                $agreement = $rental['agreement'] ?? null;
                if ($selectedAgreementId !== null && ($agreement['id'] ?? null) !== $selectedAgreementId) {
                    continue;
                }

                $originalAmount = $inv->grand_total;
                $balanceAmount = $inv->balance->remaining_amount;
                if ($useHistorical) {
                    $appliedCredits = $inv->creditAllocations->filter(fn (InvoiceCreditAllocation $credit): bool => $credit->creditNote->postingPlan->posting_date->toDateString() <= $date);
                    $balanceAmount = $this->math->sub($inv->balance->invoice_total, $this->math->sum([
                        $inv->historical_paid, $inv->historical_credits, ...$appliedCredits->pluck('allocated_amount'),
                    ]));
                }
                if (! $this->math->isPositive($balanceAmount)) {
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
                $currency = $inv->currency_code_snapshot ?: ($inv->currency?->code ?? '');
                $precision = $inv->currency?->decimal_places ?? 2;
                $groupKey = $customerId.'|'.$currency;
                $customers[$customerId] = true;
                if (! isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'customer_id' => $customerId,
                        'currency_code' => $currency,
                        'precision' => $precision,
                        'lessee_code' => ($inv->party_code_snapshot ?: $customer?->code) ?? 'CUST',
                        'lessee_name' => ($inv->party_name_snapshot ?: $customer?->name) ?? 'Customer',
                        'phone' => $primaryContact?->phone ?? $customer?->phone ?? $inv->party_phone_snapshot ?? '',
                        'contact_person' => $primaryContact?->name ?? '',
                        'subtotal_original_amount' => '0.00',
                        'subtotal_balance_amount' => '0.00',
                        'invoices' => [],
                    ];
                }

                $groups[$groupKey]['subtotal_original_amount'] = $this->math->add($groups[$groupKey]['subtotal_original_amount'], $originalAmount);
                $groups[$groupKey]['subtotal_balance_amount'] = $this->math->add($groups[$groupKey]['subtotal_balance_amount'], $balanceAmount);

                $groups[$groupKey]['invoices'][] = [
                    'invoice_id' => $inv->id,
                    'txn_type' => $inv->invoice_type === InvoiceType::Debit ? 'Debit note' : 'Invoice',
                    'invoice_date' => $invoiceDate->format('d/m/Y'),
                    'due_date' => $inv->due_date?->toDateString(),
                    'aging_bucket' => $bucket,
                    'raw_invoice_date' => $invoiceDate->toDateString(),
                    'invoice_number' => $inv->invoice_number,
                    'agreement_duration' => $periodLabel,
                    'agreement_reference' => $agreementRef,
                    'vehicle_no' => ($rental['report_vehicle']['registration_number'] ?? null) ?: '-',
                    'original_amount' => $this->money->display($originalAmount, $precision),
                    'balance_amount' => $this->money->display($balanceAmount, $precision),
                    'age_days' => $ageDays,
                ];

                $totals[$currency] ??= ['currency_code' => $currency, 'precision' => $precision, 'original' => '0', 'balance' => '0',
                    'buckets' => array_fill_keys(['0_30', '31_60', '61_90', '90_plus'], '0')];
                $totals[$currency]['original'] = $this->math->add($totals[$currency]['original'], $originalAmount);
                $totals[$currency]['balance'] = $this->math->add($totals[$currency]['balance'], $balanceAmount);
                $totals[$currency]['buckets'][$bucket] = $this->math->add($totals[$currency]['buckets'][$bucket], $balanceAmount);
                $totalInvoicesCount++;
            }
        }

        $lesseeGroups = array_values($groups);
        foreach ($lesseeGroups as &$group) {
            foreach (['subtotal_original_amount', 'subtotal_balance_amount'] as $field) {
                $group[$field] = $this->money->display($group[$field], $group['precision']);
            }
            usort($group['invoices'], static fn (array $a, array $b): int => [$a['raw_invoice_date'], $a['invoice_number']] <=> [$b['raw_invoice_date'], $b['invoice_number']]);
        }
        unset($group);
        usort($lesseeGroups, static fn (array $a, array $b): int => [$a['lessee_name'], $a['customer_id'], $a['currency_code']] <=> [$b['lessee_name'], $b['customer_id'], $b['currency_code']]);
        ksort($totals);
        $currencySummaries = array_values(array_map(fn (array $total): array => [
            'currency_code' => $total['currency_code'],
            'original_amount' => $this->money->display($total['original'], $total['precision']),
            'balance_amount' => $this->money->display($total['balance'], $total['precision']),
            'buckets' => array_map(fn (string $amount) => $this->money->display($amount, $total['precision']), $total['buckets']),
        ], $totals));
        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        return [
            'header' => [
                'company_name' => $tenantName,
                'system_title' => 'INTEGRATED RENT A CAR SYSTEM',
                'report_title' => "Lessee's Outstanding Age Analysis as at ".$asOfDate->format('d/m/Y'),
                'as_of_date' => $asOfDate->toDateString(),
                'report_today' => $today,
                'generated_at' => $generatedAt->toIso8601String(),
            ],
            'summary' => [
                'total_lessees_count' => count($customers),
                'total_invoices_count' => $totalInvoicesCount,
                'grand_total_original_amount' => count($currencySummaries) === 1 ? $currencySummaries[0]['original_amount'] : null,
                'grand_total_balance_amount' => count($currencySummaries) === 1 ? $currencySummaries[0]['balance_amount'] : null,
                'by_currency' => $currencySummaries,
            ],
            'groups' => $lesseeGroups,
        ];
    }
}
