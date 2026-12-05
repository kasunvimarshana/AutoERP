<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceLine;
use Modules\Invoice\Services\InvoiceFinancialPresentation;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Models\PaymentAllocation;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;

final class RentalReportDocuments
{
    public const COMPONENTS = ['base_rent', 'excess_mileage', 'overtime', 'night_out', 'toll_pass', 'other'];

    public function __construct(
        private readonly RentalInvoiceQuery $invoices,
        private readonly RentalBillingDocumentService $documents,
        private readonly DecimalMath $math,
        private readonly InvoiceFinancialPresentation $financialPresentation,
    ) {}

    /** @return Builder<Invoice> */
    public function posted(AgreementContext $context, bool $includeReversed = false): Builder
    {
        $statuses = [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid];
        if ($includeReversed) {
            $statuses[] = InvoiceStatus::Reversed;
        }

        return $this->invoices->forContext($context)
            ->whereIn('invoices.status', $statuses)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $side) => $side->where('direction', InvoiceDirection::Outbound)->where('party_type', 'customer'))
                ->orWhere(fn (Builder $side) => $side->where('direction', InvoiceDirection::Inbound)->where('party_type', 'supplier')));
    }

    public function inPeriod(Builder $query, string $column, string $from, string $through): Builder
    {
        return $query->where($column, '>=', $from)->where($column, '<', CarbonImmutable::parse($through)->addDay()->toDateString());
    }

    /**
     * @param  Builder<Invoice>  $query
     * @param  array{string, string}|null  $settlementPeriod
     * @return iterable<array<string, mixed>>
     */
    public function rows(AgreementContext $context, Builder $query, bool $withSettlements = false, bool $withPosting = false, ?array $settlementPeriod = null): iterable
    {
        $query->with([
            'currency',
            'sources' => fn ($sources) => $sources->where('organization_unit_id', $context->organizationUnitId)->orderBy('id'),
            'lines',
            'adjustments',
            'balance',
            'documentSnapshot',
        ]);
        if ($withPosting) {
            $query->with([
                'postingPlan',
                'creditAllocations' => fn ($credits) => $credits->where('organization_unit_id', $context->organizationUnitId),
                'creditApplications' => fn ($credits) => $credits->where('organization_unit_id', $context->organizationUnitId)
                    ->whereIn('credit_source_type', ['invoice', 'credit_note', '']),
            ]);
        }
        foreach ($query->lazyById(200, 'invoices.id', 'id')->chunk(200) as $chunk) {
            $batch = $chunk->collect();
            $rental = $this->documents->bulkLoadRentalContexts($context, $batch);
            $allocations = collect();
            if ($withSettlements || $settlementPeriod !== null) {
                $allocationQuery = $settlementPeriod === null ? $this->settlements($context) : $this->settlementActivity($context, ...$settlementPeriod);
                $allocations = $allocationQuery->whereIn('invoice_id', $batch->pluck('id'))
                    ->with($settlementPeriod === null ? 'payment' : 'payment.reversals')->orderBy('allocation_date')->orderBy('id')->get()->groupBy('invoice_id');
            }
            foreach ($batch as $invoice) {
                $row = $this->row($invoice, $rental[$invoice->id] ?? []);
                if ($withPosting) {
                    $credit = $invoice->invoice_type === InvoiceType::Credit;
                    $applications = $credit ? $invoice->creditApplications : $invoice->creditAllocations;
                    $applied = $this->math->sum($applications->pluck('allocated_amount'));
                    $row['credit_application_total'] = $credit ? $this->math->sub('0', $applied) : $applied;
                }
                $row['settlements'] = ($allocations->get($invoice->id) ?? collect())
                    ->flatMap(fn (PaymentAllocation $allocation): array => $this->allocationEntries($allocation, $settlementPeriod))->all();

                yield $row;
            }
        }
    }

    /** @return Builder<PaymentAllocation> */
    public function settlements(AgreementContext $context, bool $includeReversed = false): Builder
    {
        $allocationStatuses = $includeReversed ? [AllocationStatus::Active, AllocationStatus::Reversed] : [AllocationStatus::Active];
        $paymentStatuses = $includeReversed ? [PaymentPostingStatus::Posted, PaymentPostingStatus::Reversed] : [PaymentPostingStatus::Posted];

        return PaymentAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->whereIn('status', $allocationStatuses)
            ->whereHas('payment', fn (Builder $q) => $q->whereIn('posting_status', $paymentStatuses)
                ->where('organization_unit_id', $context->organizationUnitId));
    }

    /** @return Builder<PaymentAllocation> */
    public function settlementActivity(AgreementContext $context, string $from, string $through): Builder
    {
        return $this->settlements($context, includeReversed: true)
            ->where('allocation_date', '<', CarbonImmutable::parse($through)->addDay()->toDateString())
            ->where(fn (Builder $q) => $q->where('allocation_date', '>=', $from)->orWhere(
                fn (Builder $reversed) => $reversed->where('status', AllocationStatus::Reversed)
                    ->where(fn (Builder $date) => $date->whereBetween('metadata->reversal->reversal_date', [$from, $through])
                        ->orWhere(fn (Builder $payment) => $payment->whereNull('metadata->reversal->reversal_date')
                            ->where(fn (Builder $history) => $history->whereDoesntHave('payment.reversals')
                                ->orWhereHas('payment.reversals', fn (Builder $record) => $this->inPeriod($record, 'reversal_date', $from, $through))))),
            ));
    }

    /** @param array{string, string}|null $period */
    private function allocationEntries(PaymentAllocation $allocation, ?array $period): array
    {
        $item = [
            'date' => $allocation->allocation_date->toDateString(),
            'reference' => $allocation->payment->payment_number,
            'cheque_number' => $allocation->payment->cheque_number,
            'amount' => $allocation->allocated_amount,
        ];
        if ($period === null) {
            return [$item];
        }

        [$from, $through] = $period;
        $entries = $item['date'] >= $from ? [$item + ['activity' => 'Allocation']] : [];
        if ($allocation->status === AllocationStatus::Reversed) {
            $reversalDate = $allocation->metadata['reversal']['reversal_date']
                ?? $allocation->payment->reversals->min('reversal_date')?->toDateString();
            if ($reversalDate === null) {
                return [...$entries, array_replace($item, ['date' => null, 'activity' => 'Allocation reversal'])];
            }
            if ($reversalDate >= $from && $reversalDate <= $through) {
                $entries[] = array_replace($item, [
                    'date' => $reversalDate,
                    'activity' => 'Allocation reversal',
                    'amount' => $this->math->sub('0', $item['amount']),
                ]);
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private function row(Invoice $invoice, array $rental): array
    {
        $components = array_fill_keys(self::COMPONENTS, '0.000000');
        $credit = $invoice->invoice_type === InvoiceType::Credit;
        $signed = fn (string $amount): string => $credit ? $this->math->sub('0', $amount) : $amount;
        foreach ($invoice->lines as $line) {
            $component = $this->component($line);
            $amount = $this->math->sub($line->line_total, $this->financialPresentation->ordinaryTaxForLine($line));
            $components[$component] = $this->math->add($components[$component], $signed($amount));
        }

        $gross = $signed($invoice->grand_total);
        $tax = $signed($this->financialPresentation->totals($invoice)['ordinary_tax']);
        $netOfTax = $this->math->sub($gross, $tax);
        $withholding = $signed($this->financialPresentation->withholdingDeducted($invoice));
        $deductions = $signed($this->math->sum($invoice->adjustments
            ->where('effect', AdjustmentEffect::Decrease)->whereNotIn('adjustment_type', [AdjustmentType::Withholding, AdjustmentType::Tax])->pluck('amount')));
        $commercial = $this->math->sum([$netOfTax, $withholding, $deductions]);
        $components['other'] = $this->math->add($components['other'], $this->math->sub($commercial, $this->math->sum($components)));

        $currency = $invoice->currency_code_snapshot ?: ($invoice->currency?->code ?? '');
        $snapshot = $invoice->documentSnapshot;
        $plan = $invoice->relationLoaded('postingPlan') ? $invoice->postingPlan : null;

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_type' => $invoice->invoice_type->value,
            'document_title' => $this->financialPresentation->rentalDocumentKind($invoice)->title(),
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'period_start' => $snapshot?->supply_period_start?->toDateString(),
            'period_end' => $snapshot?->supply_period_end?->toDateString(),
            'direction' => $invoice->direction->value,
            'status' => $invoice->status->value,
            'party_id' => $invoice->party_id,
            'party_name' => $invoice->party_name_snapshot ?: ($rental['agreement']['party_name'] ?? ($invoice->party_code_snapshot ?: '—')),
            'party_code' => $invoice->party_code_snapshot ?: ($rental['agreement']['party_code'] ?? null),
            'agreement' => $rental['agreement'] ?? null,
            'vehicle' => $rental['report_vehicle'] ?? null,
            'sources' => $invoice->sources->map(fn ($source): array => [
                'type' => $source->source_type,
                'reference' => $source->source_document_number,
            ])->values()->all(),
            'currency_code' => $currency,
            'precision' => $invoice->currency?->decimal_places ?? 2,
            'components' => $components,
            'commercial_amount' => $commercial,
            'net_of_tax' => $netOfTax,
            'net_before_withholding' => $this->math->add($netOfTax, $withholding),
            'tax_amount' => $tax,
            'document_total' => $gross,
            'withholding' => $withholding,
            'deductions' => $deductions,
            'posting_reference' => $plan?->finance_posting_reference,
            'posting_status' => $plan?->status->value,
            'posting_date' => $plan?->posting_date?->toDateString(),
            'currency_id' => $invoice->currency_id,
            'exchange_rate' => $invoice->exchange_rate,
            'posting_lines' => $plan?->lines,
            'posting_totals' => $plan === null ? null : [
                'debit' => $this->math->sum(array_column($plan->lines, 'debit')),
                'credit' => $this->math->sum(array_column($plan->lines, 'credit')),
            ],
            'balance_invoice_total' => $invoice->balance === null ? null : $signed($invoice->balance->invoice_total),
            'paid_amount' => $invoice->balance === null ? null : $signed($invoice->balance->paid_amount),
            'credit_amount' => $invoice->balance === null ? null : $signed($invoice->balance->credit_allocated_amount),
            'outstanding' => $invoice->balance === null ? null : $signed($invoice->balance->remaining_amount),
        ];
    }

    /** @param iterable<array<string, mixed>> $rows */
    public function totals(iterable $rows, array $fields): array
    {
        $currencies = [];
        foreach ($rows as $row) {
            $code = $row['currency_code'];
            $currencies[$code] ??= ['currency_code' => $code, 'precision' => $row['precision']] + array_fill_keys($fields, '0.000000');
            foreach ($fields as $field) {
                $currencies[$code][$field] = $row[$field] === null || $currencies[$code][$field] === null
                    ? null
                    : $this->math->add($currencies[$code][$field], $row[$field]);
            }
        }
        ksort($currencies);

        return array_values($currencies);
    }

    public function display(?string $value, int $precision): ?string
    {
        if ($value === null) {
            return null;
        }

        $fraction = explode('.', $value, 2)[1] ?? '';

        return $this->math->normalize($value, max($precision, strlen(rtrim($fraction, '0'))));
    }

    private function component(InvoiceLine $line): string
    {
        $category = $line->metadata['category'] ?? null;
        $description = trim($line->description ?? '');
        if (in_array($line->source_line_type, [BaseChargeSource::Customer->value, BaseChargeSource::Owner->value], true)
            || preg_match('/^(base rent|vehicle hire)/i', $description)) {
            return 'base_rent';
        }
        if ($category === BillingCycleItemCategory::ExcessKm->value || preg_match('/^(excess mileage|excess kilometres|excess kilometers|excess km)/i', $description)) {
            return 'excess_mileage';
        }
        if ($category === BillingCycleItemCategory::Overtime->value || preg_match('/^(driver )?(overtime|normal ot|double ot|triple ot)/i', $description)) {
            return 'overtime';
        }
        if (in_array($category, [BillingCycleItemCategory::NightOut->value, BillingCycleItemCategory::NightOutAllowance->value], true)
            || preg_match('/^(driver )?night[ -]out/i', $description)) {
            return 'night_out';
        }
        if (in_array($category, [BillingCycleItemCategory::Toll->value, BillingCycleItemCategory::TollCharge->value], true)
            || preg_match('/^(expressway |highway )?(toll|pass charge)/i', $description)) {
            return 'toll_pass';
        }

        return 'other';
    }
}
