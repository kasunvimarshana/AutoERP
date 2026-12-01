<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Tests;

use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceAdjustmentData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceAdjustment;
use Modules\Invoice\Models\InvoiceLine;
use Modules\Invoice\Services\InvoiceCalculationService;
use Modules\Invoice\Services\InvoiceFinancialPresentation;
use Modules\Invoice\Validators\InvoiceValidationService;
use Tests\TestCase;

final class InvoiceCalculationServiceTest extends TestCase
{
    public function test_presentation_reconciles_inclusive_tax_and_signed_legacy_tax_adjustments(): void
    {
        $invoice = (new Invoice)->forceFill(['subtotal' => '110', 'tax_total' => '12', 'grand_total' => '103']);
        $line = (new InvoiceLine)->forceFill([
            'quantity' => '1',
            'unit_price' => '110',
            'line_total' => '110',
            'discount_amount' => '0',
            'charge_amount' => '0',
            'tax_amount' => '10',
            'tax_snapshot' => [[
                InvoiceTaxMetadata::CALCULATION_METHOD => InvoiceTaxMetadata::CALCULATION_METHOD_INCLUSIVE,
                InvoiceTaxMetadata::TAX_AMOUNT => '10',
            ]],
        ]);
        $invoice->setRelation('lines', new Collection([$line]));
        $invoice->setRelation('adjustments', new Collection([
            (new InvoiceAdjustment)->forceFill(['adjustment_type' => AdjustmentType::Tax, 'effect' => AdjustmentEffect::Decrease, 'amount' => '2']),
            (new InvoiceAdjustment)->forceFill(['adjustment_type' => AdjustmentType::Withholding, 'effect' => AdjustmentEffect::Decrease, 'amount' => '5']),
        ]));

        $totals = app(InvoiceFinancialPresentation::class)->totals($invoice);
        $this->assertSame('110.000000', $totals['price_subtotal']);
        $this->assertSame('-10.000000', $totals['included_tax']);
        $this->assertSame('100.000000', $totals['net_before_tax']);
        $this->assertSame('8.000000', $totals['ordinary_tax']);
        $this->assertSame('-5.000000', $totals['withholding']);
        $this->assertSame('0.000000', $totals['recorded_total_difference']);
    }

    public function test_it_preserves_inclusive_tax_line_totals_and_applies_withholding_once(): void
    {
        $data = new CreateInvoiceData(
            tenantId: 100,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-29',
            lines: [
                new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Tax-inclusive service',
                    quantity: '1.000000',
                    unitPrice: '100.000000',
                    taxAmount: '15.000000',
                    lineTotal: '100.000000',
                    metadata: [
                        InvoiceTaxMetadata::TAXES => [[
                            InvoiceTaxMetadata::CALCULATION_METHOD => InvoiceTaxMetadata::CALCULATION_METHOD_INCLUSIVE,
                            InvoiceTaxMetadata::TAX_AMOUNT => '15.000000',
                            InvoiceTaxMetadata::IS_WITHHOLDING => false,
                        ]],
                    ],
                ),
            ],
            adjustments: [
                new InvoiceAdjustmentData(
                    name: 'Tax withholding',
                    adjustmentType: AdjustmentType::Withholding,
                    effect: AdjustmentEffect::Decrease,
                    amount: '5.000000',
                ),
            ],
        );

        app(InvoiceValidationService::class)->validateForCreation($data);
        $result = app(InvoiceCalculationService::class)->calculate($data);

        $this->assertSame('100.000000', $result->subtotal);
        $this->assertSame('15.000000', $result->taxTotal);
        $this->assertSame('5.000000', $result->discountTotal);
        $this->assertSame('95.000000', $result->grandTotal);
    }

    public function test_it_rejects_adjustment_types_with_the_wrong_effect(): void
    {
        $data = new CreateInvoiceData(
            tenantId: 100,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-29',
            lines: [
                new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Service',
                    quantity: '1.000000',
                    unitPrice: '100.000000',
                ),
            ],
            adjustments: [
                new InvoiceAdjustmentData(
                    name: 'Invalid discount',
                    adjustmentType: AdjustmentType::Discount,
                    effect: AdjustmentEffect::Increase,
                    amount: '5.000000',
                ),
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invoice adjustment type [discount] requires effect [decrease].');

        app(InvoiceValidationService::class)->validateForCreation($data);
    }

    public function test_it_rejects_due_date_earlier_than_invoice_date(): void
    {
        $data = new CreateInvoiceData(
            tenantId: 100,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-29',
            dueDate: '2026-06-20',
            lines: [
                new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Service',
                    quantity: '1.000000',
                    unitPrice: '100.000000',
                ),
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invoice due date cannot be earlier than invoice date.');

        app(InvoiceValidationService::class)->validateForCreation($data);
    }

    public function test_it_rejects_supply_period_end_earlier_than_start(): void
    {
        $data = new CreateInvoiceData(
            tenantId: 100,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-29',
            supplyPeriodStart: '2026-06-20',
            supplyPeriodEnd: '2026-06-10',
            lines: [
                new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Service',
                    quantity: '1.000000',
                    unitPrice: '100.000000',
                ),
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invoice supply period end date cannot be earlier than start date.');

        app(InvoiceValidationService::class)->validateForCreation($data);
    }
}
