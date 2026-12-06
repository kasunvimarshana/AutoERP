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
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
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
            $this->assertSame('2500.000000', $afterAllocation['summary']['net_document_balance']);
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
                ['vehicle_rental_legacy_charge', $context->organizationUnitId, $other->reference, $other->id + 1000],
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

        $otherCreditId = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $otherId, $creditId): int {
            $other = app(AgreementService::class)->find(AgreementKind::Customer, $context, $otherId);
            $other = app(AgreementService::class)->change(AgreementKind::Customer, $context, $other->id, $other->row_version, AgreementAction::Activate);
            $otherCredit = app(RentalChargeDocuments::class)->issueAdjustment(
                AgreementKind::Customer, $context, $other, 'credit_note', '10', 'Second agreement credit',
                ['invoice_date' => '2026-09-15', 'exchange_rate' => '1'],
            );
            $source = $otherCredit->sources()->where('source_type', RentalInvoiceQuery::ADJUSTMENT)->sole();
            $source->replicate()->forceFill(['invoice_id' => $creditId])->save();

            return $otherCredit->id;
        });

        $this->getJson(self::ROOT."/customer/agreements/{$originalId}/financial-summary")
            ->assertOk()->assertJsonCount(0, 'data.documents');
        $this->getJson(self::ROOT."/customer/agreements/{$otherId}/financial-summary")
            ->assertOk()->assertJsonCount(1, 'data.documents')->assertJsonPath('data.documents.0.id', $otherCreditId);
        $this->getJson(self::ROOT."/billing/documents/{$creditId}")
            ->assertOk()->assertJsonPath('data.agreement', null)->assertJsonPath('data.can_record_payment', false);
    }

    public function test_linked_document_status_matches_detail_statement_and_register_through_settlement(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 16)->setTime(12, 0));
        [$context, $customerData] = $this->loginFixture(
            [...array_keys(RentalAuthorization::descriptions()), InvoicePermission::APPROVE, InvoicePermission::POST],
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE],
        );
        [$agreementId, $charge, $credit, $otherCharge] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): array {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $documents = app(RentalChargeDocuments::class);
            $date = ['invoice_date' => '2026-09-15', 'exchange_rate' => '1'];
            $charge = $documents->issueAdjustment(AgreementKind::Customer, $context, $agreement, 'debit_note', '50', 'A billed surcharge', $date + ['due_date' => '2026-09-16']);
            $otherCharge = $documents->issueAdjustment(AgreementKind::Customer, $context, $agreement, 'debit_note', '50', 'Another billed surcharge', $date + ['due_date' => '2026-09-15']);
            $credit = $documents->issueAdjustment(AgreementKind::Customer, $context, $agreement, 'credit_note', '100', 'Agreed credit', $date);

            return [$agreement->id, $charge, $credit, $otherCharge];
        });
        $summaryPath = self::ROOT."/customer/agreements/{$agreementId}/financial-summary";
        $documentsPath = self::ROOT.'/billing/documents';
        $assertStatus = function (Invoice $invoice, string $status, string $balanceStatus) use ($summaryPath, $documentsPath): void {
            $documents = $this->getJson($summaryPath)->assertOk()->json('data.documents');
            $linked = collect($documents)->firstWhere('id', $invoice->id);
            $this->assertSame($status, $linked['status']);
            $this->assertSame($balanceStatus, $linked['balance_status']);
            $this->getJson("{$documentsPath}/{$invoice->id}")->assertOk()
                ->assertJsonPath('data.status', $status)
                ->assertJsonPath('data.balance_status', $balanceStatus)
                ->assertJsonPath('data.balance_due', $linked['balance_due']);
            $this->getJson($documentsPath.'?'.http_build_query(['search' => $invoice->invoice_number, 'balance_status' => $balanceStatus]))
                ->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $invoice->id)
                ->assertJsonPath('data.0.balance_status', $balanceStatus);
        };
        $assertStatus($charge, 'draft', 'unposted');
        $transition = fn (Invoice $invoice, InvoiceStatus $to) => $this->withTenantExecutionContext($context->tenantId,
            fn () => app(InvoiceStatusService::class)->transition($invoice, $to, $context->actorId));
        $transition($charge, InvoiceStatus::Approved);
        $assertStatus($charge, 'approved', 'unposted');
        $transition($charge, InvoiceStatus::Posted);
        $transition($credit, InvoiceStatus::Approved);
        $transition($credit, InvoiceStatus::Posted);
        $transition($otherCharge, InvoiceStatus::Approved);
        $transition($otherCharge, InvoiceStatus::Posted);
        $assertStatus($charge, 'posted', 'unpaid');
        $assertStatus($credit, 'posted', 'credit_available');
        $assertStatus($otherCharge, 'posted', 'overdue');

        $this->withTenantExecutionContext($context->tenantId, function () use ($charge, $credit): void {
            app(InvoiceBalanceUpdater::class)->allocateCredit($charge, 'invoice', $credit->id, '25');
        });
        $assertStatus($charge, 'partially_paid', 'partially_paid');
        $this->withTenantExecutionContext($context->tenantId, function () use ($charge, $credit): void {
            app(InvoiceBalanceUpdater::class)->allocateCredit($charge, 'invoice', $credit->id, '25');
            // A legacy header can disagree with the balance record used for settlement.
            $charge->refresh()->forceFill(['balance_due' => '50'])->save();
        });
        $assertStatus($credit, 'partially_paid', 'credit_partially_applied');
        $assertStatus($charge, 'paid', 'paid');
        $this->getJson($documentsPath.'?'.http_build_query(['search' => $charge->invoice_number, 'balance_status' => 'overdue']))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("{$documentsPath}/{$credit->id}/statement?format=print")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Credit partially applied');
        $this->getJson("{$documentsPath}/{$credit->id}/statement")
            ->assertOk()->assertJsonPath('data.header.status_label', 'Credit partially applied');

        $this->withTenantExecutionContext($context->tenantId, function () use ($otherCharge, $credit): void {
            app(InvoiceBalanceUpdater::class)->allocateCredit($otherCharge, 'invoice', $credit->id, '50');
        });
        $assertStatus($credit, 'paid', 'credit_applied');
        $this->getJson($summaryPath)->assertOk()
            ->assertJsonPath('data.summary.total_remaining_balance', '0.000000')
            ->assertJsonPath('data.summary.total_unallocated_credit', '0.000000')
            ->assertJsonPath('data.summary.total_credit_allocated', '100.000000');

        [$legacy, $version] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $agreementId): array {
            $agreement = app(AgreementService::class)->find(AgreementKind::Customer, $context, $agreementId);
            $legacy = app(RentalChargeDocuments::class)->issueAdjustment(
                AgreementKind::Customer, $context, $agreement, 'debit_note', '25', 'Historical surcharge',
                ['invoice_date' => '2026-09-15', 'exchange_rate' => '1'],
            );
            $statuses = app(InvoiceStatusService::class);
            $legacy = $statuses->transition($statuses->transition($legacy, InvoiceStatus::Approved), InvoiceStatus::Posted);
            $legacy->balance()->delete();

            return [$legacy, $agreement->row_version];
        });
        $assertStatus($legacy, 'posted', 'unpaid');
        $this->getJson($summaryPath)->assertOk()->assertJsonPath('data.documents.0.can_settle', false);
        $this->postJson(self::ROOT."/customer/agreements/{$agreementId}/financial-adjustments", [
            'expected_version' => $version,
            'adjustment_type' => 'credit_note',
            'invoice_date' => '2026-09-16',
            'amount' => '10',
            'reason' => 'Credit against incomplete historical balance',
            'exchange_rate' => '1',
            'target_invoice_id' => $legacy->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('target_invoice_id');
    }

    public function test_cancelling_a_standalone_adjustment_preserves_history_and_prevents_rebilling(): void
    {
        [$context, $customerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $agreement = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData) {
            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);

            return $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
        });
        $agreementPath = self::ROOT."/customer/agreements/{$agreement->id}";
        $data = $this->postJson($agreementPath.'/financial-adjustments', [
            'expected_version' => $agreement->row_version,
            'adjustment_type' => 'debit_note',
            'invoice_date' => '2026-09-15',
            'amount' => '100',
            'reason' => 'Surcharge to be cancelled',
            'exchange_rate' => '1',
        ])->assertCreated()->json('data');
        $this->postJson(self::ROOT."/billing/documents/{$data['id']}/cancel", [
            'expected_version' => $data['row_version'],
            'reason' => 'Surcharge entered in error',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.balance_status', 'cancelled')
            ->assertJsonPath('data.row_version', $data['row_version'] + 1);
        $this->getJson($agreementPath.'/financial-summary')->assertOk()
            ->assertJsonPath('data.summary.total_unposted_charges', '0.000000')
            ->assertJsonPath('data.documents.0.id', $data['id'])
            ->assertJsonPath('data.documents.0.balance_status', 'cancelled');

        $this->withTenantExecutionContext($context->tenantId, function () use ($data): void {
            $adjustment = AgreementAdjustment::query()->sole();
            $this->assertSame(AgreementAdjustmentStatus::Voided, $adjustment->status);
            $this->assertSame($data['id'], $adjustment->invoice_id);
            $this->assertSame(AgreementAdjustmentStatus::Voided, $adjustment->history()->latest('id')->firstOrFail()->to_status);

            // Recreate a record left pending by the old restoration behavior.
            AgreementAdjustment::query()->whereKey($adjustment->id)->update(['status' => AgreementAdjustmentStatus::Authorized, 'invoice_id' => null]);
            $this->assertFalse(AgreementAdjustment::query()->pendingCycleBilling()->exists());
        });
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
