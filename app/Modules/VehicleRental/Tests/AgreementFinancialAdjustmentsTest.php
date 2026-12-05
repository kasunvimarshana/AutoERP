<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\DTOs\InvoiceSourceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceSource;
use Modules\Invoice\Services\InvoiceBalanceService;
use Modules\Invoice\Services\InvoiceBalanceUpdater;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Models\PaymentMethod;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Services\AgreementFinancialSummaryService;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\DepositReceipts;
use Modules\VehicleRental\Services\LesseeOutstandingReportService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalChargeDocuments;
use Modules\VehicleRental\Services\RentalExpenseService;
use Modules\VehicleRental\Services\RentalInvoiceQuery;
use Tests\Support\FinancePostingFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class AgreementFinancialAdjustmentsTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental';

    public function test_agreement_financial_summary_aggregates_financial_movements(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $documents = app(RentalChargeDocuments::class);

            // 1. Issue an adjustment Credit Note
            $creditNote = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $customerAg,
                'credit_note',
                '2500.000000',
                'Breakdown downtime rebate',
                [
                    'invoice_date' => '2026-09-15',
                    'exchange_rate' => '1.000000',
                    'expected_version' => $customerAg->row_version,
                ],
            );

            // 2. Issue an adjustment Debit Note
            $debitNote = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $customerAg,
                'debit_note',
                '5000.000000',
                'Damage repair recharge',
                [
                    'invoice_date' => '2026-09-16',
                    'exchange_rate' => '1.000000',
                    'expected_version' => $customerAg->row_version,
                ],
            );

            $summaryService = app(AgreementFinancialSummaryService::class);
            $result = $summaryService->generate(AgreementKind::Customer, $context, $customerAg->id);

            $this->assertSame($customerAg->reference, $result['agreement']['reference']);
            $this->assertCount(2, $result['documents']);

            $this->assertSame('2500.000000', $result['summary']['total_unposted_credits']);
            $this->assertSame('5000.000000', $result['summary']['total_unposted_charges']);
            $this->assertSame('0.000000', $result['summary']['total_credit_notes']);
            $this->assertSame('0.000000', $result['summary']['total_unallocated_credit']);
            $this->assertSame('0.000000', $result['summary']['total_debit_notes']);
            $this->assertSame('0.000000', $result['summary']['total_invoiced']);
            $this->assertSame('0.000000', $result['summary']['total_remaining_balance']);

            // Post invoices to enable settlement
            $statuses = app(InvoiceStatusService::class);
            if ($debitNote->status === InvoiceStatus::Draft) {
                $debitNote = $statuses->transition($debitNote, InvoiceStatus::Approved, $context->actorId);
            }
            $approved = $summaryService->generate(AgreementKind::Customer, $context, $customerAg->id);
            $this->assertSame('5000.000000', $approved['summary']['total_unposted_charges']);
            $this->assertSame('0.000000', $approved['summary']['total_remaining_balance']);
            if ($debitNote->status === InvoiceStatus::Approved) {
                $debitNote = $statuses->transition($debitNote, InvoiceStatus::Posted, $context->actorId);
            }
            if ($creditNote->status === InvoiceStatus::Draft) {
                $creditNote = $statuses->transition($creditNote, InvoiceStatus::Approved, $context->actorId);
            }
            if ($creditNote->status === InvoiceStatus::Approved) {
                $creditNote = $statuses->transition($creditNote, InvoiceStatus::Posted, $context->actorId);
            }

            // Allocate the 2500 credit note against the 5000 debit note
            $balanceUpdater = app(InvoiceBalanceUpdater::class);
            $balanceUpdater->allocateCredit($debitNote, 'credit_note', $creditNote->id, '2500.000000');

            // Verify credit note balance is now $0 and Paid
            $creditNote->refresh()->load('balance');
            $this->assertSame('0.000000', (string) $creditNote->balance->remaining_amount);
            $this->assertSame('2500.000000', (string) $creditNote->balance->credit_allocated_amount);

            // Verify financial summary now reports $0 unallocated credit and exact non-doubled credit allocated!
            $afterAllocation = $summaryService->generate(AgreementKind::Customer, $context, $customerAg->id);
            $this->assertSame('2500.000000', $afterAllocation['summary']['total_credit_notes']);
            $this->assertSame('0.000000', $afterAllocation['summary']['total_unallocated_credit']);
            $this->assertSame('2500.000000', $afterAllocation['summary']['total_credit_allocated']);
            $this->assertSame('2500.000000', $afterAllocation['summary']['total_remaining_balance']);
            $this->assertSame('2500.000000', $afterAllocation['summary']['net_account_balance']);
        });
    }

    public function test_financial_adjustment_api_endpoints_for_customer_and_owner(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        $ownerData['reference'] = 'AG-OWN-TEST';

        // 1. Setup Customer and Owner agreements
        [$customerAgId, $customerVer, $ownerAgId, $ownerVer] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): array {
            $agreements = app(AgreementService::class);
            $c = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $c = $agreements->change(AgreementKind::Customer, $context, $c->id, $c->row_version, AgreementAction::Activate);

            $o = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $o = $agreements->change(AgreementKind::Owner, $context, $o->id, $o->row_version, AgreementAction::Activate);

            return [$c->id, $c->row_version, $o->id, $o->row_version];
        });

        $creditPath = self::ROOT.'/customer/agreements/'.$customerAgId.'/financial-adjustments';
        $creditInput = [
            'expected_version' => $customerVer,
            'adjustment_type' => 'credit_note',
            'amount' => '3500.000000',
            'reason' => 'Customer rebate',
            'invoice_date' => '2026-09-12',
            'exchange_rate' => '1.000000',
            'idempotency_key' => 'retry-credit-adjustment',
        ];
        $creditResp = $this->postJson($creditPath, $creditInput)->assertCreated();

        $this->assertSame(InvoiceType::Credit->value, $creditResp->json('data.invoice_type'));
        $this->assertSame('3500.000000', $creditResp->json('data.grand_total'));
        $this->postJson($creditPath, $creditInput)
            ->assertCreated()->assertExactJson($creditResp->json());
        $this->postJson($creditPath, array_replace($creditInput, ['amount' => '3501']))
            ->assertUnprocessable();

        // 3. Post Debit Note to owner agreement via HTTP
        $debitResp = $this->postJson(self::ROOT.'/owner/agreements/'.$ownerAgId.'/financial-adjustments', [
            'expected_version' => $ownerVer,
            'adjustment_type' => 'debit_note',
            'amount' => '4200.000000',
            'reason' => 'Owner maintenance chargeback',
            'invoice_date' => '2026-09-14',
            'exchange_rate' => '1.000000',
        ])->assertCreated();

        $this->assertSame(InvoiceType::Debit->value, $debitResp->json('data.invoice_type'));
        $this->assertSame('4200.000000', $debitResp->json('data.grand_total'));

        // 4. Get Financial Summary via HTTP
        $this->getJson(self::ROOT.'/customer/agreements/'.$customerAgId.'/financial-summary')
            ->assertOk()
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.documents.0.document_title', 'Credit Note')
            ->assertJsonPath('data.can_apply_credit', false)
            ->assertJsonPath('data.payment_capabilities.allocate', false)
            ->assertJsonPath('data.summary.total_credit_notes', '0.000000')
            ->assertJsonPath('data.summary.total_unposted_credits', '3500.000000');

        $this->postJson(self::ROOT.'/owner/agreements/'.$ownerAgId.'/financial-adjustments', [
            'expected_version' => $ownerVer,
            'adjustment_type' => 'debit_note',
            'amount' => '4200.000000',
            'reason' => 'Invalid debit target and future date',
            'invoice_date' => '2099-09-14',
            'exchange_rate' => '1.000000',
            'target_invoice_id' => $debitResp->json('data.id'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['invoice_date', 'target_invoice_id']);
    }

    public function test_agreement_links_require_the_source_identity_and_organization(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $otherUnit = OrganizationUnitFixture::create([
            'tenant_id' => $context->tenantId,
            'code' => 'OTHER',
            'name' => 'Other unit',
        ]);
        [$originalId, $otherId, $creditId] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $otherUnit): array {
            $agreements = app(AgreementService::class);
            $original = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $original = $agreements->change(AgreementKind::Customer, $context, $original->id, $original->row_version, AgreementAction::Activate);
            $other = $agreements->create(AgreementKind::Customer, $context, array_replace($customerData, ['reference' => 'AG-OTHER-RENTAL']));
            $credit = app(RentalChargeDocuments::class)->issueAdjustment(
                AgreementKind::Customer, $context, $original, 'credit_note', '100', 'Original agreement credit',
                ['invoice_date' => '2026-09-15', 'exchange_rate' => '1'],
            );

            foreach ([
                [RentalInvoiceQuery::CUSTOMER_CYCLE_CHART, $context->organizationUnitId, $other->reference, $other->id],
                ['vehicle_rental_legacy_charge', $otherUnit, $other->reference, $other->id],
                ['vehicle_rental_legacy_charge', $otherUnit, 'OTHER-UNIT-SOURCE', $original->id],
            ] as [$type, $unit, $reference, $sourceId]) {
                (new InvoiceSource)->forceFill([
                    'tenant_id' => $context->tenantId,
                    'organization_unit_id' => $unit,
                    'invoice_id' => $credit->id,
                    'source_type' => $type,
                    'source_id' => $sourceId,
                    'source_document_number' => $reference,
                ])->save();
            }

            return [$original->id, $other->id, $credit->id];
        });

        $this->getJson(self::ROOT."/customer/agreements/{$originalId}/financial-summary")
            ->assertOk()->assertJsonCount(1, 'data.documents')->assertJsonPath('data.documents.0.id', $creditId);
        $this->getJson(self::ROOT."/customer/agreements/{$otherId}/financial-summary")
            ->assertOk()->assertJsonCount(0, 'data.documents');
        $this->getJson(self::ROOT."/billing/documents/{$creditId}")
            ->assertOk()->assertJsonPath('data.agreement.id', $originalId);
        $this->getJson(self::ROOT.'/billing/documents?search=OTHER-UNIT-SOURCE')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unlink_cancelled_invoice_from_expense_allocation(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        [$allocId, $customerAgVer, $invoiceId] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): array {
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $service = app(RentalExpenseService::class);
            $expense = $service->create([
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Toll->value,
                'expense_date' => '2026-09-18',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '800.000000',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $submitted = $service->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $approved = $service->transition($submitted, RentalExpenseStatus::Approved, $submitted->row_version, $context->actorId);
            $allocated = $service->transition($approved, RentalExpenseStatus::Allocated, $approved->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $customerAg->id,
                    'net_amount' => '800.000000',
                ],
            ]);

            $alloc = $allocated->allocations->first();
            $invoice = $service->billAllocation($alloc, $context, [
                'expected_allocation_version' => $alloc->row_version,
                'expected_agreement_version' => $customerAg->row_version,
                'invoice_date' => '2026-09-19',
                'exchange_rate' => '1.000000',
            ]);

            return [$alloc->id, $customerAg->row_version, $invoice->id];
        });

        // 1. Try to unlink while invoice is active - should fail with 409
        $this->postJson(self::ROOT.'/expenses/allocations/'.$allocId.'/unlink-invoice', ['expected_allocation_version' => 2])
            ->assertStatus(409);

        // 2. Cancel invoice in invoice module
        $this->withTenantExecutionContext($context->tenantId, function () use ($invoiceId, $context): void {
            $invoice = Invoice::query()->findOrFail($invoiceId);
            $cancelled = app(InvoiceStatusService::class)->transitionIfVersion(
                $invoice,
                InvoiceStatus::Cancelled,
                $invoice->row_version,
                $context->actorId,
                'Cancelled for test'
            );
            app(InvoiceBalanceService::class)->cancel($cancelled);
        });

        // 3. Now unlink succeeds
        $this->postJson(self::ROOT.'/expenses/allocations/'.$allocId.'/unlink-invoice', ['expected_allocation_version' => 2])
            ->assertConflict();
        $unlinkResp = $this->postJson(self::ROOT.'/expenses/allocations/'.$allocId.'/unlink-invoice', ['expected_allocation_version' => 3])
            ->assertOk();

        $this->assertNull($unlinkResp->json('invoice_id'));
    }

    public function test_financial_adjustment_with_target_invoice_extinguishes_target_invoice_balance(): void
    {
        [$context, $customerData] = $this->fixture();
        $this->grant($context, [...array_keys(RentalAuthorization::descriptions()), InvoicePermission::APPROVE, InvoicePermission::POST]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms']['base_rate'] = '30000.000000';
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            // Create and post an invoice with 10,000 balance
            $documents = app(RentalChargeDocuments::class);
            $invService = app(InvoiceCreationService::class);
            $invFactory = app(TaxedSourceInvoiceFactory::class);
            $statusService = app(InvoiceStatusService::class);

            $source = new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                currencyId: $customerAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $customerAg->customer_id,
                createdBy: $context->actorId,
                notes: 'Target test invoice',
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Rental Line',
                        quantity: '1.000000',
                        unitPrice: '10000.000000',
                        lineType: InvoiceLineType::Charge,
                        sourceLineType: 'vehicle_rental_legacy_charge',
                        sourceLineId: 1,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_legacy_charge',
                        sourceId: 1,
                        sourceDocumentNumber: $customerAg->reference,
                        sourceDocumentDate: '2026-09-01',
                        sourceSubtotal: '10000.000000',
                        sourceGrandTotal: '10000.000000',
                    ),
                ],
                sourceLines: [
                    new InvoiceSourceLineData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_legacy_charge',
                        sourceId: 1,
                        sourceLineType: 'vehicle_rental_legacy_charge',
                        sourceLineId: 1,
                        sourceQuantity: '1.000000',
                        invoicedQuantity: '1.000000',
                        sourceUnitPrice: '10000.000000',
                        sourceLineTotal: '10000.000000',
                        invoicedLineTotal: '10000.000000',
                    ),
                ],
            );

            $targetInv = $invService->create($invFactory->prepare(
                $source,
                FinancePostingProfileCode::CustomerRentalInvoice,
                FinanceAccountRoleCode::RentalRevenue,
            ));
            $targetInv = $statusService->transition($targetInv, InvoiceStatus::Approved, $context->actorId);
            $targetInv = $statusService->transition($targetInv, InvoiceStatus::Posted, $context->actorId);

            $this->assertEqualsWithDelta(10000.0, (float) $targetInv->balance->remaining_amount, 0.01);

            // Issue credit note adjustment of 4,000 targeting targetInv
            $creditNote = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $customerAg,
                'credit_note',
                '4000.000000',
                'Goodwill discount against invoice',
                [
                    'invoice_date' => '2026-09-15',
                    'exchange_rate' => '1.000000',
                    'expected_version' => $customerAg->row_version,
                    'target_invoice_id' => $targetInv->id,
                ],
            );

            // Verify target invoice balance extinguished by 4,000 (now 6,000)
            $targetInv->refresh();
            $this->assertEqualsWithDelta(6000.0, (float) $targetInv->balance->remaining_amount, 0.01);
            $this->assertSame(InvoiceStatus::Paid, $creditNote->status);
            $this->assertSame('0.000000', $creditNote->balance_due);
            $this->assertSame('4000.000000', $creditNote->credit_total);

            // Verify adjustment references the target invoice
            $adj = AgreementAdjustment::query()->where('customer_agreement_id', $customerAg->id)->first();
            $this->assertSame($targetInv->id, (int) $adj->invoice_id);

            $this->travelTo(now()->setDate(2026, 9, 30), function () use ($context, $customerAg): void {
                $aging = app(LesseeOutstandingReportService::class);
                $before = $aging->generate($context, ['agreement_id' => $customerAg->id, 'as_of_date' => '2026-09-14']);
                $after = $aging->generate($context, ['agreement_id' => $customerAg->id, 'as_of_date' => '2026-09-15']);
                $this->assertSame('10000.00', $before['groups'][0]['invoices'][0]['balance_amount']);
                $this->assertSame('6000.00', $after['groups'][0]['invoices'][0]['balance_amount']);
            });
        });
    }

    public function test_security_deposit_allocation_against_outstanding_invoice(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            [
                PaymentPermission::PAYMENTS_CREATE,
                PaymentPermission::PAYMENTS_ALLOCATE,
                PaymentPermission::PAYMENTS_SUBMIT,
                PaymentPermission::PAYMENTS_APPROVE,
                PaymentPermission::PAYMENTS_POST,
                PaymentPermission::PAYMENTS_VIEW,
                PaymentPermission::PAYMENTS_BACKDATE_CASH,
            ]
        );
        [$context, $customerData, $ownerData] = $this->loginFixture($perms, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE, TenantFeature::PAYMENT]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms']['base_rate'] = '30000.000000';
            $customerData['terms']['deposit_requirement'] = '20000.000000';
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            // 1. Receive deposit of 20,000
            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH',
                'name' => 'Cash Payment',
                'method_type' => PaymentMethodType::Cash,
                'direction_allowed' => 'both',
                'requires_reference' => false,
                'requires_instrument_details' => false,
                'is_active' => true,
            ]);

            $depositService = app(DepositReceipts::class);
            $payment = $depositService->receive($context, $customerAg->id, (int) $customerAg->row_version, 'DEP-IDEM-01', [
                'payment_date' => '2026-09-01',
                'exchange_rate' => '1.000000',
                'notes' => 'Initial deposit',
            ], [
                new PaymentLineData(
                    amount: '20000.000000',
                    paymentMethodId: $method->id,
                ),
            ]);

            // 2. Create and post invoice with 15,000 balance
            $invService = app(InvoiceCreationService::class);
            $invFactory = app(TaxedSourceInvoiceFactory::class);
            $statusService = app(InvoiceStatusService::class);

            $source = new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                currencyId: $customerAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $customerAg->customer_id,
                createdBy: $context->actorId,
                notes: 'Rental invoice for deposit application',
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Rental Charge',
                        quantity: '1.000000',
                        unitPrice: '15000.000000',
                        lineType: InvoiceLineType::Charge,
                        sourceLineType: 'vehicle_rental_legacy_charge',
                        sourceLineId: 2,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_legacy_charge',
                        sourceId: 2,
                        sourceDocumentNumber: $customerAg->reference,
                        sourceDocumentDate: '2026-09-01',
                        sourceSubtotal: '15000.000000',
                        sourceGrandTotal: '15000.000000',
                    ),
                ],
                sourceLines: [
                    new InvoiceSourceLineData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_legacy_charge',
                        sourceId: 2,
                        sourceLineType: 'vehicle_rental_legacy_charge',
                        sourceLineId: 2,
                        sourceQuantity: '1.000000',
                        invoicedQuantity: '1.000000',
                        sourceUnitPrice: '15000.000000',
                        sourceLineTotal: '15000.000000',
                        invoicedLineTotal: '15000.000000',
                    ),
                ],
            );

            $inv = $invService->create($invFactory->prepare(
                $source,
                FinancePostingProfileCode::CustomerRentalInvoice,
                FinanceAccountRoleCode::RentalRevenue,
            ));
            $inv = $statusService->transition($inv, InvoiceStatus::Approved, $context->actorId);
            $inv = $statusService->transition($inv, InvoiceStatus::Posted, $context->actorId);

            // 3. Allocate 10,000 of deposit against the invoice
            $allocatedPayment = $depositService->allocateDeposit(
                $context,
                $customerAg->id,
                $payment->id,
                $inv->id,
                '10000.000000',
                '2026-09-02',
                (int) $payment->row_version,
            );

            $this->assertEqualsWithDelta(10000.0, (float) $allocatedPayment->allocated_amount, 0.01);
            $inv->refresh();
            $this->assertEqualsWithDelta(5000.0, (float) $inv->balance->remaining_amount, 0.01);

            // 4. Over-allocation attempt (e.g. 15,000 when invoice balance is 5,000) must fail
            $this->expectException(ValidationException::class);
            $depositService->allocateDeposit(
                $context,
                $customerAg->id,
                $payment->id,
                $inv->id,
                '15000.000000',
                '2026-09-02',
                (int) $allocatedPayment->row_version,
            );
        });
    }
}
