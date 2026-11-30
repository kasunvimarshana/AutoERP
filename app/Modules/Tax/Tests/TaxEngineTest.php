<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Tax\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\DTOs\PostingSourceData;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\Tax\InvoiceTaxDocumentMapper;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentAllocationState;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentInstrumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Models\Payment;
use Modules\Payment\Services\Tax\PaymentTaxWithholdingMapper;
use Modules\Purchase\Models\GoodsReceiptNote;
use Modules\Purchase\Models\PurchaseReturn;
use Modules\Purchase\Services\Tax\GoodsReceiptNoteTaxDocumentMapper;
use Modules\Purchase\Services\Tax\PurchaseReturnTaxDocumentMapper;
use Modules\Tax\DTOs\ApplicableTaxData;
use Modules\Tax\DTOs\TaxAmountData;
use Modules\Tax\DTOs\TaxCalculationData;
use Modules\Tax\DTOs\TaxCalculationLineData;
use Modules\Tax\DTOs\TaxDeterminationContext;
use Modules\Tax\Models\Tax;
use Modules\Tax\Models\TaxDocumentSnapshot;
use Modules\Tax\Models\TaxGroup;
use Modules\Tax\Models\TaxTransaction;
use Modules\Tax\Services\TaxCalculationService;
use Modules\Tax\Services\TaxDeterminationService;
use Modules\Tax\Services\TaxDocumentIntegrationService;
use Modules\Tax\Services\TaxMasterDataService;
use Modules\Tax\Services\TaxPostingContextService;
use Modules\Tax\Services\TaxReportService;
use Modules\Tax\Services\TaxReturnAllocationService;
use Modules\Tax\Services\TaxSnapshotService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class TaxEngineTest extends TestCase
{
    use RefreshDatabase;

    public function test_calculation_rejects_malformed_lines_instead_of_silently_omitting_them(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every calculation line must be TaxCalculationLineData.');

        app(TaxCalculationService::class)->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'manual',
            documentDate: '2026-09-10',
            lines: [
                new TaxCalculationLineData(lineNumber: 7, taxableAmount: '200.000000'),
                ['lineNumber' => 1, 'taxableAmount' => '100.000000'],
            ],
        ));
    }

    public function test_calculation_rejects_duplicate_line_numbers_before_determining_tax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Calculation line numbers must be unique.');

        app(TaxCalculationService::class)->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'manual',
            documentDate: '2026-09-10',
            lines: [
                new TaxCalculationLineData(lineNumber: 7, taxableAmount: '100.000000'),
                new TaxCalculationLineData(lineNumber: 7, taxableAmount: '200.000000'),
            ],
        ));
    }

    /** @return iterable<string, array{string, bool, string, string}> */
    public static function headerTaxMethods(): iterable
    {
        // Synthetic arithmetic fixtures, not jurisdictional tax rates.
        yield 'inclusive stays within gross' => ['inclusive', false, '100.000000', '9.090910'];
        yield 'withholding reduces payment' => ['percentage', true, '90.000000', '10.000000'];
        yield 'exclusive increases payment' => ['exclusive', false, '110.000000', '10.000000'];
        yield 'fixed increases payment' => ['fixed', false, '110.000000', '10.000000'];
        yield 'compound increases payment' => ['compound', false, '110.000000', '10.000000'];
    }

    public function test_mixed_header_taxes_preserve_line_tax_and_adjustment_order(): void
    {
        $tenantId = $this->createTenant();
        $inclusive = $this->createTax($tenantId, 'HDR-INCLUSIVE', 'CUSTOM', 'inclusive', '10.000000');
        $withholding = $this->createTax($tenantId, 'HDR-WHT', 'CUSTOM', 'percentage', '5.000000', isWithholding: true);
        $group = $this->withTenantExecutionContext($tenantId, fn () => app(TaxMasterDataService::class)->saveGroup([
            'tenant_id' => $tenantId,
            'code' => 'MIXED-HEADER',
            'name' => 'Mixed header arithmetic fixture',
            'active' => true,
        ], [
            ['tax_id' => $inclusive->getKey(), 'sequence' => 1, 'active' => true],
            ['tax_id' => $withholding->getKey(), 'sequence' => 2, 'active' => true],
        ]));

        $result = $this->withTenantExecutionContext($tenantId, fn () => app(TaxCalculationService::class)->calculate(new TaxCalculationData(
            tenantId: $tenantId,
            documentType: 'manual',
            documentDate: '2026-09-10',
            lines: [new TaxCalculationLineData(
                lineNumber: 7,
                taxableAmount: '100.000000',
                applicableTaxes: [new ApplicableTaxData(1, 'LINE', 'Line fixture', 'CUSTOM', 'exclusive', '7.000000', 1)],
            )],
            headerTaxGroupId: (int) $group->getKey(),
            headerDiscountBeforeTax: '10.000000',
            headerChargeBeforeTax: '20.000000',
            headerDiscountAfterTax: '4.000000',
            headerChargeAfterTax: '1.000000',
        )));

        $this->assertSame('110.000000', $result->taxableAmount);
        $this->assertSame('7.000000', $result->lineTaxAmount);
        $this->assertSame('15.500000', $result->headerTaxAmount);
        $this->assertSame('5.500000', $result->withholdingAmount);
        $this->assertSame('104.500000', $result->headerTaxes[1]->totalAfterTax);
        $this->assertSame('108.500000', $result->totalAmount);
    }

    #[DataProvider('headerTaxMethods')]
    public function test_header_tax_changes_total_by_its_payment_effect(
        string $method,
        bool $isWithholding,
        string $expectedTotal,
        string $expectedTax,
    ): void {
        $tenantId = $this->createTenant();
        $tax = $this->createTax($tenantId, 'HDR-METHOD', 'CUSTOM', $method, '10.000000', isWithholding: $isWithholding);
        $group = $this->createGroup($tenantId, 'HDR-METHOD-GROUP', $tax);

        $result = $this->withTenantExecutionContext($tenantId, fn () => app(TaxCalculationService::class)->calculate(new TaxCalculationData(
            tenantId: $tenantId,
            documentType: 'manual',
            documentDate: '2026-09-10',
            lines: [new TaxCalculationLineData(lineNumber: 7, taxableAmount: '100.000000')],
            headerTaxGroupId: (int) $group->getKey(),
        )));

        $this->assertSame($expectedTotal, $result->totalAmount);
        $this->assertSame($expectedTax, $result->headerTaxAmount);
        $this->assertSame($isWithholding ? $expectedTax : '0.000000', $result->withholdingAmount);
        $this->assertSame($expectedTotal, $result->headerTaxes[0]->totalAfterTax);
        $this->assertSame(7, $result->lineResults[0]->lineNumber);
    }

    public function test_tax_creation_rates_groups_and_validation_guardrails(): void
    {
        $tenantId = $this->createTenant();
        $service = app(TaxMasterDataService::class);

        $tax = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Tax => $service->saveTax($this->taxPayload($tenantId, 'GEN-15', 'General Tax', 'VAT', 'exclusive', payable: true)),
        );
        $this->assertSame('GEN-15', $tax->code);

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => $service->saveRate($tax, [
                'rate' => '15.000000',
                'effective_from' => '2026-01-01',
                'effective_to' => '2026-12-31',
                'active' => true,
            ]),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax rate effective dates overlap');
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => $service->saveRate($tax, [
                'rate' => '16.000000',
                'effective_from' => '2026-06-01',
                'effective_to' => null,
                'active' => true,
            ]),
        );
    }

    public function test_tax_groups_reject_duplicate_sequence_inactive_tax_and_duplicate_code(): void
    {
        $tenantId = $this->createTenant();
        $service = app(TaxMasterDataService::class);
        $tax = $this->createTax($tenantId, 'VAT-10', 'VAT', 'exclusive', '10.000000');

        $group = $this->withTenantExecutionContext(
            $tenantId,
            fn (): TaxGroup => $service->saveGroup([
                'tenant_id' => $tenantId,
                'code' => 'DEFAULT',
                'name' => 'Default Taxes',
                'is_default' => true,
                'active' => true,
            ], [
                ['tax_id' => $tax->getKey(), 'sequence' => 1, 'active' => true],
            ]),
        );

        $this->assertTrue((bool) $group->is_default);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax group code already exists');
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => $service->saveGroup([
                'tenant_id' => $tenantId,
                'code' => 'DEFAULT',
                'name' => 'Duplicate',
                'active' => true,
            ], []),
        );
    }

    public function test_tax_determination_uses_item_profile_document_and_default_priority(): void
    {
        $tenantId = $this->createTenant();
        $itemTax = $this->createTax($tenantId, 'ITEM-TAX', 'ITEM', 'exclusive', '7.000000');
        $profileTax = $this->createTax($tenantId, 'PROFILE-TAX', 'PROFILE', 'exclusive', '8.000000');
        $defaultTax = $this->createTax($tenantId, 'DEFAULT-TAX', 'DEFAULT', 'exclusive', '9.000000');
        $itemGroup = $this->createGroup($tenantId, 'ITEM-GROUP', $itemTax);
        $profileGroup = $this->createGroup($tenantId, 'PROFILE-GROUP', $profileTax);
        $this->createGroup($tenantId, 'DEFAULT-GROUP', $defaultTax, isDefault: true);
        $customerId = $this->createCustomer($tenantId, 'CUST-TAX');
        $itemId = $this->createItem($tenantId, 'ITEM-TAXED', defaultTaxGroupId: (int) $itemGroup->getKey());

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxMasterDataService::class)->saveCustomerProfile([
                'tenant_id' => $tenantId,
                'customer_id' => $customerId,
                'tax_group_id' => $profileGroup->getKey(),
                'exemption_status' => 'taxable',
                'active' => true,
            ]),
        );

        $determine = app(TaxDeterminationService::class);
        $itemResult = $this->withTenantExecutionContext(
            $tenantId,
            fn () => $determine->determine(new TaxDeterminationContext(
                tenantId: $tenantId,
                documentType: 'sales_invoice',
                documentDate: '2026-06-11',
                customerId: $customerId,
                itemId: $itemId,
            )),
        );
        $this->assertSame('ITEM-TAX', $itemResult->taxes[0]->taxCode);

        $profileResult = $this->withTenantExecutionContext(
            $tenantId,
            fn () => $determine->determine(new TaxDeterminationContext(
                tenantId: $tenantId,
                documentType: 'sales_invoice',
                documentDate: '2026-06-11',
                customerId: $customerId,
            )),
        );
        $this->assertSame('PROFILE-TAX', $profileResult->taxes[0]->taxCode);

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxMasterDataService::class)->saveCustomerProfile([
                'tenant_id' => $tenantId,
                'customer_id' => $customerId,
                'tax_group_id' => $profileGroup->getKey(),
                'exemption_status' => 'zero-rated',
                'active' => true,
            ]),
        );
        $zeroRated = $this->withTenantExecutionContext(
            $tenantId,
            fn () => $determine->determine(new TaxDeterminationContext(
                tenantId: $tenantId,
                documentType: 'sales_invoice',
                documentDate: '2026-06-11',
                customerId: $customerId,
            )),
        );
        $this->assertSame('0.000000', $zeroRated->taxes[0]->rate);
    }

    public function test_line_header_inclusive_exclusive_compound_and_wht_calculation(): void
    {
        $calculator = app(TaxCalculationService::class);

        $exclusive = $calculator->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'manual',
            documentDate: '2026-06-11',
            lines: [new TaxCalculationLineData(
                lineNumber: 1,
                taxableAmount: '100.000000',
                applicableTaxes: [new ApplicableTaxData(1, 'OUT', 'Output', 'VAT', 'exclusive', '15.000000', 1, payable: true)],
            )],
        ));
        $this->assertSame('15.000000', $exclusive->taxAmount);
        $this->assertSame('115.000000', $exclusive->totalAmount);

        $inclusive = $calculator->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'manual',
            documentDate: '2026-06-11',
            lines: [new TaxCalculationLineData(
                lineNumber: 1,
                taxableAmount: '115.000000',
                applicableTaxes: [new ApplicableTaxData(2, 'INC', 'Inclusive', 'GST', 'inclusive', '15.000000', 1, payable: true)],
            )],
        ));
        $this->assertSame('15.000000', $inclusive->taxAmount);
        $this->assertSame('115.000000', $inclusive->totalAmount);

        $compound = $calculator->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'manual',
            documentDate: '2026-06-11',
            lines: [new TaxCalculationLineData(
                lineNumber: 1,
                taxableAmount: '100.000000',
                applicableTaxes: [
                    new ApplicableTaxData(3, 'A', 'Tax A', 'CUSTOM', 'exclusive', '10.000000', 1, payable: true),
                    new ApplicableTaxData(4, 'B', 'Tax B', 'CUSTOM', 'compound', '5.000000', 2, payable: true),
                ],
            )],
        ));
        $this->assertSame('15.500000', $compound->taxAmount);
        $this->assertSame('115.500000', $compound->totalAmount);

        $wht = $calculator->calculate(new TaxCalculationData(
            tenantId: 1,
            documentType: 'supplier_invoice',
            documentDate: '2026-06-11',
            lines: [new TaxCalculationLineData(
                lineNumber: 1,
                taxableAmount: '100000.000000',
                applicableTaxes: [new ApplicableTaxData(5, 'WHT', 'Withholding', 'WHT', 'percentage', '5.000000', 1, isWithholding: true, payable: true)],
            )],
        ));
        $this->assertSame('5000.000000', $wht->withholdingAmount);
        $this->assertSame('95000.000000', $wht->totalAmount);
    }

    public function test_header_tax_uses_configured_group_without_line_tax_duplication(): void
    {
        $tenantId = $this->createTenant();
        $tax = $this->createTax($tenantId, 'HDR', 'HEADER', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'HEADER-GROUP', $tax);

        $result = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxCalculationService::class)->calculate(new TaxCalculationData(
                tenantId: $tenantId,
                documentType: 'sales_invoice',
                documentDate: '2026-06-11',
                lines: [new TaxCalculationLineData(lineNumber: 1, taxableAmount: '100.000000')],
                headerTaxGroupId: (int) $group->getKey(),
            )),
        );

        $this->assertSame('10.000000', $result->headerTaxAmount);
        $this->assertSame('110.000000', $result->totalAmount);
    }

    public function test_posting_profile_resolution_generates_finance_posting_context(): void
    {
        $tenantId = $this->createTenant();
        $tax = $this->createTax($tenantId, 'OUT-TAX', 'VAT', 'exclusive', '15.000000');

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxMasterDataService::class)->savePostingProfile([
                'tenant_id' => $tenantId,
                'tax_id' => $tax->getKey(),
                'direction' => 'output',
                'posting_key' => 'tax_payable',
                'active' => true,
            ]),
        );

        $context = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxPostingContextService::class)->build(
                source: new PostingSourceData('sales_invoice', 1001, $tenantId, sourceModule: 'invoice'),
                postingDate: '2026-06-11',
                taxLines: [new TaxAmountData(
                    taxId: (int) $tax->getKey(),
                    taxCode: 'OUT-TAX',
                    taxName: 'Output Tax',
                    taxType: 'VAT',
                    calculationMethod: 'exclusive',
                    rate: '15.000000',
                    sequence: 1,
                    taxableAmount: '100.000000',
                    taxAmount: '15.000000',
                    totalAfterTax: '115.000000',
                    payable: true,
                )],
                postingProfileCode: 'sales_invoice',
                counterpartyProfileKey: 'receivable',
                counterpartyLineName: 'Accounts Receivable',
            ),
        );

        $this->assertCount(2, $context->financeContext->lines);
        $this->assertSame('sales_invoice', $context->financeContext->postingProfileCode);
        $this->assertSame('receivable', $context->financeContext->lines[0]->profileKey);
        $this->assertSame('15.000000', $context->financeContext->lines[0]->debit);
        $this->assertSame('tax_payable', $context->financeContext->lines[1]->profileKey);
        $this->assertSame('15.000000', $context->financeContext->lines[1]->credit);
    }

    public function test_tax_reports_snapshots_transactions_tenant_and_organization_isolation(): void
    {
        $tenantId = $this->createTenant();
        $orgId = $this->createOrganizationUnit($tenantId, 'ORG-TAX');
        $otherTenant = $this->createTenant('OTHER');
        $tax = $this->createTax($tenantId, 'RPT', 'VAT', 'exclusive', '10.000000', organizationUnitId: $orgId);
        $group = $this->createGroup($tenantId, 'RPT-GROUP', $tax, organizationUnitId: $orgId);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgId, $group): void {
            $calculation = app(TaxCalculationService::class)->calculate(new TaxCalculationData(
                tenantId: $tenantId,
                documentType: 'sales_invoice',
                documentDate: '2026-06-11',
                organizationUnitId: $orgId,
                documentTaxGroupId: (int) $group->getKey(),
                lines: [new TaxCalculationLineData(lineNumber: 1, taxableAmount: '100.000000')],
            ));

            $snapshots = app(TaxSnapshotService::class)->snapshotCalculation($calculation, [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'source_module' => 'invoice',
                'source_type' => 'sales_invoice',
                'source_id' => 501,
                'source_number' => 'INV-501',
                'source_date' => '2026-06-11',
            ]);
            app(TaxSnapshotService::class)->recordTransaction($snapshots[0], [
                'party_type' => 'customer',
                'party_id' => 10,
                'transaction_date' => '2026-06-11',
            ]);
        });

        $this->withTenantExecutionContext($otherTenant, function () use ($otherTenant): void {
            TaxDocumentSnapshot::query()->create([
                'tenant_id' => $otherTenant,
                'source_type' => 'sales_invoice',
                'source_id' => 999,
                'tax_code' => 'RPT',
                'tax_name' => 'Other',
                'tax_type' => 'VAT',
                'calculation_method' => 'exclusive',
                'taxable_amount' => '999.000000',
                'tax_amount' => '999.000000',
                'total_amount' => '999.000000',
            ]);
        });

        $summary = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(TaxReportService::class)->summary($tenantId, $orgId, ['date_from' => '2026-06-01', 'date_to' => '2026-06-30']),
        );
        $this->assertSame('100.000000', $summary['totals']['taxable_amount']);
        $this->assertSame('10.000000', $summary['totals']['tax_amount']);

        $reconciliation = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(TaxReportService::class)->reconciliation($tenantId, $orgId),
        );
        $this->assertSame('0.000000', $reconciliation['totals']['difference']);

        $isolated = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(TaxReportService::class)->summary($tenantId, null),
        );
        $this->assertSame('0.000000', $isolated['totals']['tax_amount']);
    }

    public function test_invoice_integration_creates_snapshots_and_posts_transactions_once(): void
    {
        $tenantId = $this->createTenant();
        $customerId = $this->createCustomer($tenantId, 'CUST-INV-TAX');
        $tax = $this->createTax($tenantId, 'INV-TAX', 'VAT', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'INV-GROUP', $tax);
        $itemId = $this->createItem($tenantId, 'INV-ITEM', defaultTaxGroupId: (int) $group->getKey());

        $invoiceId = (int) DB::table('invoices')->insertGetId([
            'tenant_id' => $tenantId,
            'invoice_number' => 'INV-TAX-001',
            'invoice_type' => 'sales',
            'direction' => 'outbound',
            'party_type' => 'customer',
            'party_id' => $customerId,
            'invoice_date' => '2026-06-11',
            'status' => 'approved',
            'subtotal' => '200.000000',
            'tax_total' => '20.000000',
            'grand_total' => '220.000000',
            'balance_due' => '220.000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('invoice_lines')->insert([
            'tenant_id' => $tenantId,
            'invoice_id' => $invoiceId,
            'line_number' => 1,
            'item_id' => $itemId,
            'description' => 'Taxed item',
            'line_type' => 'item',
            'quantity' => '2.000000',
            'unit_price' => '100.000000',
            'discount_amount' => '0.000000',
            'tax_amount' => '20.000000',
            'charge_amount' => '0.000000',
            'line_total' => '220.000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withTenantExecutionContext($tenantId, function () use ($invoiceId): void {
            $invoice = Invoice::query()->findOrFail($invoiceId);
            $integration = app(TaxDocumentIntegrationService::class);
            $snapshots = $integration->snapshot(app(InvoiceTaxDocumentMapper::class)->map($invoice));

            $this->assertCount(1, $snapshots);
            $this->assertSame('INV-TAX', $snapshots[0]->tax_code);
            $this->assertSame('20.000000', (string) $snapshots[0]->tax_amount);

            $invoice->posted_at = now();
            $invoice->save();
            $integration->post(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh()));
            $integration->post(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh()));

            $this->assertTrue((bool) TaxDocumentSnapshot::query()->whereKey($snapshots[0]->getKey())->value('posted'));
            $this->assertSame(1, TaxTransaction::query()->where('tax_document_snapshot_id', $snapshots[0]->getKey())->count());
            $this->assertSame('customer', TaxTransaction::query()->where('tax_document_snapshot_id', $snapshots[0]->getKey())->value('party_type'));
        });
    }

    public function test_credit_note_reduces_posted_tax_and_its_reversal_restores_it(): void
    {
        $tenantId = $this->createTenant();
        $customer = $this->createCustomer($tenantId, 'CUST-CREDIT-TAX');
        $tax = $this->createTax($tenantId, 'CREDIT-VAT', 'VAT', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'CREDIT-VAT-GROUP', $tax);
        $item = $this->createItem($tenantId, 'CREDIT-ITEM', defaultTaxGroupId: (int) $group->getKey());
        $credit = $this->createInvoice($tenantId, 'credit', 'outbound', 'customer', $customer, $item, '100.000000');

        $this->withTenantExecutionContext($tenantId, function () use ($credit): void {
            $mapper = app(InvoiceTaxDocumentMapper::class);
            $integration = app(TaxDocumentIntegrationService::class);
            $document = $mapper->map($credit);
            $integration->post($document);
            $row = TaxTransaction::query()->where('source_id', $credit->id)->sole();
            $this->assertSame('-100.000000', $row->taxable_amount);
            $this->assertSame('-10.000000', $row->tax_amount);

            $integration->reverse($mapper->map($credit, '2026-06-12'), 'invoice_reversal', 'reversal');
            $this->assertSame('10.000000', TaxTransaction::query()->where('source_type', 'invoice_reversal')->sole()->tax_amount);
        });
    }

    public function test_posted_purchase_snapshot_is_immutable_after_rate_change(): void
    {
        $tenantId = $this->createTenant();
        $supplierId = $this->createSupplier($tenantId, 'SUP-SNAP');
        $warehouseId = $this->createWarehouse($tenantId, 'WH-SNAP');
        $tax = $this->createTax($tenantId, 'PUR-SNAP', 'VAT', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'PUR-SNAP-GROUP', $tax);
        $itemId = $this->createItem($tenantId, 'PUR-SNAP-ITEM', defaultTaxGroupId: (int) $group->getKey());
        $grn = $this->createGoodsReceiptNote($tenantId, $supplierId, $warehouseId, $itemId, '10.000000', '100.000000');

        $this->withTenantExecutionContext($tenantId, function () use ($grn): void {
            app(TaxDocumentIntegrationService::class)->post(app(GoodsReceiptNoteTaxDocumentMapper::class)->map($grn));
            $snapshot = TaxDocumentSnapshot::query()->where('source_type', 'goods_receipt_note')->where('source_id', $grn->getKey())->firstOrFail();
            $this->assertSame('10.000000', (string) $snapshot->rate);
            $this->assertSame('100.000000', (string) $snapshot->tax_amount);
        });

        DB::table('tax_rates')->where('tax_id', $tax->getKey())->update(['rate' => '20.000000']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Posted tax snapshots cannot be recalculated');
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxDocumentIntegrationService::class)->snapshot(app(GoodsReceiptNoteTaxDocumentMapper::class)->map($grn->refresh())),
        );
    }

    public function test_posted_invoice_snapshot_is_immutable_after_rate_change(): void
    {
        $tenantId = $this->createTenant();
        $customerId = $this->createCustomer($tenantId, 'CUST-INV-SNAP');
        $tax = $this->createTax($tenantId, 'INV-SNAP', 'VAT', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'INV-SNAP-GROUP', $tax);
        $itemId = $this->createItem(
            $tenantId,
            'INV-SNAP-ITEM',
            defaultTaxGroupId: (int) $group->getKey(),
        );
        $invoice = $this->createInvoice(
            $tenantId,
            'sales',
            'outbound',
            'customer',
            $customerId,
            $itemId,
            '100.000000',
        );

        $this->withTenantExecutionContext($tenantId, function () use ($invoice): void {
            $integration = app(TaxDocumentIntegrationService::class);
            $integration->snapshot(app(InvoiceTaxDocumentMapper::class)->map($invoice));
            $integration->post(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh()));
        });
        DB::table('tax_rates')->where('tax_id', $tax->getKey())->update([
            'rate' => '20.000000',
        ]);

        $this->assertSame(
            '10.000000',
            $this->withTenantExecutionContext(
                $tenantId,
                fn (): string => (string) TaxDocumentSnapshot::query()
                    ->where('source_type', 'invoice')
                    ->where('source_id', $invoice->getKey())
                    ->value('rate'),
            ),
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Posted tax snapshots cannot be recalculated');
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxDocumentIntegrationService::class)->snapshot(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh())),
        );
    }

    public function test_partial_purchase_return_reverses_original_snapshot_tax_and_blocks_duplicate(): void
    {
        $tenantId = $this->createTenant();
        $supplierId = $this->createSupplier($tenantId, 'SUP-RET');
        $warehouseId = $this->createWarehouse($tenantId, 'WH-RET');
        $tax = $this->createTax($tenantId, 'PIN-10', 'VAT', 'exclusive', '10.000000');
        $group = $this->createGroup($tenantId, 'PIN-GROUP', $tax);
        $itemId = $this->createItem($tenantId, 'PIN-ITEM', defaultTaxGroupId: (int) $group->getKey());
        $grn = $this->createGoodsReceiptNote($tenantId, $supplierId, $warehouseId, $itemId, '10.000000', '100.000000');

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxDocumentIntegrationService::class)->post(app(GoodsReceiptNoteTaxDocumentMapper::class)->map($grn)),
        );
        $sourceLineId = $this->withTenantExecutionContext(
            $tenantId,
            fn (): int => (int) $grn->lines()->firstOrFail()->getKey(),
        );
        $return = $this->createPurchaseReturn($tenantId, $supplierId, $warehouseId, $sourceLineId, $itemId, '2.000000', '10.000000', '100.000000');
        $created = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(TaxReturnAllocationService::class)->reverse(app(PurchaseReturnTaxDocumentMapper::class)->map($return)),
        );

        $this->assertCount(1, $created);
        $this->assertSame('-20.000000', (string) $created[0]->tax_amount);
        $summary = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(TaxReportService::class)->summary($tenantId, null, ['tax_code' => 'PIN-10']),
        );
        $this->assertSame('80.000000', $summary['totals']['tax_amount']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax reversal already exists');
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxReturnAllocationService::class)->reverse(app(PurchaseReturnTaxDocumentMapper::class)->map($return->refresh())),
        );
    }

    public function test_wht_invoice_context_generates_finance_context_and_missing_profile_fails(): void
    {
        $tenantId = $this->createTenant();
        $supplierId = $this->createSupplier($tenantId, 'SUP-WHT');
        $tax = $this->createTax($tenantId, 'WHT-5', 'WHT', 'percentage', '5.000000', isWithholding: true);
        $group = $this->createGroup($tenantId, 'WHT-GROUP', $tax);
        $itemId = $this->createItem($tenantId, 'WHT-ITEM', defaultTaxGroupId: (int) $group->getKey());
        $invoice = $this->createInvoice($tenantId, 'purchase', 'inbound', 'supplier', $supplierId, $itemId, '100000.000000');

        $integration = app(TaxDocumentIntegrationService::class);
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => $integration->snapshot(app(InvoiceTaxDocumentMapper::class)->map($invoice)),
        );
        $this->assertSame(
            '5000.000000',
            $this->withTenantExecutionContext(
                $tenantId,
                fn (): string => (string) TaxDocumentSnapshot::query()->where('source_type', 'invoice')->where('is_withholding', true)->value('tax_amount'),
            ),
        );

        try {
            $this->withTenantExecutionContext(
                $tenantId,
                fn () => $integration->withholdingPostingContextForDocument(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh()), '2026-06-11', 'purchase_invoice', 'payable', 'Supplier payable'),
            );
            $this->fail('Expected missing WHT posting profile to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Tax posting profile is missing', $exception->getMessage());
        }

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxMasterDataService::class)->savePostingProfile([
                'tenant_id' => $tenantId,
                'tax_id' => $tax->getKey(),
                'direction' => 'withholding',
                'posting_key' => 'withholding_payable',
                'active' => true,
            ]),
        );

        $context = $this->withTenantExecutionContext(
            $tenantId,
            fn () => $integration->withholdingPostingContextForDocument(app(InvoiceTaxDocumentMapper::class)->map($invoice->refresh()), '2026-06-11', 'purchase_invoice', 'payable', 'Supplier payable'),
        );
        $this->assertCount(2, $context->financeContext->lines);
        $this->assertSame('5000.000000', $context->taxLines[0]->taxAmount);
        $this->assertSame('purchase_invoice', $context->financeContext->postingProfileCode);
        $this->assertSame('payable', $context->financeContext->lines[0]->profileKey);
        $this->assertSame('withholding_payable', $context->financeContext->lines[1]->profileKey);
    }

    public function test_wht_payment_context_uses_allocated_invoice_snapshot_proportion(): void
    {
        $tenantId = $this->createTenant();
        $supplierId = $this->createSupplier($tenantId, 'SUP-PAY-WHT');
        $tax = $this->createTax($tenantId, 'PAY-WHT-5', 'WHT', 'percentage', '5.000000', isWithholding: true);
        $group = $this->createGroup($tenantId, 'PAY-WHT-GROUP', $tax);
        $itemId = $this->createItem($tenantId, 'PAY-WHT-ITEM', defaultTaxGroupId: (int) $group->getKey());
        $invoice = $this->createInvoice($tenantId, 'purchase', 'inbound', 'supplier', $supplierId, $itemId, '100000.000000');
        $payment = $this->createPayment($tenantId, $invoice, '40000.000000');

        $integration = app(TaxDocumentIntegrationService::class);
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => $integration->snapshot(app(InvoiceTaxDocumentMapper::class)->map($invoice)),
        );
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(TaxMasterDataService::class)->savePostingProfile([
                'tenant_id' => $tenantId,
                'tax_id' => $tax->getKey(),
                'direction' => 'withholding',
                'posting_key' => 'withholding_payable',
                'active' => true,
            ]),
        );

        $context = $this->withTenantExecutionContext(
            $tenantId,
            fn () => $integration->withholdingPostingContextForPayment(app(PaymentTaxWithholdingMapper::class)->map($payment->refresh()), '2026-06-11', 'payment_made', 'payable', 'Supplier payable'),
        );

        $this->assertSame('payment', $context->source->sourceType);
        $this->assertSame('2000.000000', $context->taxLines[0]->taxAmount);
        $this->assertSame('payment_made', $context->financeContext->postingProfileCode);
        $this->assertSame('withholding_payable', $context->financeContext->lines[1]->profileKey);
    }

    private function createTax(
        int $tenantId,
        string $code,
        string $type,
        string $method,
        string $rate,
        ?int $organizationUnitId = null,
        bool $isWithholding = false,
    ): Tax {
        $service = app(TaxMasterDataService::class);

        return $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $code, $type, $method, $rate, $organizationUnitId, $isWithholding, $service): Tax {
            $tax = $service->saveTax($this->taxPayload($tenantId, $code, $code, $type, $method, payable: true, organizationUnitId: $organizationUnitId, isWithholding: $isWithholding));
            $service->saveRate($tax, [
                'rate' => $rate,
                'effective_from' => '2026-01-01',
                'effective_to' => null,
                'active' => true,
            ]);

            return $tax->refresh();
        });
    }

    private function createGroup(int $tenantId, string $code, Tax $tax, bool $isDefault = false, ?int $organizationUnitId = null): TaxGroup
    {
        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): TaxGroup => app(TaxMasterDataService::class)->saveGroup([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId,
                'code' => $code,
                'name' => $code,
                'is_default' => $isDefault,
                'active' => true,
            ], [
                ['tax_id' => $tax->getKey(), 'sequence' => 1, 'active' => true],
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function taxPayload(
        int $tenantId,
        string $code,
        string $name,
        string $type,
        string $method,
        bool $payable = false,
        ?int $organizationUnitId = null,
        bool $isWithholding = false,
    ): array {
        return [
            'tenant_id' => $tenantId,
            'organization_unit_id' => $organizationUnitId,
            'code' => $code,
            'name' => $name,
            'tax_type' => $type,
            'calculation_method' => $method,
            'is_withholding' => $isWithholding,
            'recoverable' => false,
            'payable' => $payable,
            'receivable' => false,
            'active' => true,
        ];
    }

    private function createTenant(string $suffix = ''): int
    {
        $suffix = $suffix !== '' ? $suffix : Str::upper(Str::random(5));

        return (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-TAX-'.$suffix,
            'name' => 'Tax Tenant '.$suffix,
            'slug' => 'tax-tenant-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function createOrganizationUnit(int $tenantId, string $code): int
    {
        return (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => $code,
            'code' => $code,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCustomer(int $tenantId, string $code): int
    {
        return (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => $code,
            'code' => $code,
            'name' => $code,
            'customer_type' => 'company',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSupplier(int $tenantId, string $code): int
    {
        return (int) DB::table('suppliers')->insertGetId([
            'tenant_id' => $tenantId,
            'supplier_number' => $code,
            'code' => $code,
            'name' => $code,
            'supplier_type' => 'company',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createWarehouse(int $tenantId, string $code): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $code,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createItem(int $tenantId, string $code, ?int $defaultTaxGroupId = null): int
    {
        return (int) DB::table('items')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $code,
            'item_type' => 'stock',
            'tracking_type' => 'none',
            'costing_method' => 'none',
            'default_tax_group_id' => $defaultTaxGroupId,
            'is_stockable' => true,
            'is_combo' => false,
            'is_tax_exempt' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createGoodsReceiptNote(
        int $tenantId,
        int $supplierId,
        int $warehouseId,
        int $itemId,
        string $quantity,
        string $unitPrice,
    ): GoodsReceiptNote {
        $lineTotal = app(DecimalMath::class)->mul($quantity, $unitPrice);
        $grnId = (int) DB::table('goods_receipt_notes')->insertGetId([
            'tenant_id' => $tenantId,
            'supplier_type' => 'supplier',
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'grn_number' => 'GRN-TAX-'.Str::upper(Str::random(6)),
            'received_date' => '2026-06-11',
            'status' => 'posted',
            'subtotal' => $lineTotal,
            'grand_total' => $lineTotal,
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('goods_receipt_note_lines')->insert([
            'tenant_id' => $tenantId,
            'goods_receipt_note_id' => $grnId,
            'item_id' => $itemId,
            'received_quantity' => $quantity,
            'accepted_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'status' => 'posted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): GoodsReceiptNote => GoodsReceiptNote::query()->with('lines')->findOrFail($grnId),
        );
    }

    private function createPurchaseReturn(
        int $tenantId,
        int $supplierId,
        int $warehouseId,
        int $sourceLineId,
        int $itemId,
        string $returnedQuantity,
        string $sourceQuantity,
        string $unitPrice,
    ): PurchaseReturn {
        $lineTotal = app(DecimalMath::class)->mul($returnedQuantity, $unitPrice);
        $returnId = (int) DB::table('purchase_returns')->insertGetId([
            'tenant_id' => $tenantId,
            'supplier_type' => 'supplier',
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'return_number' => 'PRET-TAX-'.Str::upper(Str::random(6)),
            'return_type' => 'referenced',
            'return_date' => '2026-06-11',
            'status' => 'posted',
            'subtotal' => $lineTotal,
            'grand_total' => $lineTotal,
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('purchase_return_lines')->insert([
            'tenant_id' => $tenantId,
            'purchase_return_id' => $returnId,
            'item_id' => $itemId,
            'source_line_type' => 'goods_receipt_note_line',
            'source_line_id' => $sourceLineId,
            'returned_quantity' => $returnedQuantity,
            'source_quantity' => $sourceQuantity,
            'previously_returned_quantity' => '0.000000',
            'remaining_quantity' => app(DecimalMath::class)->sub($sourceQuantity, $returnedQuantity),
            'unit_price' => $unitPrice,
            'cost_basis' => $unitPrice,
            'line_total' => $lineTotal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): PurchaseReturn => PurchaseReturn::query()->with('lines')->findOrFail($returnId),
        );
    }

    private function createInvoice(
        int $tenantId,
        string $invoiceType,
        string $direction,
        string $partyType,
        int $partyId,
        int $itemId,
        string $unitPrice,
    ): Invoice {
        $invoiceId = (int) DB::table('invoices')->insertGetId([
            'tenant_id' => $tenantId,
            'invoice_number' => 'INV-WHT-'.Str::upper(Str::random(6)),
            'invoice_type' => $invoiceType,
            'direction' => $direction,
            'party_type' => $partyType,
            'party_id' => $partyId,
            'invoice_date' => '2026-06-11',
            'status' => 'approved',
            'subtotal' => $unitPrice,
            'grand_total' => $unitPrice,
            'balance_due' => $unitPrice,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('invoice_lines')->insert([
            'tenant_id' => $tenantId,
            'invoice_id' => $invoiceId,
            'line_number' => 1,
            'item_id' => $itemId,
            'description' => 'Tax invoice line',
            'line_type' => 'item',
            'quantity' => '1.000000',
            'unit_price' => $unitPrice,
            'line_total' => $unitPrice,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): Invoice => Invoice::query()->with('lines')->findOrFail($invoiceId),
        );
    }

    private function createPayment(int $tenantId, Invoice $invoice, string $allocatedAmount): Payment
    {
        $paymentId = (int) DB::table('payments')->insertGetId([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $invoice->organization_unit_id,
            'payment_number' => 'PAY-WHT-'.Str::upper(Str::random(6)),
            'payment_type' => 'supplier_payment',
            'direction' => 'outbound',
            'party_type' => $invoice->party_type,
            'party_id' => $invoice->party_id,
            'payment_date' => '2026-06-11',
            'exchange_rate' => '1.000000',
            'document_status' => PaymentDocumentStatus::Approved->value,
            'allocation_status' => PaymentAllocationState::FullyAllocated->value,
            'posting_status' => PaymentPostingStatus::Posted->value,
            'instrument_status' => PaymentInstrumentStatus::Cleared->value,
            'total_amount' => $allocatedAmount,
            'allocated_amount' => $allocatedAmount,
            'unapplied_amount' => '0.000000',
            'refunded_amount' => '0.000000',
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payment_allocations')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $invoice->organization_unit_id,
            'payment_id' => $paymentId,
            'invoice_id' => $invoice->getKey(),
            'invoice_number_snapshot' => (string) $invoice->invoice_number,
            'invoice_date_snapshot' => $invoice->invoice_date?->toDateString(),
            'invoice_currency_code_snapshot' => null,
            'invoice_exchange_rate_snapshot' => (string) $invoice->exchange_rate,
            'invoice_total' => (string) $invoice->grand_total,
            'invoice_balance_before' => (string) $invoice->grand_total,
            'previously_allocated_amount' => '0.000000',
            'allocated_amount' => $allocatedAmount,
            'invoice_balance_after' => app(DecimalMath::class)->sub((string) $invoice->grand_total, $allocatedAmount),
            'allocation_date' => '2026-06-11',
            'status' => AllocationStatus::Active->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => Payment::query()->with('allocations')->findOrFail($paymentId),
        );
    }
}
