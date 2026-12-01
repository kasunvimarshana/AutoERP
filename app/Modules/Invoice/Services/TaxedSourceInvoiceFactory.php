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

use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceAdjustmentData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoicePostingLineData;
use Modules\Invoice\DTOs\InvoicePostingPlanData;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Tax\DTOs\TaxAmountData;
use Modules\Tax\DTOs\TaxCalculationData;
use Modules\Tax\DTOs\TaxCalculationLineData;
use Modules\Tax\DTOs\TaxCalculationResult;
use Modules\Tax\Services\TaxCalculationService;

/** Prepares untaxed source lines for Invoice's existing draft and posting lifecycle. */
final class TaxedSourceInvoiceFactory
{
    public function __construct(private readonly TaxCalculationService $taxes, private readonly DecimalMath $math, private readonly InvoicePostingPlanFactory $plans) {}

    public function prepare(CreateInvoiceData $source, FinancePostingProfileCode $profile, FinanceAccountRoleCode $role): CreateInvoiceData
    {
        $source = $this->prepareTax($source);
        // Component summaries include withholding; withholding is not output/input tax.
        $ordinaryTax = $this->math->sub($source->taxCalculation->taxAmount, $source->taxCalculation->withholdingAmount);
        $base = $this->math->sub($this->math->add($source->taxCalculation->totalAmount, $source->taxCalculation->withholdingAmount), $ordinaryTax);
        $recoverableTax = $this->recoverableTax($source->taxCalculation);
        $plan = $source->direction === InvoiceDirection::Outbound
            ? $this->plans->outbound($profile, $source->invoiceDate, $role, $base, $ordinaryTax, $source->taxCalculation->withholdingAmount)
            : $this->plans->inbound($profile, $source->invoiceDate, $role,
                $this->math->add($base, $this->math->sub($ordinaryTax, $recoverableTax)),
                $recoverableTax, $source->taxCalculation->withholdingAmount);
        if ($source->invoiceType === InvoiceType::Credit) {
            $plan = new InvoicePostingPlanData($plan->profile, $plan->postingDate, array_map(
                static fn (InvoicePostingLineData $line) => new InvoicePostingLineData(...array_replace(
                    get_object_vars($line),
                    ['debit' => $line->credit, 'credit' => $line->debit],
                )),
                $plan->lines,
            ), $plan->description);
        }

        return new CreateInvoiceData(...array_replace(get_object_vars($source), ['postingPlan' => $plan]));
    }

    public function recoverableTax(TaxCalculationResult $calculation): string
    {
        $taxes = collect($calculation->lineResults)->flatMap(fn ($line): array => $line->taxes)
            ->concat($calculation->headerTaxes);

        return $this->math->sum($taxes
            ->filter(fn (TaxAmountData $tax): bool => $tax->recoverable && ! $tax->isWithholding)
            ->map(fn (TaxAmountData $tax): string => $tax->taxAmount));
    }

    public function prepareTax(CreateInvoiceData $source): CreateInvoiceData
    {
        if ($source->adjustments !== [] || $source->taxCalculation !== null || $source->postingPlan !== null) {
            throw new InvalidArgumentException('Source invoice tax preparation requires unprepared lines and no header adjustments.');
        }
        $taxLines = [];
        foreach ($source->lines as $line) {
            if (! $this->math->isZero($line->taxAmount)) {
                throw new InvalidArgumentException('Source lines must not contain precomputed tax.');
            }
            $taxLines[] = new TaxCalculationLineData(lineNumber: $line->lineNumber, quantity: $line->quantity, unitPrice: $line->unitPrice,
                itemId: $line->itemId, taxGroupId: $line->metadata[InvoiceTaxMetadata::TAX_GROUP_ID] ?? null,
                discountBeforeTax: $line->discountAmount, chargeAfterTax: $line->chargeAmount);
        }
        $tax = $this->taxes->calculate(new TaxCalculationData(tenantId: $source->tenantId,
            documentType: 'invoice_'.$source->direction->value.'_'.$source->invoiceType->value,
            documentDate: $source->invoiceDate, organizationUnitId: $source->organizationUnitId,
            customerId: $source->direction === InvoiceDirection::Outbound ? $source->partyId : null,
            supplierId: $source->direction === InvoiceDirection::Inbound ? $source->partyId : null, lines: $taxLines));
        $results = [];
        foreach ($tax->lineResults as $result) {
            $results[$result->lineNumber] = $result;
        }
        $lines = [];
        foreach ($source->lines as $line) {
            $result = $results[$line->lineNumber];
            $lines[] = new InvoiceLineData(...array_replace(get_object_vars($line), [
                'taxAmount' => $result->taxAmount,
                'lineTotal' => $this->math->add($result->totalAmount, $result->withholdingAmount),
                'metadata' => array_replace($line->metadata ?? [], [InvoiceTaxMetadata::TAXES => array_map(static fn (TaxAmountData $amount): array => $amount->toArray(), $result->taxes),
                    InvoiceTaxMetadata::WITHHOLDING_AMOUNT => $result->withholdingAmount]),
            ]));
        }
        $adjustments = $this->math->isZero($tax->withholdingAmount) ? [] : [new InvoiceAdjustmentData(name: 'Tax withholding',
            adjustmentType: AdjustmentType::Withholding, effect: AdjustmentEffect::Decrease, amount: $tax->withholdingAmount, isSystemGenerated: true)];

        return new CreateInvoiceData(...array_replace(get_object_vars($source), [
            'lines' => $lines, 'adjustments' => $adjustments, 'taxCalculation' => $tax,
        ]));
    }
}
