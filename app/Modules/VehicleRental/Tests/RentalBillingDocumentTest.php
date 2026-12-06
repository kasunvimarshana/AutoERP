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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceAdjustmentData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceBalanceUpdater;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoicePostingPlanFactory;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Supplier\Models\Supplier;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\BillingFinalizationMode;
use Modules\VehicleRental\Enums\DriverIdentitySource;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\BaseRentBilling;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalChargeDocuments;
use Modules\VehicleRental\Services\RentalPaymentService;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\CurrencyFixture;
use Tests\Support\FinancePostingFixture;
use Tests\TestCase;

final class RentalBillingDocumentTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_signed_rental_templates_show_only_their_own_charges_and_posted_payments(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 20)->setTime(12, 0));
        [$context, $customerData, $ownerData] = $this->loginFixture([
            ...array_keys(RentalAuthorization::descriptions()),
            ...array_keys(PaymentPermission::descriptions()),
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ], [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE, TenantFeature::PAYMENT]);

        [$customerInvoice, $ownerBill, $receipt, $disbursement, $credit, $cycleId, $draft, $customerAgreementId, $legacyDeposit] = $this->withTenantExecutionContext(
            $context->tenantId,
            function () use ($context, $customerData, $ownerData): array {
                FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
                FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
                FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);
                FinancePostingFixture::seedSupplierPaymentProfiles($context->tenantId, $context->organizationUnitId);
                $method = PaymentMethod::query()->create([
                    'tenant_id' => $context->tenantId,
                    'code' => 'CASH-RENTAL',
                    'name' => 'Cash',
                    'method_type' => 'cash',
                    'direction_allowed' => 'both',
                    'requires_reference' => false,
                    'is_active' => true,
                ]);
                $agreements = app(AgreementService::class);
                $customer = $agreements->create(AgreementKind::Customer, $context, array_replace($customerData, [
                    'reference' => 'PRINT-CUSTOMER-AGREEMENT',
                    'starts_on' => '2026-09-01',
                    'terms' => ['base_rate' => '30000', 'included_km' => '100', 'excess_km_rate' => '10',
                        'normal_ot_rate' => '60', 'double_ot_rate' => '6', 'triple_ot_rate' => '8', 'night_out_rate' => '25'],
                ]));
                $customer = $agreements->change(AgreementKind::Customer, $context, $customer->id, $customer->row_version, AgreementAction::Activate);
                $owner = $agreements->create(AgreementKind::Owner, $context, array_replace($ownerData, [
                    'reference' => 'PRINT-OWNER-AGREEMENT',
                    'starts_on' => '2026-09-01',
                    'terms' => ['base_rate' => '20000', 'driver_rate' => '1000', 'included_km' => '100', 'excess_km_rate' => '2',
                        'normal_ot_rate' => '60', 'double_ot_rate' => '12', 'triple_ot_rate' => '18', 'night_out_rate' => '15'],
                ]));
                $owner = $agreements->change(AgreementKind::Owner, $context, $owner->id, $owner->row_version, AgreementAction::Activate);

                $uses = app(VehicleUseService::class);
                $use = $uses->plan($context, $customer->id, $customer->row_version, [
                    'vehicle_id' => $ownerData['vehicle_id'], 'owner_agreement_id' => $owner->id,
                    'starts_at' => '2026-09-05T08:00:00+00:00', 'ends_at' => '2026-09-06T18:00:00+00:00',
                ]);
                $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                    'occurred_at' => '2026-09-05T08:00:00+00:00', 'odometer' => '10000', 'reason' => 'Collected',
                ]);
                $charts = app(RunningChartService::class);
                $chart = $charts->create($context, $use->id, $use->row_version, [
                    'reference' => 'SHARED-PRINT-CHART', 'starts_at' => '2026-09-05T08:00:00+00:00', 'ends_at' => '2026-09-06T18:00:00+00:00',
                    'entry_type' => 'combined', 'commercial_km' => '130', 'normal_ot_minutes' => 5,
                    'double_ot_minutes' => 120, 'triple_ot_minutes' => 30, 'night_outs' => 1,
                    'driver_observation' => 'Internal driver follow-up',
                ]);
                $chart = $charts->change($context, $chart->id, $chart->row_version, RunningChartAction::Finalize);
                $customer->refresh();

                $invoicing = app(TwoStageInvoicingService::class);
                $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $customer->id, [
                    'period_from' => '2026-09-01',
                    'period_until' => '2026-09-30',
                    'issue_initial_invoice' => false,
                    'billing_mode' => 'with_running_chart',
                    'finalization_mode' => 'consolidated_revision',
                ]);
                $cycle = $invoicing->attachRunningCharts($context, $cycle->id, [$chart->id], $cycle->row_version);
                $attachment = $cycle->charts->sole();
                $this->assertNull($attachment->driver_name_snapshot);
                $attachment->driver_name_snapshot = $chart->driver_observation;
                $attachment->save();
                $review = $invoicing->previewFinalStage($context, $cycle->id);
                $this->assertSame('5.000000', $review['driver_attributions'][0]['normal_ot_amount']);
                $this->assertSame('21.000000', $review['vehicle_attributions'][0]['allocated_ot_amount']);
                foreach ([
                    ['item_type' => 'addition', 'category' => 'driver_allowance', 'description' => 'Customer driver service', 'quantity' => '64', 'unit_rate' => '9.375'],
                    ['item_type' => 'deduction', 'category' => 'goodwill_discount', 'description' => 'Customer service discount', 'unit_rate' => '200'],
                    ['item_type' => 'addition', 'category' => 'other', 'description' => 'Additional service fee', 'unit_rate' => '0.001234'],
                ] as $item) {
                    $invoicing->addItem($context, $cycle->id, $item, $cycle->row_version);
                    $cycle->refresh();
                }
                $dates = ['invoice_date' => '2026-09-30', 'due_date' => '2026-10-15'];
                $review = $invoicing->previewFinalStage($context, $cycle->id, documentOptions: $dates);
                $customerInvoice = $invoicing->finalize($context, $cycle->id, $dates + [
                    'preview_token' => $review['preview_token'],
                    'document_preview_token' => $review['document_preview_token'],
                ], $cycle->row_version)->finalInvoice;
                $this->assertSame($review['document_preview']['grand_total'], $customerInvoice->grand_total);

                (new AgreementAdjustment)->forceFill([
                    'tenant_id' => $context->tenantId,
                    'organization_unit_id' => $context->organizationUnitId,
                    'owner_agreement_id' => $owner->id,
                    'adjustment_type' => AgreementAdjustmentType::CreditNote,
                    'category' => AgreementAdjustmentCategory::CommercialRebate,
                    'status' => AgreementAdjustmentStatus::Authorized,
                    'amount' => '57.350000',
                    'original_amount' => '57.350000',
                    'reason' => 'Agreed owner rebate',
                    'actor_id' => $context->actorId,
                    'authorized_at' => now(),
                    'authorized_by_user_id' => $context->actorId,
                ])->save();
                $ownerBill = app(OwnerSettlementBillingService::class)->generateOwnerSettlementBill($context, $owner->id, [
                    'start_date' => '2026-09-01',
                    'end_date' => '2026-09-30',
                    'invoice_date' => '2026-09-30',
                    'wht_rate' => '5',
                ]);
                $posting = app(InvoiceStatusService::class);
                foreach ([$customerInvoice, $ownerBill] as $invoice) {
                    $approved = $posting->transition($invoice, InvoiceStatus::Approved, $context->actorId);
                    $posting->transition($approved, InvoiceStatus::Posted, $context->actorId);
                }
                $payments = app(RentalPaymentService::class);
                $input = ['payment_date' => '2026-09-30', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the September register.'];
                $receipt = $payments->recordCustomerReceipt(
                    $context, $customer->id, $customer->row_version, $input + ['reference_number' => 'CUSTOMER-PAYMENT'],
                    [new PaymentLineData(amount: '10000', paymentMethodId: $method->id, referenceNumber: 'TENDER-ONE'),
                        new PaymentLineData(amount: '2000', paymentMethodId: $method->id, referenceNumber: 'TENDER-TWO')],
                );
                $receipt = $payments->allocateUnappliedFunds($context, AgreementKind::Customer, $customer->id, $receipt->id,
                    [['invoice_id' => $customerInvoice->id, 'amount' => '10000']], '2026-10-01', $receipt->row_version);
                $draft = app(PaymentCreationService::class)->create(new CreatePaymentData(
                    tenantId: $context->tenantId,
                    paymentType: PaymentType::CustomerReceipt,
                    direction: PaymentDirection::Inbound,
                    paymentDate: '2026-10-02',
                    organizationUnitId: $context->organizationUnitId,
                    partyType: 'customer',
                    partyId: $customer->customer_id,
                    currencyId: $customer->currency_id,
                    notes: 'Cash recorded from the October register.',
                    createdBy: $context->actorId,
                    lines: [new PaymentLineData(amount: '500', paymentMethodId: $method->id)],
                    allocations: [new PaymentAllocationData(invoiceId: $customerInvoice->id, allocatedAmount: '500', allocationDate: '2026-10-02')],
                ));
                $legacyDeposit = app(PaymentCreationService::class)->create(new CreatePaymentData(
                    tenantId: $context->tenantId,
                    paymentType: PaymentType::Advance,
                    direction: PaymentDirection::Inbound,
                    paymentDate: '2026-10-02',
                    organizationUnitId: $context->organizationUnitId,
                    partyType: 'customer',
                    partyId: $customer->customer_id,
                    sourceType: PaymentSourceType::RentalDepositRequirement->value,
                    sourceId: $customer->id,
                    currencyId: $customer->currency_id,
                    notes: 'Legacy deposit recorded from the October register.',
                    createdBy: $context->actorId,
                    lines: [new PaymentLineData(amount: '750', paymentMethodId: $method->id)],
                ));
                $disbursement = $payments->recordOwnerDisbursement(
                    $context, $owner->id, $owner->fresh()->row_version, $input,
                    [new PaymentLineData(amount: '5000', paymentMethodId: $method->id)],
                    [['invoice_id' => $ownerBill->id, 'amount' => '5000']],
                );

                $documents = app(RentalChargeDocuments::class);
                $creditInput = ['invoice_date' => '2026-09-30', 'exchange_rate' => '1.000000', 'expected_version' => $customer->row_version];
                try {
                    $documents->issueAdjustment(AgreementKind::Customer, $context, $customer, 'credit_note', '100', 'Wrong side',
                        $creditInput + ['target_invoice_id' => $ownerBill->id]);
                    self::fail('A Customer credit was accepted against the Owner bill.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('target_invoice_id', $exception->errors());
                }
                $credit = DB::transaction(fn () => $documents->issueAdjustment(
                    AgreementKind::Customer, $context, $customer, 'credit_note', '100', 'Additional service credit',
                    $creditInput + ['target_invoice_id' => $customerInvoice->id],
                ));
                $creditJournal = FinanceJournalEntry::query()->where('journal_number', $credit->postingPlan->finance_posting_reference)
                    ->where('organization_unit_id', $context->organizationUnitId)->with('lines')->sole();
                $chargeJournal = FinanceJournalEntry::query()->where('journal_number', $customerInvoice->fresh('postingPlan')->postingPlan->finance_posting_reference)
                    ->where('organization_unit_id', $context->organizationUnitId)->with('lines')->sole();
                $creditSides = $creditJournal->lines->keyBy('account_id');
                $chargeDebit = $chargeJournal->lines->firstWhere('debit', '30746.001234');
                $this->assertSame('100.000000', $creditSides[$chargeDebit->account_id]->credit);
                $this->assertSame('0.000000', $creditSides[$chargeDebit->account_id]->debit);

                return [$customerInvoice, $ownerBill, $receipt, $disbursement, $credit, $cycle->id, $draft, $customer->id, $legacyDeposit];
            },
        );

        $customerLinks = $this->postJson("/api/v1/invoices/{$customerInvoice->id}/signed-print")->assertOk()->json('data');
        $ownerLinks = $this->postJson("/api/v1/invoices/{$ownerBill->id}/signed-print")->assertOk()->json('data');
        $creditLinks = $this->postJson("/api/v1/invoices/{$credit->id}/signed-print")->assertOk()->json('data');
        $this->get($creditLinks['print_url'])->assertOk()->assertSee(['Customer Rental Credit Note', 'Fully applied', 'Adjusted invoice', 'Credit remaining', 'Credit applied to documents', $customerInvoice->invoice_number]);
        $this->get($customerLinks['print_url'])->assertOk()
            ->assertSee(['Customer Rental Invoice', 'PRINT-CUSTOMER-AGREEMENT', 'Due 15 Oct 2026', 'Customer driver service', 'Customer service discount',
                'Excess Mileage Charge', 'Driver Overtime', 'Triple', 'Driver Night-Out Allowance', 'Additional service fee',
                'Assigned Vehicle(s)', 'SHARED-PRINT-CHART', '5 minutes', '9.375', '0.001234', $receipt->payment_number, $credit->invoice_number, '20,646.001234'])
            ->assertDontSee(['PRINT-OWNER-AGREEMENT', $disbursement->payment_number, 'Statutory Withholding Tax Deduction', 'Internal driver follow-up', 'Agreed owner rebate']);
        $this->get($ownerLinks['print_url'])->assertOk()
            ->assertSee(['Vehicle Owner Bill', 'PRINT-OWNER-AGREEMENT', 'SHARED-PRINT-CHART', 'Lessor Driver Services',
                'Excess Mileage Charge', 'Driver Overtime', 'Triple', 'Driver Night-Out Allowance', 'Agreed owner rebate',
                'Statutory Withholding Tax Deduction (5%)', $disbursement->payment_number, '15,000.00'])
            ->assertDontSee(['PRINT-CUSTOMER-AGREEMENT', 'Customer driver service', $receipt->payment_number, $credit->invoice_number, 'Internal driver follow-up']);
        $ownerDocument = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$ownerBill->id}")->assertOk()
            ->assertJsonPath('data.document_title', 'Owner Payable Voucher')
            ->assertJsonPath('data.wht_amount', '1055.650000')
            ->assertJsonPath('data.deductions_total', '57.350000')
            ->assertJsonPath('data.financial_breakdown.deductions_amount', '57.350000')->json('data');
        $this->getJson($this->rentalRoot.'/owner/agreements/'.$ownerDocument['agreement']['id'].'/financial-summary')
            ->assertOk()
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.documents.0.id', $ownerBill->id)
            ->assertJsonPath('data.documents.0.document_title', $ownerDocument['document_title'])
            ->assertJsonPath('data.summary.total_paid', '5000.000000')
            ->assertJsonPath('data.summary.total_remaining_balance', $ownerDocument['balance_due']);
        $this->get("/api/v1/vehicle-rental/billing/documents/{$ownerBill->id}/statement?format=print")
            ->assertOk()
            ->assertSee(['Print Statement', 'Documents and owner payables', 'Owner Payable Voucher', 'Withholding deducted', '-1055.65', 'Posted amount payable to owner', $disbursement->payment_number])
            ->assertDontSee(['Stage 1 Base Rent', 'Consolidated Revision', 'Page 1 of 1', $receipt->payment_number, $credit->invoice_number]);
        $this->get("/api/v1/vehicle-rental/billing/documents/{$customerInvoice->id}/statement?format=print")
            ->assertOk()
            ->assertSee(['Documents and customer receivables', '9.375', '20646.001234', 'Posted amount due from customer', 'Customer service discount', $receipt->payment_number, $credit->invoice_number])
            ->assertSee(['Overdue · partially settled', 'CUSTOMER-PAYMENT, TENDER-ONE, TENDER-TWO'])
            ->assertDontSee(['Withholding deducted', $disbursement->payment_number, $draft->payment_number, 'Internal driver follow-up']);
        $documentPath = $this->rentalRoot.'/billing/documents/'.$customerInvoice->id;
        $summaryPath = $this->rentalRoot.'/customer/agreements/'.$customerAgreementId.'/financial-summary';
        $legacyPath = '/api/v1/payments/'.$legacyDeposit->id;
        $legacyVersion = $legacyDeposit->row_version;
        foreach (['submit-approval', 'approve', 'post'] as $action) {
            $legacyVersion = $this->postJson($legacyPath.'/'.$action, ['expected_version' => $legacyVersion])->assertOk()->json('data.row_version');
        }
        $this->postJson($legacyPath.'/allocations', ['expected_version' => $legacyVersion, 'allocations' => [[
            'invoice_id' => $customerInvoice->id, 'allocated_amount' => '750', 'allocation_date' => '2026-10-03', 'allocation_method' => 'specific_invoice',
        ]]])->assertUnprocessable();
        $summary = $this->getJson($summaryPath)->assertOk()
            ->assertJsonPath('data.summary.net_account_balance', '18646.001234')
            ->assertJsonPath('data.summary.party_unapplied_advance', '2000.000000');
        $this->assertSame('Overdue · partially settled', collect($summary->json('data.documents'))->firstWhere('id', $customerInvoice->id)['balance_status_label']);
        $this->getJson($documentPath.'/statement')->assertOk()
            ->assertJsonCount(1, 'data.document_payments')
            ->assertJsonPath('data.document_payments.0.payment_date', '2026-09-30')
            ->assertJsonPath('data.document_payments.0.date', '2026-10-01')
            ->assertJsonPath('data.document_payments.0.amount', '10000.000000');
        $this->get("/api/v1/vehicle-rental/billing-cycles/{$cycleId}/export/print")->assertOk()
            ->assertSee(['Billing Cycle Period', 'Triple OT (h)', 'Triple OT (min)', 'SHARED-PRINT-CHART'])
            ->assertDontSee('Internal driver follow-up');
        foreach ([[$customerLinks, 2], [$ownerLinks, 2], [$creditLinks, 1]] as [$links, $maxPages]) {
            $pdf = $this->get($links['pdf_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
            $this->assertMatchesRegularExpression('~/MediaBox\s*\[0(?:\.\d+)?\s+0(?:\.\d+)?\s+595\.\d+\s+841\.\d+\]~', $pdf->getContent());
            $pages = preg_match_all('~/Type\s*/Page\b~', $pdf->getContent());
            $this->assertGreaterThanOrEqual(1, $pages);
            $this->assertLessThanOrEqual($maxPages, $pages);
        }
        $lines = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$customerInvoice->id}")->assertOk()
            ->assertJsonPath('data.balance_due', '20646.001234')
            ->assertJsonPath('data.financial_breakdown.excess_km_amount', '300.000000')
            ->assertJsonPath('data.financial_breakdown.overtime_amount', '21.000000')
            ->assertJsonPath('data.financial_breakdown.night_out_amount', '25.000000')
            ->assertJsonPath('data.financial_breakdown.additions_amount', '0.001234')
            ->assertJsonPath('data.supply_period_start', '2026-09-01')
            ->assertJsonPath('data.supply_period_end', '2026-09-30')
            ->assertJsonPath('data.balance_status_label', 'Overdue · partially settled')
            ->assertJsonPath('data.payments.0.status_label', 'Awaiting posting')
            ->assertJsonPath('data.payments.0.payment_posted', false)
            ->assertJsonPath('data.payments.0.applied', false)
            ->assertJsonPath('data.payments.1.applied', true)
            ->assertJsonPath('data.payments.1.reference', 'CUSTOMER-PAYMENT, TENDER-ONE, TENDER-TWO')
            ->assertJsonPath('data.credits.0.label', $credit->invoice_number)
            ->assertJsonPath('data.document_totals.line_discounts', '-200.000000')
            ->assertJsonPath('data.document_totals.net_before_tax', '30746.001234')
            ->json('data.lines');
        $this->postJson("/api/v1/payments/{$draft->id}/void", ['expected_version' => $draft->row_version, 'reason' => 'Duplicate draft'])
            ->assertOk()->assertJsonPath('data.document_status', 'voided')->assertJsonPath('data.unapplied_amount', '0.000000');
        $this->getJson($documentPath)->assertOk()->assertJsonPath('data.paid_total', '10000.000000')
            ->assertJsonPath('data.payments.0.status', 'void')->assertJsonPath('data.payments.0.status_label', 'Void');
        $this->withTenantExecutionContext($context->tenantId, function () use ($draft): void {
            $this->assertNull($draft->allocations()->firstOrFail()->active_identity_slot);
            $this->assertSame('cancelled', $draft->unappliedBalance()->firstOrFail()->status->value);
        });
        $this->assertSame('29800.000000', $lines[0]['grand_total']);
        $driverLine = collect($lines)->firstWhere('description', 'Customer driver service');
        $this->assertSame('600.000000', $driverLine['grand_total']);
        $this->assertSame('9.375000', $driverLine['unit_price']);
        $normalOvertime = collect($lines)->first(fn (array $line): bool => str_contains($line['description'], 'Normal'));
        $this->assertSame('minutes', $normalOvertime['unit']);
        $this->assertSame('5.000000', $normalOvertime['quantity']);
        $this->assertSame('1.000000', $normalOvertime['unit_price']);

        DB::table('user_permissions')
            ->where('tenant_id', $context->tenantId)->where('user_id', $context->actorId)
            ->whereIn('permission_id', DB::table('permissions')->where('tenant_id', $context->tenantId)
                ->where('name', PaymentPermission::PAYMENTS_VIEW)->select('id'))
            ->delete();
        app(UserAccessResolver::class)->forgetForUserTenant($context->actorId, $context->tenantId);
        $this->getJson($documentPath)->assertOk()
            ->assertJsonPath('data.paid_total', '10000.000000')
            ->assertJsonPath('data.can_view_payment_receipt', false)
            ->assertJsonCount(0, 'data.payments');
        $this->get($documentPath.'/statement?format=print')->assertOk()
            ->assertDontSee($receipt->payment_number);
        $this->getJson($summaryPath)->assertOk()->assertJsonPath('data.summary.net_account_balance', null)
            ->assertJsonPath('data.summary.total_remaining_balance', '20646.001234');
    }

    public function test_billing_review_routes_apply_only_selected_lines_and_hide_unused_sections(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(
            [...array_keys(RentalAuthorization::descriptions()), InvoicePermission::VIEW],
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE],
        );
        [$cycle, $owner] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): array {
            $agreements = app(AgreementService::class);
            $customer = $agreements->create(AgreementKind::Customer, $context, array_replace($customerData, [
                'starts_on' => '2026-09-01',
                'terms' => ['base_rate' => '30000', 'driver_rate' => '900'],
            ]));
            $customer = $agreements->change(AgreementKind::Customer, $context, $customer->id, $customer->row_version, AgreementAction::Activate);
            $owner = $agreements->create(AgreementKind::Owner, $context, array_replace($ownerData, [
                'starts_on' => '2026-09-01',
                'terms' => ['base_rate' => '20000', 'driver_rate' => '400'],
            ]));
            $owner = $agreements->change(AgreementKind::Owner, $context, $owner->id, $owner->row_version, AgreementAction::Activate);
            $cycle = app(TwoStageInvoicingService::class)->createCycle(AgreementKind::Customer, $context, $customer->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => false,
            ]);

            return [$cycle, $owner];
        });

        $cycleUrl = $this->rentalRoot.'/billing-cycles/'.$cycle->id;
        $customerReview = $this->getJson($cycleUrl.'/preview')->assertOk()->json('data');
        $this->assertSame('30900.000000', $customerReview['net_subtotal']);
        $customerChoice = ['key' => $customerReview['review_lines'][1]['key'], 'amount' => null, 'reason' => 'Driver not supplied'];
        $emptyChoices = ['line_choices' => [
            ['key' => $customerReview['review_lines'][0]['key'], 'amount' => null, 'reason' => 'Full rent waived'],
            $customerChoice,
        ]];
        $emptyReview = $this->postJson($cycleUrl.'/preview', $emptyChoices)->assertOk()->json('data');
        $this->postJson($cycleUrl.'/finalize', $emptyChoices + [
            'expected_version' => $cycle->row_version, 'preview_token' => $emptyReview['preview_token'], 'finalization_mode' => 'consolidated',
        ])->assertUnprocessable()->assertJsonValidationErrors('line_choices');
        $changed = ['line_choices' => [$customerChoice]];
        $this->postJson($cycleUrl.'/finalize', $changed + ['expected_version' => $cycle->row_version])
            ->assertUnprocessable()->assertJsonValidationErrors('preview_token');
        $this->postJson($cycleUrl.'/finalize', $changed + [
            'expected_version' => $cycle->row_version, 'preview_token' => $customerReview['preview_token'],
        ])->assertConflict();

        $customerReview = $this->postJson($cycleUrl.'/preview', $changed)->assertOk()
            ->assertJsonPath('data.net_subtotal', '30000.000000')->json('data');
        $customerInvoiceId = $this->postJson($cycleUrl.'/finalize', $changed + [
            'expected_version' => $cycle->row_version, 'preview_token' => $customerReview['preview_token'], 'invoice_date' => '2026-09-30',
        ])->assertOk()->json('data.supplementary_invoice_id');

        $ownerInput = ['owner_agreement_id' => $owner->id, 'start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'wht_rate' => '5', 'invoice_date' => '2026-09-30'];
        $ownerPreviewUrl = $this->rentalRoot.'/billing/owner-bill-preview';
        $this->postJson($ownerPreviewUrl, $ownerInput + $changed)->assertConflict();
        $ownerReview = $this->postJson($ownerPreviewUrl, $ownerInput)->assertOk()->json('data');
        $ownerChoice = ['key' => $ownerReview['review_lines'][1]['key'], 'amount' => '600', 'reason' => 'Approved lessor driver fee'];
        $ownerChanges = ['line_choices' => [$ownerChoice]];
        $ownerReview = $this->postJson($ownerPreviewUrl, $ownerInput + $ownerChanges)->assertOk()
            ->assertJsonPath('data.document_date', '2026-09-30')
            ->assertJsonPath('data.financial_breakdown.wht_amount', '1030.000000')
            ->assertJsonPath('data.financial_breakdown.net_payable', '19570.000000')
            ->json('data');
        $this->postJson($this->rentalRoot.'/owner-settlement-bill', array_replace($ownerInput, ['invoice_date' => '2026-10-01']) + $ownerChanges + [
            'expected_version' => $owner->row_version, 'preview_token' => $ownerReview['preview_token'],
        ])->assertConflict();
        $ownerInvoiceId = $this->postJson($this->rentalRoot.'/owner-settlement-bill', $ownerInput + $ownerChanges + [
            'expected_version' => $owner->row_version, 'preview_token' => $ownerReview['preview_token'], 'invoice_date' => '2026-09-30',
        ])->assertCreated()->json('data.id');

        $customerPrint = $this->postJson("/api/v1/invoices/{$customerInvoiceId}/signed-print")->assertOk()->json('data.print_url');
        $this->get($customerPrint)->assertOk()->assertSee(['Customer Rental Invoice', '30,000.00'])
            ->assertDontSee(['Agreed Driver Rate', 'Discount</th>', 'Payment reference', 'Credits applied'], escape: false);
        $ownerPrint = $this->postJson("/api/v1/invoices/{$ownerInvoiceId}/signed-print")->assertOk()->json('data.print_url');
        $this->get($ownerPrint)->assertOk()
            ->assertSee(['Vehicle Owner Bill', 'Lessor Driver Services', 'Calculated amount before override', '19,570.00'])
            ->assertDontSee(['Agreed Driver Rate', 'Payment reference', 'Credits applied']);
    }

    public function test_billing_list_and_summary_are_restricted_to_the_viewers_side(): void
    {
        [$context, $customer, $owner] = $this->loginFixture(
            [RentalAuthorization::CUSTOMER_VIEW],
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE],
        );
        $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
        foreach ([
            ['outbound', 'customer', $customer, BaseChargeSource::Customer],
            ['inbound', 'supplier', $owner, BaseChargeSource::Owner],
        ] as [$direction, $party, $agreement, $source]) {
            $invoiceId = DB::table('invoices')->insertGetId($scope + [
                'invoice_number' => $direction,
                'invoice_type' => $direction === 'outbound' ? 'sales' : 'purchase',
                'direction' => $direction,
                'party_type' => $party,
                'party_id' => $agreement['party_id'],
                'invoice_date' => '2026-09-01',
                'currency_id' => $agreement['currency_id'],
                'subtotal' => '5000',
                'grand_total' => '5000',
                'status' => InvoiceStatus::Posted->value,
            ]);
            DB::table('invoice_sources')->insert($scope + [
                'invoice_id' => $invoiceId,
                'source_type' => $source->value,
                'source_id' => $invoiceId,
            ]);
        }

        $root = $this->rentalRoot.'/billing';
        $this->getJson($root.'/documents')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.direction', 'outbound');
        $this->getJson($root.'/documents?direction=inbound')->assertForbidden();
        $this->getJson($root.'/summary')->assertOk()
            ->assertJsonPath('data.customer_ar.total_invoiced', '5000.000000')
            ->assertJsonPath('data.owner_ap.total_gross_billed', '0.000000');

        $foreignCurrency = CurrencyFixture::create(['name' => 'Second billing currency']);
        $foreignInvoice = DB::table('invoices')->insertGetId($scope + [
            'invoice_number' => 'FOREIGN-CUSTOMER-RENT',
            'invoice_type' => InvoiceType::Sales->value,
            'direction' => InvoiceDirection::Outbound->value,
            'party_type' => InvoicePartyType::Customer->value,
            'party_id' => $customer['party_id'],
            'currency_id' => $foreignCurrency,
            'invoice_date' => '2026-09-01',
            'subtotal' => '9000',
            'grand_total' => '9000',
            'status' => InvoiceStatus::Posted->value,
        ]);
        DB::table('invoice_sources')->insert($scope + [
            'invoice_id' => $foreignInvoice,
            'source_type' => BaseChargeSource::Customer->value,
            'source_id' => $foreignInvoice,
        ]);
        $this->getJson($root.'/summary')->assertOk()
            ->assertJsonPath('data.customer_ar.total_invoiced', null)
            ->assertJsonCount(2, 'data.customer_ar.by_currency')
            ->assertJsonFragment(['total_invoiced' => '5000.000000'])
            ->assertJsonFragment(['total_invoiced' => '9000.000000']);
    }

    public function test_rental_billing_documents_list_and_filter_by_direction(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $invoiceService = app(InvoiceCreationService::class);

            // 1. Create Customer AR Invoice
            $baseCharge = new CustomerBaseCharge;
            $baseCharge->tenant_id = $context->tenantId;
            $baseCharge->organization_unit_id = $context->organizationUnitId;
            $baseCharge->agreement_id = $custAg->id;
            $baseCharge->period_from = '2026-09-01';
            $baseCharge->period_until = '2026-09-30';
            $baseCharge->amount = '45000.000000';
            $baseCharge->calculation = ['rate' => '45000.000000'];
            $baseCharge->actor_id = $context->actorId;
            $baseCharge->save();

            $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                notes: 'Base rental charge for September',
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Monthly Base Rent',
                        quantity: '1.000000',
                        unitPrice: '45000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: BaseChargeSource::Customer->value,
                        sourceId: $baseCharge->id,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-09-01',
                        sourceGrandTotal: '45000.000000',
                        invoicedAmount: '45000.000000',
                    ),
                ],
            ));

            // 2. Create Owner AP Bill via settlement service
            $ownerBaseCharge = new OwnerBaseCharge;
            $ownerBaseCharge->tenant_id = $context->tenantId;
            $ownerBaseCharge->organization_unit_id = $context->organizationUnitId;
            $ownerBaseCharge->agreement_id = $ownAg->id;
            $ownerBaseCharge->period_from = '2026-09-01';
            $ownerBaseCharge->period_until = '2026-09-30';
            $ownerBaseCharge->amount = '30000.000000';
            $ownerBaseCharge->calculation = ['rate' => '30000.000000'];
            $ownerBaseCharge->actor_id = $context->actorId;
            $ownerBaseCharge->save();

            $settlementService = app(OwnerSettlementBillingService::class);
            $settlementService->generateOwnerSettlementBill($context, $ownAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10',
            ]);
        });

        // Query Outbound (Customer)
        $responseAr = $this->getJson('/api/v1/vehicle-rental/billing/documents?direction=outbound');
        $responseAr->assertOk();
        $responseAr->assertJsonCount(1, 'data');
        $itemAr = $responseAr->json('data.0');
        $this->assertSame('outbound', $itemAr['direction']);
        $this->assertSame('45000.000000', $itemAr['grand_total']);
        $this->assertNotNull($itemAr['party']);

        // Query Inbound (Owner)
        $responseAp = $this->getJson('/api/v1/vehicle-rental/billing/documents?direction=inbound');
        $responseAp->assertOk();
        $responseAp->assertJsonCount(1, 'data');
        $itemAp = $responseAp->json('data.0');
        $this->assertSame('inbound', $itemAp['direction']);
        $this->assertSame('3000.000000', $itemAp['wht_amount']); // 10% of 30,000
        $this->assertSame('27000.000000', $itemAp['grand_total']); // Net payable after WHT
    }

    public function test_document_search_by_party_and_agreement_reference(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $supplier = Supplier::query()->find($custAg->customer_id) ?? new Supplier;
            $supplier->forceFill([
                'id' => $custAg->customer_id,
                'tenant_id' => $context->tenantId,
                'supplier_number' => 'FOREIGN-PARTY-NAME',
                'code' => 'FOREIGN-PARTY-NAME',
                'name' => 'FOREIGN-PARTY-NAME',
                'supplier_type' => 'individual',
                'status' => 'active',
            ])->save();

            $invoiceService = app(InvoiceCreationService::class);
            $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                notes: 'Special Search Target Note',
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Monthly Charge',
                        quantity: '1.000000',
                        unitPrice: '10000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_billing_cycle',
                        sourceId: 9999,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-09-01',
                        sourceGrandTotal: '10000.000000',
                        invoicedAmount: '10000.000000',
                    ),
                ],
            ));
        });

        // Search by agreement reference
        $response = $this->getJson('/api/v1/vehicle-rental/billing/documents?search='.$customerData['reference']);
        $response->assertOk();
        $response->assertJsonCount(1, 'data');

        // Search with non-matching query
        $responseNone = $this->getJson('/api/v1/vehicle-rental/billing/documents?search=NONEXISTENT_XYZ_123');
        $responseNone->assertOk();
        $responseNone->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/vehicle-rental/billing/documents?search=FOREIGN-PARTY-NAME')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_kpi_summary_calculates_ar_and_ap_metrics(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $invoiceService = app(InvoiceCreationService::class);

            // Create Outbound invoice: 50,000 (overdue)
            $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-08-01',
                dueDate: '2026-08-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                postingPlan: app(InvoicePostingPlanFactory::class)->outbound(
                    FinancePostingProfileCode::CustomerRentalInvoice,
                    '2026-08-01',
                    FinanceAccountRoleCode::RentalRevenue,
                    '50000.000000',
                ),
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Rent',
                        quantity: '1.000000',
                        unitPrice: '50000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_legacy_charge',
                        sourceId: 1,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-08-01',
                    ),
                ],
            ));

            // Create Inbound owner bill: 40,000 gross, 4,000 WHT, 36,000 net
            $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Purchase,
                direction: InvoiceDirection::Inbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-30',
                currencyId: $ownAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Supplier->value,
                partyId: $ownAg->supplier_id,
                createdBy: $context->actorId,
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Owner Lease Hire',
                        quantity: '1.000000',
                        unitPrice: '40000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                adjustments: [
                    new InvoiceAdjustmentData(
                        name: 'Statutory Withholding Tax Deduction (10%)',
                        adjustmentType: AdjustmentType::Withholding,
                        effect: AdjustmentEffect::Decrease,
                        amount: '4000.000000',
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_owner_settlement',
                        sourceId: $ownAg->id,
                        sourceDocumentNumber: $ownAg->reference.'-SETTLE',
                        sourceDocumentDate: '2026-09-01',
                    ),
                ],
            ));
        });

        $response = $this->getJson('/api/v1/vehicle-rental/billing/summary');
        $response->assertOk();

        $data = $response->json('data');
        $this->assertSame('0.000000', $data['customer_ar']['total_invoiced']);
        $this->assertSame('0.000000', $data['customer_ar']['total_outstanding']);
        $this->assertSame(0, $data['customer_ar']['overdue_count']);
        $this->assertSame('50000.000000', $data['customer_ar']['draft_amount']);

        $this->assertSame('0.000000', $data['owner_ap']['total_gross_billed']);
        $this->assertSame('0.000000', $data['owner_ap']['total_wht_withheld']);
        $this->assertSame('36000.000000', $data['owner_ap']['draft_amount']);

        FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
        $this->withTenantExecutionContext($context->tenantId, function () use ($context): void {
            $invoice = Invoice::query()->where('direction', InvoiceDirection::Outbound)->sole();
            $statuses = app(InvoiceStatusService::class);
            $approved = $statuses->transition($invoice, InvoiceStatus::Approved, $context->actorId);
            $posted = $statuses->transition($approved, InvoiceStatus::Posted, $context->actorId);
            app(InvoiceBalanceUpdater::class)->applyPayment($posted, '50100.000000', allowOverpayment: true);
        });
        $this->getJson('/api/v1/vehicle-rental/billing/summary')->assertOk()
            ->assertJsonPath('data.customer_ar.total_outstanding', '0.000000');
        $this->getJson('/api/v1/vehicle-rental/billing/documents?balance_status=overpaid')->assertOk()
            ->assertJsonPath('data.0.balance_due', '-100.000000')
            ->assertJsonPath('data.0.balance_status', 'overpaid');
        $agreementId = $this->withTenantExecutionContext($context->tenantId, fn () => CustomerAgreement::query()->sole()->id);
        $this->getJson("/api/v1/vehicle-rental/customer/agreements/{$agreementId}/financial-summary")->assertOk()
            ->assertJsonPath('data.documents.0.balance_status', 'overpaid')
            ->assertJsonPath('data.summary.total_remaining_balance', '0.000000')
            ->assertJsonPath('data.summary.total_overpayments', '100.000000')
            ->assertJsonPath('data.summary.net_document_balance', '-100.000000');
    }

    public function test_document_detail_endpoint_and_draft_update(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $invoiceService = app(InvoiceCreationService::class);
            $inv = $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                notes: 'Initial note',
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Stage 1 Base Rent',
                        quantity: '1.000000',
                        unitPrice: '25000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_customer_base_charge',
                        sourceId: 101,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-09-01',
                    ),
                ],
            ));
            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
        });

        // 1. Fetch Detail
        $detailRes = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}");
        $detailRes->assertOk();
        $detail = $detailRes->json('data');
        $this->assertSame($invoiceId, $detail['id']);
        $this->assertTrue($detail['can_edit']);
        $this->assertTrue($detail['can_cancel']);
        $this->assertFalse($detail['can_record_payment']); // Draft cannot record payment directly until posted
        $this->assertCount(1, $detail['lines']);
        $this->assertSame('Stage 1 Base Rent', $detail['lines'][0]['description']);
        $this->assertArrayHasKey('discount_amount', $detail['lines'][0]);
        $this->assertArrayHasKey('financial_breakdown', $detail);
        $this->assertArrayHasKey('statement_url', $detail);
        $this->assertSame('25000.000000', $detail['financial_breakdown']['grand_total']);

        // Test statement route
        $statementRes = $this->get("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/statement?format=html");
        $statementRes->assertOk()->assertSee('Stage 1 Base Rent')->assertSee('25000.00');

        // 2. Update Draft
        $updateRes = $this->putJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}", [
            'expected_version' => $rowVersion,
            'due_date' => '2026-09-25',
            'notes' => 'Updated terms for rental',
        ]);
        $updateRes->assertOk();
        $updated = $updateRes->json('data');
        $this->assertSame('2026-09-25', $updated['due_date']);
        $this->assertSame('Updated terms for rental', $updated['notes']);

        $this->putJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}", [
            'expected_version' => $rowVersion,
            'notes' => 'Stale change',
        ])->assertConflict();

        // 3. Reject Due Date Before Invoice Date
        $invalidDateRes = $this->putJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}", [
            'expected_version' => $updated['row_version'] ?? ($rowVersion + 1),
            'due_date' => '2026-08-15',
            'notes' => 'Attempting past due date before invoice date',
        ]);
        $invalidDateRes->assertUnprocessable();
        $invalidDateRes->assertJsonValidationErrors(['due_date']);

        $legacy = $this->withTenantExecutionContext($context->tenantId, function () use ($invoiceId): Invoice {
            $invoice = Invoice::query()->findOrFail($invoiceId);
            $invoice->forceFill(['invoice_type' => InvoiceType::Rental])->save();

            return $invoice;
        });
        $path = $this->rentalRoot.'/billing/documents/'.$invoiceId;
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.can_edit', false)
            ->assertJsonPath('data.can_cancel', false);
        $this->putJson($path, [
            'expected_version' => $legacy->row_version, 'notes' => 'Should not replace the legacy notes',
        ])->assertUnprocessable();
        $this->postJson($path.'/cancel', [
            'expected_version' => $legacy->row_version, 'reason' => 'Should not cancel archived document',
        ])->assertUnprocessable();
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.notes', 'Updated terms for rental')
            ->assertJsonPath('data.row_version', $legacy->row_version);
    }

    public function test_cancel_draft_document_with_audit_reason(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $invoiceService = app(InvoiceCreationService::class);
            $inv = $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'Draft Charge',
                        quantity: '1.000000',
                        unitPrice: '15000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_customer_base_charge',
                        sourceId: 202,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-09-01',
                    ),
                ],
            ));
            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
        });

        // Attempt cancel with short reason -> fails validation
        $failRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'bad',
        ]);
        $failRes->assertStatus(422);

        // Cancel with proper reason
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Customer requested rescheduling of booking dates',
        ]);
        $cancelRes->assertOk();
        $cancelled = $cancelRes->json('data');
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame('Customer requested rescheduling of booking dates', $cancelled['cancellation_reason']);
        $this->assertFalse($cancelled['can_cancel']);
        $this->assertFalse($cancelled['can_edit']);
    }

    public function test_posted_document_rejects_direct_cancellation(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $source = new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $custAg->currency_id,
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $custAg->customer_id,
                createdBy: $context->actorId,
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'To Post Charge',
                        quantity: '1.000000',
                        unitPrice: '12000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_customer_base_charge',
                        sourceId: 303,
                        sourceDocumentNumber: $custAg->reference,
                        sourceDocumentDate: '2026-09-01',
                    ),
                ],
            );

            $factory = app(TaxedSourceInvoiceFactory::class);
            $prepared = $factory->prepare(
                $source,
                FinancePostingProfileCode::CustomerRentalInvoice,
                FinanceAccountRoleCode::RentalRevenue,
            );

            $invoiceService = app(InvoiceCreationService::class);
            $inv = $invoiceService->create($prepared);

            $statusService = app(InvoiceStatusService::class);
            $inv = $statusService->transition($inv, InvoiceStatus::Approved, $context->actorId);
            $inv = $statusService->transition($inv, InvoiceStatus::Posted, $context->actorId);

            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
        });

        // Direct cancel on posted document should fail
        $res = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Trying to cancel posted document directly',
        ]);
        $res->assertStatus(422);
    }

    public function test_cancel_draft_document_restores_billing_cycle_and_unblocks_subsequent_cycle(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;
        $agreementId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion, &$agreementId): void {
            $customerData['terms']['base_rate'] = '60000.000000';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $agreementId = $custAg->id;

            // Create Stage 1 Billing Cycle with initial invoice
            $twoStage = app(TwoStageInvoicingService::class);
            $cycle = $twoStage->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-10-01',
                'period_until' => '2026-10-31',
                'issue_initial_invoice' => true,
                'base_rent_amount' => '60000.000000',
                'billing_mode' => 'without_running_chart',
            ]);

            $this->assertSame(BillingCycleStatus::Stage1Generated, $cycle->status);
            $this->assertNotNull($cycle->initial_invoice_id);

            $inv = Invoice::query()->findOrFail($cycle->initial_invoice_id);
            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
        });

        // Cancel the Stage 1 invoice through the dedicated billing cockpit
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Customer requested date change before cycle finalization',
        ]);
        $cancelRes->assertOk();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $invoiceId, $agreementId): void {
            // Assert invoice is cancelled
            $inv = Invoice::query()->findOrFail($invoiceId);
            $this->assertSame(InvoiceStatus::Cancelled, $inv->status);

            // Assert Billing Cycle was automatically transitioned to Cancelled
            $cycle = BillingCycle::query()->where('initial_invoice_id', $invoiceId)->firstOrFail();
            $this->assertSame(BillingCycleStatus::Cancelled, $cycle->status);

            // Assert creating a new billing cycle for the same period now SUCCEEDS (not blocked by overlap)
            $twoStage = app(TwoStageInvoicingService::class);
            $newCycle = $twoStage->createCycle(AgreementKind::Customer, $context, $agreementId, [
                'period_from' => '2026-10-01',
                'period_until' => '2026-10-31',
                'issue_initial_invoice' => true,
                'base_rent_amount' => '60000.000000',
                'billing_mode' => 'without_running_chart',
            ]);

            $this->assertSame(BillingCycleStatus::Stage1Generated, $newCycle->status);
            $this->assertNotSame($cycle->id, $newCycle->id);
        });
    }

    public function test_cancel_draft_document_voids_underlying_base_charge_and_unblocks_re_billing(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;
        $chargeId = 0;
        $agreementId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion, &$chargeId, &$agreementId): void {
            $customerData['terms']['base_rate'] = '50000.000000';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $agreementId = $custAg->id;

            // Create base charge via BaseRentBilling
            $baseBilling = app(BaseRentBilling::class);
            $inv = $baseBilling->create(AgreementKind::Customer, $context, $custAg->id, [
                'from' => '2026-10-01',
                'until' => '2026-10-31',
                'invoice_date' => '2026-10-01',
                'exchange_rate' => '1.000000',
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'expected_version' => $custAg->row_version,
            ]);

            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
            $source = $inv->sources()->where('source_type', BaseChargeSource::Customer->value)->firstOrFail();
            $chargeId = (int) $source->source_id;
        });

        // Cancel the draft invoice
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Contract modified for October',
        ]);
        $cancelRes->assertOk();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $chargeId, $agreementId): void {
            // Assert charge is now voided
            $charge = CustomerBaseCharge::query()->findOrFail($chargeId);
            $this->assertNotNull($charge->voided_at);
            $this->assertSame('Contract modified for October', $charge->void_reason);

            // Assert re-billing same period now SUCCEEDS because old charge is voided
            $custAg = CustomerAgreement::query()->findOrFail($agreementId);
            $baseBilling = app(BaseRentBilling::class);
            $newInv = $baseBilling->create(AgreementKind::Customer, $context, $custAg->id, [
                'from' => '2026-10-01',
                'until' => '2026-10-31',
                'invoice_date' => '2026-10-01',
                'exchange_rate' => '1.000000',
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'expected_version' => $custAg->row_version,
            ]);

            $this->assertNotSame($chargeId, (int) $newInv->sources()->where('source_type', BaseChargeSource::Customer->value)->value('source_id'));
        });
    }

    public function test_view_only_user_cannot_cancel_or_update_draft_document(): void
    {
        // Login as user with only view permissions (no customer-bill or owner-bill)
        [$context, $customerData] = $this->loginFixture([
            RentalAuthorization::CUSTOMER_VIEW,
            RentalAuthorization::OWNER_VIEW,
        ], [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $invoiceId = 0;
        $rowVersion = 1;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$rowVersion): void {
            $invoiceService = app(InvoiceCreationService::class);
            $inv = $invoiceService->create(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: '2026-09-01',
                dueDate: '2026-09-15',
                currencyId: $customerData['currency_id'],
                exchangeRate: '1.000000',
                partyType: InvoicePartyType::Customer->value,
                partyId: $customerData['party_id'],
                createdBy: $context->actorId,
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: 'View only test charge',
                        quantity: '1.000000',
                        unitPrice: '10000.000000',
                        lineType: InvoiceLineType::Service,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: 'vehicle_rental_customer_base_charge',
                        sourceId: 505,
                        sourceDocumentNumber: 'VRC-TEST-REF',
                        sourceDocumentDate: '2026-09-01',
                    ),
                ],
            ));

            $invoiceId = $inv->id;
            $rowVersion = (int) $inv->row_version;
        });

        // Detail endpoint shows can_cancel = false and can_edit = false for view-only user
        $detailRes = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}");
        $detailRes->assertOk();
        $this->assertFalse($detailRes->json('data.can_cancel'));
        $this->assertFalse($detailRes->json('data.can_edit'));
        $this->assertFalse($detailRes->json('data.can_print'));

        // Attempt to cancel fails with 403 Forbidden
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Unauthorized attempt to cancel',
        ]);
        $cancelRes->assertStatus(403);

        // Attempt to update draft fails with 403 Forbidden
        $updateRes = $this->putJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}", [
            'expected_version' => $rowVersion,
            'notes' => 'Unauthorized update',
        ]);
        $updateRes->assertStatus(403);
    }

    public function test_multi_tenant_isolation_rejects_cross_tenant_billing_access(): void
    {
        // Tenant A setup
        [$contextA, $customerDataA] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $invoiceIdA = 0;
        $this->withTenantExecutionContext($contextA->tenantId, function () use ($contextA, $customerDataA, &$invoiceIdA): void {
            $customerDataA['terms']['base_rate'] = '40000.000000';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $contextA, $customerDataA);
            $custAg = $agreements->change(AgreementKind::Customer, $contextA, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $baseBilling = app(BaseRentBilling::class);
            $inv = $baseBilling->create(AgreementKind::Customer, $contextA, $custAg->id, [
                'from' => '2026-11-01',
                'until' => '2026-11-30',
                'invoice_date' => '2026-11-01',
                'exchange_rate' => '1.000000',
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'expected_version' => $custAg->row_version,
            ]);
            $invoiceIdA = $inv->id;
        });

        // Tenant B login
        [$contextB] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        // Tenant B lists documents -> empty list (Tenant A invoice not visible)
        $listRes = $this->getJson('/api/v1/vehicle-rental/billing/documents?direction=outbound');
        $listRes->assertOk();
        $this->assertCount(0, $listRes->json('data'));

        // Tenant B detail on Tenant A invoice -> 404
        $this->getJson("/api/v1/vehicle-rental/billing/documents/{$invoiceIdA}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND')
            ->assertJsonPath('error.message', 'Resource not found.')
            ->assertJsonPath('message', 'Resource not found.');

        // Tenant B update on Tenant A invoice -> 404
        $updateRes = $this->putJson("/api/v1/vehicle-rental/billing/documents/{$invoiceIdA}", [
            'expected_version' => 1,
            'notes' => 'Cross-tenant attack',
        ]);
        $updateRes->assertNotFound();

        // Tenant B cancel on Tenant A invoice -> 404
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$invoiceIdA}/cancel", [
            'expected_version' => 1,
            'reason' => 'Cross-tenant attack',
        ]);
        $cancelRes->assertNotFound();
    }

    public function test_cancel_draft_supplementary_invoice_reverts_cycle_to_stage2_attached_without_destroying_cycle(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $suppInvoiceId = 0;
        $rowVersion = 1;
        $cycleId = 0;
        $initialInvId = 0;
        $initialVersion = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$suppInvoiceId, &$rowVersion, &$cycleId, &$initialInvId, &$initialVersion): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms']['base_rate'] = '30000.000000';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => true,
            ]);

            $this->assertNotNull($cycle->initial_invoice_id);
            $cycleId = $cycle->id;
            $initialInvId = $cycle->initial_invoice_id;
            $initialVersion = $cycle->initialInvoice->row_version;

            // Add ad-hoc charge of 5,000 so supplementary invoice will be issued
            $invoicing->addItem($context, $cycle->id, [
                'item_type' => 'addition',
                'category' => 'other',
                'description' => 'Airport toll and parking surcharge',
                'quantity' => '1.000000',
                'unit_rate' => '5000.000000',
            ], (int) $cycle->row_version);
            $cycle->refresh();

            // Finalize in Mode A -> issues supplementary invoice
            $cycle = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => 'supplementary_invoice',
            ], (int) $cycle->row_version);
            $this->assertNotNull($cycle->supplementary_invoice_id);
            $suppInvoiceId = $cycle->supplementary_invoice_id;

            $suppInvoice = Invoice::findOrFail($suppInvoiceId);
            $this->assertSame(InvoiceStatus::Draft, $suppInvoice->status);
            $rowVersion = (int) $suppInvoice->row_version;
        });

        $this->postJson("/api/v1/vehicle-rental/billing/documents/{$initialInvId}/cancel", [
            'expected_version' => $initialVersion,
            'reason' => 'Attempt release before the supplementary draft',
        ])->assertConflict();

        // Cancel supplementary invoice outside withTenantExecutionContext
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$suppInvoiceId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Disputed airport surcharge',
        ]);
        $cancelRes->assertOk();

        // Refresh cycle: supplementary_invoice_id must be null, status must be Stage2Attached, NOT Cancelled!
        // Audit and total billed fields must be properly reset, and Stage 2 must be re-finalizable!
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $cycleId, $initialInvId): void {
            $cycle = BillingCycle::findOrFail($cycleId);
            $this->assertNull($cycle->supplementary_invoice_id);
            $this->assertSame(BillingCycleStatus::Stage2Attached, $cycle->status);
            $this->assertSame($initialInvId, $cycle->initial_invoice_id);
            $this->assertNull($cycle->finalized_at);
            $this->assertNull($cycle->finalized_by);
            $this->assertSame(BillingFinalizationMode::SupplementaryInvoice, $cycle->finalization_mode);

            $initialInv = Invoice::findOrFail($initialInvId);
            $this->assertSame(InvoiceStatus::Draft, $initialInv->status);
            $this->assertSame($initialInv->grand_total, $initialInv->balance_due);
            $this->assertSame((string) $initialInv->grand_total, (string) $cycle->total_billed_amount);

            // Verify Stage 2 can now be successfully finalized again
            $invoicing = app(TwoStageInvoicingService::class);
            $refinalized = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => 'supplementary_invoice',
            ], (int) $cycle->row_version);

            $this->assertSame(BillingCycleStatus::Finalized, $refinalized->status);
            $this->assertNotNull($refinalized->supplementary_invoice_id);
            $this->assertNotSame($initialInvId, $refinalized->supplementary_invoice_id);
        });
    }

    public function test_cancel_draft_owner_settlement_bill_restores_owner_cycle_and_agreement_adjustments(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $billId = 0;
        $rowVersion = 1;
        $cycleId = 0;
        $adjId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData, &$billId, &$rowVersion, &$cycleId, &$adjId): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '40000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Create unbilled owner billing cycle
            $twoStage = app(TwoStageInvoicingService::class);
            $cycle = $twoStage->createCycle(AgreementKind::Owner, $context, $ownerAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => false,
                'base_rent_amount' => '40000.000000',
                'billing_mode' => 'without_running_chart',
            ]);
            $cycleId = $cycle->id;

            // Create authorized AgreementAdjustment
            $adj = new AgreementAdjustment;
            $adj->tenant_id = $context->tenantId;
            $adj->organization_unit_id = $context->organizationUnitId;
            $adj->owner_agreement_id = $ownerAg->id;
            $adj->adjustment_type = AgreementAdjustmentType::DebitNote;
            $adj->category = AgreementAdjustmentCategory::Other;
            $adj->status = AgreementAdjustmentStatus::Authorized;
            $adj->amount = '3000.000000';
            $adj->original_amount = '3000.000000';
            $adj->tax_amount = '0.000000';
            $adj->reason = 'Fuel incentive addition';
            $adj->actor_id = $context->actorId;
            $adj->authorized_by_user_id = $context->actorId;
            $adj->authorized_at = now();
            $adj->row_version = 1;
            $adj->save();
            $adjId = $adj->id;

            // Generate owner settlement bill
            $settleService = app(OwnerSettlementBillingService::class);
            $bill = $settleService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);
            $billId = $bill->id;
            $rowVersion = (int) $bill->row_version;

            $cycle->refresh();
            $this->assertSame(BillingCycleStatus::Finalized, $cycle->status);
            $this->assertSame($bill->id, $cycle->final_invoice_id);

            $adj->refresh();
            $this->assertSame(AgreementAdjustmentStatus::Applied, $adj->status);
            $this->assertSame($bill->id, $adj->invoice_id);
        });

        // Cancel the draft settlement bill
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$billId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Accounting adjustment needed',
        ]);
        $cancelRes->assertOk();

        // Verify owner cycle is restored (NOT cancelled) and adjustment is restored to Authorized
        $this->withTenantExecutionContext($context->tenantId, function () use ($cycleId, $adjId): void {
            $cycle = BillingCycle::findOrFail($cycleId);
            $this->assertNull($cycle->final_invoice_id);
            $this->assertNotSame(BillingCycleStatus::Cancelled, $cycle->status);
            $this->assertNull($cycle->finalized_at);

            $adj = AgreementAdjustment::findOrFail($adjId);
            $this->assertNull($adj->invoice_id);
            $this->assertSame(AgreementAdjustmentStatus::Authorized, $adj->status);
        });
    }

    public function test_cancel_document_resets_rental_expense_allocation_status_to_confirmed(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $billId = 0;
        $rowVersion = 1;
        $allocId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData, &$billId, &$rowVersion, &$allocId): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '50000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $baseCharge = new OwnerBaseCharge;
            $baseCharge->tenant_id = $context->tenantId;
            $baseCharge->organization_unit_id = $context->organizationUnitId;
            $baseCharge->agreement_id = $ownerAg->id;
            $baseCharge->period_from = '2026-09-01';
            $baseCharge->period_until = '2026-09-30';
            $baseCharge->amount = '50000.000000';
            $baseCharge->calculation = ['rate' => '50000.000000'];
            $baseCharge->actor_id = $context->actorId;
            $baseCharge->save();

            $expense = new RentalExpense;
            $expense->tenant_id = $context->tenantId;
            $expense->organization_unit_id = $context->organizationUnitId;
            $expense->expense_number = 'EXP-CANCEL-001';
            $expense->expense_type = RentalExpenseType::Maintenance;
            $expense->status = RentalExpenseStatus::Approved;
            $expense->vehicle_id = $ownerData['vehicle_id'];
            $expense->vehicle_label_snapshot = 'CAR-01';
            $expense->fingerprint = 'FP-CANCEL-001';
            $expense->expense_date = '2026-09-10';
            $expense->currency_id = $ownerAg->currency_id;
            $expense->currency_code_snapshot = 'USD';
            $expense->gross_amount = '5000.000000';
            $expense->tax_amount = '0.000000';
            $expense->net_amount = '5000.000000';
            $expense->description = 'Tire replacement';
            $expense->created_by = $context->actorId;
            $expense->save();

            $alloc = new RentalExpenseAllocation;
            $alloc->tenant_id = $context->tenantId;
            $alloc->organization_unit_id = $context->organizationUnitId;
            $alloc->expense_id = $expense->id;
            $alloc->sequence = 1;
            $alloc->allocation_type = RentalExpenseAllocationType::OwnerDeduction;
            $alloc->target_owner_agreement_id = $ownerAg->id;
            $alloc->net_amount = '5000.000000';
            $alloc->total_amount = '5000.000000';
            $alloc->status = RentalExpenseAllocationStatus::Confirmed;
            $alloc->save();

            $allocId = $alloc->id;

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '0.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $billId = $bill->id;
            $rowVersion = (int) $bill->row_version;
            $alloc->refresh();
            $this->assertSame($bill->id, $alloc->invoice_id);
            $this->assertSame(RentalExpenseAllocationStatus::Invoiced, $alloc->status);
        });

        // Cancel draft bill outside withTenantExecutionContext
        $cancelRes = $this->postJson("/api/v1/vehicle-rental/billing/documents/{$billId}/cancel", [
            'expected_version' => $rowVersion,
            'reason' => 'Billing dispute',
        ]);
        $cancelRes->assertOk();

        // Allocation must be unlinked AND status must be reset to Confirmed
        $this->withTenantExecutionContext($context->tenantId, function () use ($allocId): void {
            $alloc = RentalExpenseAllocation::findOrFail($allocId);
            $this->assertNull($alloc->invoice_id);
            $this->assertSame(RentalExpenseAllocationStatus::Confirmed, $alloc->status);
        });
    }

    public function test_document_register_resolves_driver_from_cycle_charts_when_items_driver_empty(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $initialInvId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData, &$initialInvId): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms']['base_rate'] = '20000.000000';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '10000.000000',
                'reason' => 'Customer handover',
            ]);

            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-DRIVER-001',
                'starts_at' => '2026-09-08T08:00:00+00:00',
                'ends_at' => '2026-09-08T20:00:00+00:00',
                'start_odometer' => '10000.000000',
                'end_odometer' => '10100.000000',
                'commercial_km' => '100.000000',
                'driver_identity_source' => DriverIdentitySource::External->value,
                'driver_name_snapshot' => 'Sunil Perera',
                'driver_reference_snapshot' => 'EXT-001',
            ]);
            $chart = $charts->change($context, $chart->id, $chart->row_version, RunningChartAction::Finalize, ['reason' => 'Trip concluded']);

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => true,
            ]);

            $cycle = $invoicing->attachRunningCharts($context, $cycle->id, [$chart->id], (int) $cycle->row_version);
            $initialInvId = $cycle->initial_invoice_id;
        });

        $res = $this->getJson('/api/v1/vehicle-rental/billing/documents?direction=outbound');
        $res->assertOk();

        $doc = collect($res->json('data'))->firstWhere('id', $initialInvId);
        $this->assertNotNull($doc);
        $this->assertSame('Sunil Perera', $doc['driver_name']);
    }

    public function test_quotation_preview_endpoint_returns_itemized_preview_without_creating_database_records(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $cycleId = null;
        $custAgId = null;
        $initialInvoiceCount = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$cycleId, &$custAgId, &$initialInvoiceCount): void {
            $initialInvoiceCount = Invoice::query()->where('tenant_id', $context->tenantId)->count();

            $customerData['starts_on'] = '2026-09-01';
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, array_merge($customerData, [
                'terms' => [
                    'base_rate' => '60000.000000',
                    'included_km' => '50.000000',
                    'excess_km_rate' => '50.000000',
                    'normal_ot_rate' => '400.000000',
                    'double_ot_rate' => '600.000000',
                    'triple_ot_rate' => '800.000000',
                    'night_out_rate' => '1500.000000',
                ],
            ]));
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $custAgId = $custAg->id;

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => false,
            ]);
            $cycleId = $cycle->id;
        });

        // Hit quotation preview endpoint
        $res = $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'billing_cycle_id' => $cycleId,
        ]);

        $res->assertOk();
        $res->assertJsonStructure([
            'data' => [
                'quotation_number',
                'quotation_date',
                'direction',
                'customer',
                'agreement',
                'billing_cycle',
                'period',
                'lines',
                'telematics',
                'financial_breakdown' => [
                    'base_rent',
                    'excess_km',
                    'overtime',
                    'night_out',
                    'tolls',
                    'additions',
                    'deductions',
                    'gross_subtotal',
                    'net_subtotal',
                    'tax_amount',
                    'grand_total',
                ],
            ],
        ]);

        // Verify zero invoices were created
        $finalInvoiceCount = Invoice::query()->where('tenant_id', $context->tenantId)->count();
        $this->assertSame($initialInvoiceCount, $finalInvoiceCount);

        // Also test direct preview by customer agreement id without billing cycle id
        $resDirect = $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'customer_agreement_id' => $custAgId,
            'period_from' => '2026-09-01',
            'period_until' => '2026-09-30',
            'base_rent_amount' => '62000',
        ]);
        $resDirect->assertOk()
            ->assertJsonPath('data.billing_cycle', null)
            ->assertJsonPath('data.financial_breakdown.base_rent_amount', '62000');
        $this->assertNotEmpty($resDirect->json('data.lines'));

        $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'customer_agreement_id' => $custAgId,
            'period_from' => '2026-09-01',
            'period_until' => '2026-09-02',
            'custody_days' => 3,
        ])->assertUnprocessable()->assertJsonValidationErrors('custody_days');
        $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'customer_agreement_id' => $custAgId,
            'excess_km_rate' => '1e2',
            'additions' => [['description' => 'Test amount', 'amount' => '10.0000001']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['excess_km_rate', 'additions.0.amount']);
        $this->assertSame($initialInvoiceCount, Invoice::query()->where('tenant_id', $context->tenantId)->count());
    }

    public function test_owner_bill_preview_endpoint_returns_itemized_breakdown_without_creating_database_records(): void
    {
        [$context, , $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $ownerAgId = null;
        $initialInvoiceCount = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData, &$ownerAgId, &$initialInvoiceCount): void {
            $initialInvoiceCount = Invoice::query()->where('tenant_id', $context->tenantId)->count();

            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, array_merge($ownerData, [
                'starts_on' => '2026-09-01',
                'terms' => [
                    'base_rate' => '50000.000000',
                ],
            ]));
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);
            $ownerAgId = $ownerAg->id;
        });

        $this->postJson('/api/v1/vehicle-rental/billing/owner-bill-preview', [
            'owner_agreement_id' => $ownerAgId,
            'start_date' => '2026-08-31',
            'end_date' => '2026-09-30',
        ])->assertUnprocessable()->assertJsonValidationErrors('start_date');

        // Hit owner bill preview endpoint
        $res = $this->postJson('/api/v1/vehicle-rental/billing/owner-bill-preview', [
            'owner_agreement_id' => $ownerAgId,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'wht_rate' => '10.0',
        ]);

        $res->assertOk();
        $res->assertJsonStructure([
            'data' => [
                'bill_number',
                'direction',
                'document_date',
                'supplier',
                'agreement',
                'period',
                'wht_rate',
                'lines',
                'adjustments',
                'financial_breakdown' => [
                    'gross_payable',
                    'base_payable',
                    'wht_amount',
                    'total_deductions',
                    'net_payable',
                ],
            ],
        ]);

        // Verify net payable accounts for 10% WHT (50000 gross - 5000 WHT = 45000 net)
        $data = $res->json('data.financial_breakdown');
        $this->assertSame('50000.000000', $data['gross_payable']);
        $this->assertSame('5000.000000', $data['wht_amount']);
        $this->assertSame('45000.000000', $data['net_payable']);

        // Verify zero invoices were created
        $finalInvoiceCount = Invoice::query()->where('tenant_id', $context->tenantId)->count();
        $this->assertSame($initialInvoiceCount, $finalInvoiceCount);
    }

    public function test_owner_settlement_bill_detail_loads_vehicle_and_financial_breakdown_without_cycle(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $billId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData, &$billId): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = [
                'base_rate' => '50000.000000',
            ];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $settleService = app(OwnerSettlementBillingService::class);
            $bill = $settleService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);
            $billId = $bill->id;
        });

        $res = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$billId}");
        $res->assertOk();
        $doc = $res->json('data');

        // Verify vehicle is resolved from OwnerAgreement->vehicle
        $this->assertNotNull($doc['vehicle']);
        $this->assertNotEmpty($doc['vehicle']['registration_number']);

        // Verify financial breakdown is populated
        $this->assertNotNull($doc['financial_breakdown']);
        $this->assertEqualsWithDelta(50000.0, (float) $doc['financial_breakdown']['base_rent_amount'], 0.01);
        $this->assertEqualsWithDelta(5000.0, (float) $doc['financial_breakdown']['wht_withheld'], 0.01);
        $this->assertEqualsWithDelta(45000.0, (float) $doc['financial_breakdown']['grand_total'], 0.01);
        $period = '?start_date=2026-09-30&end_date=2026-09-30&report_type=wht_ledger&wht_rate=99';
        $this->getJson('/api/v1/vehicle-rental/reports/owner-disbursements'.$period)->assertOk()->assertJsonCount(0, 'wht_ledger');
        FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $billId): void {
            $bill = Invoice::query()->findOrFail($billId);
            $statuses = app(InvoiceStatusService::class);
            $bill = $statuses->transitionIfVersion($bill, InvoiceStatus::Approved, $bill->row_version, $context->actorId);
            $statuses->transitionIfVersion($bill, InvoiceStatus::Posted, $bill->row_version, $context->actorId);
        });
        $this->getJson('/api/v1/vehicle-rental/reports/owner-disbursements'.$period)
            ->assertOk()->assertJsonPath('wht_ledger.0.invoice_number', $doc['invoice_number'])
            ->assertJsonPath('wht_ledger.0.amount', '5000.000000');
        $this->getJson('/api/v1/vehicle-rental/reports/reconciliation?start_date=2026-09-30&end_date=2026-09-30&direction=inbound')
            ->assertOk()->assertJsonPath('rows.0.gl_control_amount', '45000.000000')->assertJsonPath('summary.exceptions', 0);

        $this->withTenantExecutionContext($context->tenantId, function () use ($billId): void {
            // Simulate damaged historical evidence without changing any posted amounts.
            $journal = FinanceJournalEntry::query()
                ->where('source_module', 'invoice')->where('source_id', $billId)->sole();
            $journal->lines()->where('line_number', 1)->update(['source_line_type' => 'wrong_source']);
            $journal->newQuery()->whereKey($journal->id)->update(['source_number' => 'WRONG-BILL']);
            Invoice::query()->findOrFail($billId)->balance()->update([
                'credit_allocated_amount' => '20', 'remaining_amount' => '44980',
            ]);
        });
        $this->getJson('/api/v1/vehicle-rental/reports/reconciliation?start_date=2026-09-30&end_date=2026-09-30&direction=inbound&exceptions_only=1')
            ->assertOk()->assertJsonPath('summary.exceptions', 1)
            ->assertJsonPath('rows.0.gl_control_amount', '45000.000000')
            ->assertJsonPath('rows.0.issues', [
                'Credit allocations differ from the recorded balance',
                'Posted journal source reference or date differs from the invoice',
                'Posted journal lines differ from the invoice posting plan',
                'Posted ledger lines differ from the invoice posting plan',
            ]);
    }

    public function test_document_detail_and_statement_driver_amount_breakdown_without_addition_double_counting(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
        ]);

        $invoiceId = $initialId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$invoiceId, &$initialId): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = [
                'base_rate' => '60000.000000',
                'driver_rate' => '20000.000000',
            ];
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, (int) $custAg->row_version, AgreementAction::Activate);

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => true,
                'invoice_date' => '2026-09-01',
            ]);

            // Add an ad-hoc addition of 5000.00
            $invoicing->addItem($context, $cycle->id, [
                'item_type' => 'addition',
                'category' => 'other',
                'description' => 'Airport parking reimbursement',
                'quantity' => '1.000000',
                'unit_rate' => '5000.000000',
            ], (int) $cycle->row_version);

            // Finalize cycle
            $cycle->refresh();
            $finalized = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => 'supplementary_invoice',
                'invoice_date' => '2026-09-30',
            ], (int) $cycle->row_version);

            $invoiceId = $finalized->supplementary_invoice_id;
            $initialId = $finalized->initial_invoice_id;
        });

        // 1. Check document detail API
        $res = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}");
        $res->assertOk()
            ->assertJsonPath('data.financial_breakdown.base_rent_amount', '0.000000')
            ->assertJsonPath('data.financial_breakdown.grand_total', '25000.000000');
        $this->getJson("/api/v1/vehicle-rental/billing/documents/{$initialId}")->assertOk()
            ->assertJsonPath('data.financial_breakdown.base_rent_amount', '60000.000000')
            ->assertJsonPath('data.financial_breakdown.driver_amount', '0.000000')
            ->assertJsonPath('data.financial_breakdown.additions_amount', '0.000000');
        $fb = $res->json('data.financial_breakdown');

        $this->assertNotNull($fb);
        $this->assertEqualsWithDelta(20000.0, (float) $fb['driver_amount'], 0.01);
        $this->assertEqualsWithDelta(5000.0, (float) $fb['additions_amount'], 0.01, 'Driver amount must not be double-counted inside additions_amount');

        // 2. Check statement API
        $stmtRes = $this->getJson("/api/v1/vehicle-rental/billing/documents/{$invoiceId}/statement?format=json");
        $stmtRes->assertOk()->assertJsonPath('data.financials.total_billed_amount', '25000.000000');
        $stmtFinancials = $stmtRes->json('data.financials');
        $this->assertEqualsWithDelta(20000.0, (float) $stmtFinancials['driver_amount'], 0.01);
        $this->assertEqualsWithDelta(5000.0, (float) $stmtFinancials['additions_amount'], 0.01);
    }
}
