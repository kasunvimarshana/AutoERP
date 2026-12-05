<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Services;

use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceDocumentKind;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceAdjustment;
use Modules\Invoice\Models\InvoiceCreditAllocation;
use Modules\Invoice\Models\InvoiceLine;

final class InvoiceFinancialPresentation
{
    public function __construct(private readonly DecimalMath $math) {}

    public function documentKind(Invoice $invoice): InvoiceDocumentKind
    {
        $snapshotKind = $invoice->documentSnapshot?->document_kind;
        if ($snapshotKind !== null) {
            return $snapshotKind;
        }
        if ($invoice->invoice_type === InvoiceType::Credit) {
            return InvoiceDocumentKind::CreditNote;
        }
        if ($invoice->invoice_type === InvoiceType::Debit) {
            return InvoiceDocumentKind::DebitNote;
        }
        if ($invoice->direction === InvoiceDirection::Inbound) {
            return $invoice->invoice_type === InvoiceType::Rental
                ? InvoiceDocumentKind::OwnerPayableVoucher
                : InvoiceDocumentKind::PurchaseInvoice;
        }

        return $invoice->lines->contains(static function (InvoiceLine $line): bool {
            if (! is_array($line->tax_snapshot)) {
                return false;
            }
            foreach ($line->tax_snapshot as $tax) {
                if (is_array($tax) && ! (bool) ($tax['is_withholding'] ?? false)) {
                    return true;
                }
            }

            return false;
        }) ? InvoiceDocumentKind::TaxInvoice : InvoiceDocumentKind::Invoice;
    }

    public function rentalDocumentKind(Invoice $invoice): InvoiceDocumentKind
    {
        $kind = $this->documentKind($invoice);

        return $kind === InvoiceDocumentKind::PurchaseInvoice ? InvoiceDocumentKind::OwnerPayableVoucher : $kind;
    }

    /** @return array<string, string> */
    public function totals(Invoice $invoice): array
    {
        $invoice->loadMissing(['lines', 'adjustments']);
        $lineDiscount = $this->math->sum($invoice->lines->pluck('discount_amount'));
        $lineTax = $this->math->sum($invoice->lines->map($this->ordinaryTaxForLine(...)));
        $recordedLineTax = $this->math->sum($invoice->lines->pluck('tax_amount'));
        $ordinaryTax = $this->math->add($lineTax, $this->math->sub($invoice->tax_total, $recordedLineTax));
        $inclusiveTax = $this->math->sum($invoice->lines->map(fn (InvoiceLine $line): string => $this->inclusiveTaxForLine($line)));
        $lineCharges = $this->math->sum($invoice->lines->pluck('charge_amount'));
        $priceSubtotal = $this->math->sum($invoice->lines->map(fn (InvoiceLine $line): string => $this->math->mul($line->quantity, $line->unit_price)));
        $linesBeforeTax = $this->math->sub($this->math->sum($invoice->lines->pluck('line_total')), $lineTax);
        $adjustmentsBeforeTax = '0.000000';
        $withholding = $this->math->sub('0', $this->withholdingDeducted($invoice));
        foreach ($invoice->adjustments as $adjustment) {
            $signed = $adjustment->effect === AdjustmentEffect::Decrease
                ? $this->math->sub('0', (string) $adjustment->amount)
                : (string) $adjustment->amount;
            if ($adjustment->adjustment_type === AdjustmentType::Tax) {
                // The header stores tax adjustment magnitudes. The document uses their signed effect.
                $ordinaryTax = $this->math->add($ordinaryTax, $this->math->sub($signed, $adjustment->amount));
            } elseif ($adjustment->adjustment_type !== AdjustmentType::Withholding) {
                $adjustmentsBeforeTax = $this->math->add($adjustmentsBeforeTax, $signed);
            }
        }

        $net = $this->math->add($linesBeforeTax, $adjustmentsBeforeTax);
        $lineDifference = $this->math->sub($linesBeforeTax, $this->math->sum([
            $priceSubtotal, $this->math->sub('0', $lineDiscount), $lineCharges, $this->math->sub('0', $inclusiveTax),
        ]));
        $documentDifference = $this->math->sub($invoice->grand_total, $this->math->sum([
            $net, $ordinaryTax, $withholding,
        ]));

        return [
            'price_subtotal' => $priceSubtotal,
            'line_discounts' => $this->math->sub('0', $lineDiscount),
            'line_charges' => $lineCharges,
            'included_tax' => $this->math->sub('0', $inclusiveTax),
            'recorded_line_difference' => $lineDifference,
            'lines_before_tax' => $linesBeforeTax,
            'document_adjustments_before_tax' => $adjustmentsBeforeTax,
            'net_before_tax' => $net,
            'ordinary_tax' => $ordinaryTax,
            'withholding' => $withholding,
            'recorded_total_difference' => $documentDifference,
        ];
    }

    public function withholdingDeducted(Invoice $invoice): string
    {
        $invoice->loadMissing('adjustments');

        return $invoice->adjustments->where('adjustment_type', AdjustmentType::Withholding)->reduce(
            fn (string $total, InvoiceAdjustment $adjustment): string => $adjustment->effect === AdjustmentEffect::Decrease
                ? $this->math->add($total, $adjustment->amount)
                : $this->math->sub($total, $adjustment->amount),
            '0.000000',
        );
    }

    public function ordinaryTaxForLine(InvoiceLine $line): string
    {
        $withholding = $line->metadata[InvoiceTaxMetadata::WITHHOLDING_AMOUNT] ?? null;
        if ($withholding === null) {
            return (string) $line->tax_amount;
        }

        return $this->math->sub($line->tax_amount, (string) $withholding);
    }

    public function inclusiveTaxForLine(InvoiceLine $line): string
    {
        $taxes = collect($line->tax_snapshot ?? [])
            ->where(InvoiceTaxMetadata::CALCULATION_METHOD, InvoiceTaxMetadata::CALCULATION_METHOD_INCLUSIVE)
            ->reject(fn (array $tax): bool => (bool) ($tax[InvoiceTaxMetadata::IS_WITHHOLDING] ?? false));

        return $this->math->sum($taxes->pluck(InvoiceTaxMetadata::TAX_AMOUNT));
    }

    /** @return list<array{label: string, rate: string, amount: string, included: bool, fixed: bool}> */
    public function ordinaryTaxComponents(InvoiceLine $line): array
    {
        return collect($line->tax_snapshot ?? [])
            ->reject(fn (array $tax): bool => (bool) ($tax[InvoiceTaxMetadata::IS_WITHHOLDING] ?? false))
            ->filter(fn (array $tax): bool => isset($tax['tax_name'], $tax['rate'], $tax[InvoiceTaxMetadata::TAX_AMOUNT]))
            ->map(fn (array $tax): array => [
                'label' => (string) $tax['tax_name'],
                'rate' => (string) $tax['rate'],
                'amount' => (string) $tax[InvoiceTaxMetadata::TAX_AMOUNT],
                'included' => ($tax[InvoiceTaxMetadata::CALCULATION_METHOD] ?? null) === InvoiceTaxMetadata::CALCULATION_METHOD_INCLUSIVE,
                'fixed' => ($tax[InvoiceTaxMetadata::CALCULATION_METHOD] ?? null) === 'fixed',
            ])->values()->all();
    }

    /** @return list<array{label: string, amount: string}> */
    public function credits(Invoice $invoice): array
    {
        $sourceTypes = ['invoice', 'credit_note', ''];
        $scope = fn ($query) => $query->where('tenant_id', $invoice->tenant_id)
            ->where('organization_unit_id', $invoice->organization_unit_id)
            ->where('direction', $invoice->direction)
            ->where('party_type', $invoice->party_type)
            ->where('party_id', $invoice->party_id)
            ->where('currency_id', $invoice->currency_id);

        if ($invoice->invoice_type === InvoiceType::Credit) {
            return $invoice->creditApplications()->whereIn('credit_source_type', $sourceTypes)
                ->withWhereHas('invoice', $scope)
                ->orderBy('id')
                ->get()
                ->map(fn (InvoiceCreditAllocation $row): array => [
                    'label' => $row->invoice->invoice_number,
                    'amount' => (string) $row->allocated_amount,
                ])->all();
        }

        $invoice->loadMissing('creditAllocations');
        $identifiers = $invoice->creditAllocations->whereIn('credit_source_type', $sourceTypes)->pluck('credit_source_id')->unique();
        $references = $identifiers->isEmpty() ? collect() : $scope(Invoice::query())
            ->where('invoice_type', InvoiceType::Credit)
            ->whereKey($identifiers->all())
            ->pluck('invoice_number', 'id');

        return $invoice->creditAllocations->sortBy('id')->values()->map(fn (InvoiceCreditAllocation $row): array => [
            'label' => in_array($row->credit_source_type, $sourceTypes, true)
                ? ($references[$row->credit_source_id] ?? 'Invoice credit')
                : ucfirst(str_replace('_', ' ', $row->credit_source_type)),
            'amount' => (string) $row->allocated_amount,
        ])->all();
    }
}
