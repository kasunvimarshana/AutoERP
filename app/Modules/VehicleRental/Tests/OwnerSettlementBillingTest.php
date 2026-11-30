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
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\VehicleUseService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class OwnerSettlementBillingTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_owner_settlement_billing_generates_ap_bill_with_wht_deduction(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '50000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Record a posted base charge for the lessor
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

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);
            $this->assertSame(InvoiceDirection::Inbound, $bill->direction);
            $this->assertSame($ownerAg->supplier_id, $bill->party_id);

            // Gross is 50,000, 10% WHT discount is 5,000, Net Payable is 45,000
            $this->assertEqualsWithDelta(45000.0, (float) $bill->grand_total, 0.01);
            $this->assertEqualsWithDelta(5000.0, (float) $bill->discount_total, 0.01);
        });
    }

    public function test_reviewed_owner_settlements_have_independent_source_lines_each_month(): void
    {
        [$context, , $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-10-31';
            $ownerData['terms'] = ['base_rate' => '50000.000000'];
            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $agreement = $agreements->change(AgreementKind::Owner, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $service = app(OwnerSettlementBillingService::class);
            $lineIds = [];

            foreach (['2026-09' => 30, '2026-10' => 31] as $month => $days) {
                $input = ['start_date' => $month.'-01', 'end_date' => $month.'-'.$days, 'invoice_date' => $month.'-'.$days];
                $review = $service->previewOwnerSettlementBill($context, $agreement->id, $input);
                $this->assertSame('0.000000', $review['wht_rate']);

                if ($lineIds === []) {
                    try {
                        $service->generateOwnerSettlementBill($context, $agreement->id, $input + ['preview_token' => str_repeat('a', 64)]);
                        self::fail('A stale preview was accepted.');
                    } catch (ConflictHttpException $exception) {
                        $this->assertStringContainsString('calculation changed', $exception->getMessage());
                    }
                }

                if ($month === '2026-10') {
                    $input['line_overrides'] = [[
                        'line_number' => 1,
                        'original_key' => $review['lines'][0]['original_key'],
                        'amount' => '48000.000000',
                        'reason' => 'Agreed adjustment to the October rent',
                    ]];
                    $review = $service->previewOwnerSettlementBill($context, $agreement->id, $input);
                    $this->assertSame('-2000.000000', $review['financial_breakdown']['manual_variance']);
                }
                $invoice = $service->generateOwnerSettlementBill($context, $agreement->id, $input + [
                    'preview_token' => $review['preview_token'],
                    'expected_version' => $review['agreement']['version'],
                ]);
                $this->assertSame($month === '2026-10' ? '48000.000000' : '50000.000000', $invoice->grand_total);
                if ($month === '2026-10') {
                    $this->assertSame('50000.000000', $invoice->sourceLines->sole()->source_line_total);
                    $this->assertSame('Agreed adjustment to the October rent', $invoice->lines->sole()->metadata['rental_override_reason']);
                }
                $lineIds[] = $invoice->sourceLines->sole()->source_line_id;
            }

            $this->assertCount(2, array_unique($lineIds));
        });
    }

    public function test_owner_settlement_billing_deducts_maintenance_expense_chargebacks(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '50000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Base charge of 50,000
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

            // Record an approved expense allocation for vehicle repair of 8,000
            $expense = new RentalExpense;
            $expense->tenant_id = $context->tenantId;
            $expense->organization_unit_id = $context->organizationUnitId;
            $expense->expense_number = 'EXP-TEST-001';
            $expense->expense_type = RentalExpenseType::Maintenance;
            $expense->status = RentalExpenseStatus::Approved;
            $expense->vehicle_id = $ownerData['vehicle_id'];
            $expense->vehicle_label_snapshot = 'CAR-01';
            $expense->fingerprint = 'FP-TEST-001';
            $expense->expense_date = '2026-09-10';
            $expense->currency_id = $ownerAg->currency_id;
            $expense->currency_code_snapshot = 'USD';
            $expense->gross_amount = '8000.000000';
            $expense->tax_amount = '0.000000';
            $expense->net_amount = '8000.000000';
            $expense->description = 'Brake overhaul';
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

            $deferred = $alloc->replicate();
            $deferred->sequence = 2;
            $deferred->net_amount = '3000.000000';
            $deferred->total_amount = '3000.000000';
            $deferred->save();
            $settlementService = app(OwnerSettlementBillingService::class);
            $input = [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ];
            $review = $settlementService->previewOwnerSettlementBill($context, $ownerAg->id, $input);
            $this->assertSame('37000.000000', $review['financial_breakdown']['net_payable']);
            $assessed = collect($review['review_lines'])->firstWhere('generated_amount', '50000.000000');
            $this->assertFalse($assessed['can_exclude']);
            $deferredLine = collect($review['review_lines'])->firstWhere('generated_amount', '3000.000000');
            $input['line_choices'] = [['key' => $deferredLine['key'], 'amount' => null, 'reason' => 'Review remaining supplier recovery next month']];
            $review = $settlementService->previewOwnerSettlementBill($context, $ownerAg->id, $input);
            $this->assertSame('40000.000000', $review['financial_breakdown']['net_payable']);

            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, $input + [
                'expected_version' => $ownerAg->row_version,
                'preview_token' => $review['preview_token'],
            ]);
            $this->assertSame('40000.000000', $bill->grand_total);
            $this->assertSame('10000.000000', $bill->discount_total);
            $this->assertSame($bill->id, $alloc->fresh()->invoice_id);
            $this->assertNull($deferred->fresh()->invoice_id);
            $this->assertSame(RentalExpenseAllocationStatus::Confirmed, $deferred->fresh()->status);
            $this->assertSame('3000.000000', $bill->lines()->sole()->metadata['rental_review_decisions'][0]['original']);
        });
    }

    public function test_owner_settlement_billing_defaults_to_zero_wht_when_unspecified(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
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

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                // Notice: wht_rate is intentionally omitted
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);
            // Gross is 50,000, 0% WHT discount is 0, Net Payable is full 50,000
            $this->assertEqualsWithDelta(50000.0, (float) $bill->grand_total, 0.01);
            $this->assertEqualsWithDelta(0.0, (float) $bill->discount_total, 0.01);
        });
    }

    public function test_owner_settlement_exposes_excess_deductions_and_preserves_the_pending_allocation(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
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

            // Maintenance deduction of 60,000 (exceeds 50,000 gross - 5,000 WHT = 45,000 available)
            $expense = new RentalExpense;
            $expense->tenant_id = $context->tenantId;
            $expense->organization_unit_id = $context->organizationUnitId;
            $expense->expense_number = 'EXP-TEST-OVER';
            $expense->expense_type = RentalExpenseType::Maintenance;
            $expense->status = RentalExpenseStatus::Approved;
            $expense->vehicle_id = $ownerData['vehicle_id'];
            $expense->vehicle_label_snapshot = 'CAR-01';
            $expense->fingerprint = 'FP-TEST-OVER';
            $expense->expense_date = '2026-09-10';
            $expense->currency_id = $ownerAg->currency_id;
            $expense->currency_code_snapshot = 'USD';
            $expense->gross_amount = '60000.000000';
            $expense->tax_amount = '0.000000';
            $expense->net_amount = '60000.000000';
            $expense->description = 'Major engine overhaul';
            $expense->created_by = $context->actorId;
            $expense->save();

            $alloc = new RentalExpenseAllocation;
            $alloc->tenant_id = $context->tenantId;
            $alloc->organization_unit_id = $context->organizationUnitId;
            $alloc->expense_id = $expense->id;
            $alloc->sequence = 1;
            $alloc->allocation_type = RentalExpenseAllocationType::OwnerDeduction;
            $alloc->target_owner_agreement_id = $ownerAg->id;
            $alloc->net_amount = '60000.000000';
            $alloc->total_amount = '60000.000000';
            $alloc->status = RentalExpenseAllocationStatus::Confirmed;
            $alloc->save();

            $settlementService = app(OwnerSettlementBillingService::class);
            $input = [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ];
            $preview = $settlementService->previewOwnerSettlementBill($context, $ownerAg->id, $input);
            $this->assertSame('15000.000000', $preview['financial_breakdown']['unapplied_deductions']);

            try {
                $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, $input);
                self::fail('A partly applied deduction was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('settlement', $exception->errors());
            }

            $alloc->refresh();
            $this->assertNull($alloc->invoice_id);
            $this->assertSame(RentalExpenseAllocationStatus::Confirmed, $alloc->status);
            $this->assertDatabaseCount('invoices', 0);
        });
    }

    public function test_owner_settlement_finalizes_unbilled_owner_billing_cycles(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '40000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Create an unbilled owner BillingCycle for September
            $cycle = new BillingCycle;
            $cycle->tenant_id = $context->tenantId;
            $cycle->organization_unit_id = $context->organizationUnitId;
            $cycle->cycle_number = 'BC-OWNER-SEP';
            $cycle->owner_agreement_id = $ownerAg->id;
            $cycle->period_from = '2026-09-01';
            $cycle->period_until = '2026-09-30';
            $cycle->status = BillingCycleStatus::Draft;
            $cycle->base_rent_amount = '40000.000000';
            $cycle->excess_km_amount = '2000.000000';
            $cycle->overtime_amount = '1000.000000';
            $cycle->net_subtotal = '43000.000000';
            $cycle->total_billed_amount = '43000.000000';
            $cycle->currency_id = $ownerAg->currency_id;
            $cycle->exchange_rate = '1.000000';
            $cycle->row_version = AgreementFields::INITIAL_VERSION;
            $cycle->save();

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '0.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);
            $this->assertEqualsWithDelta(43000.0, (float) $bill->grand_total, 0.01);

            // BillingCycle must now be finalized and linked to the bill
            $cycle->refresh();
            $this->assertSame(BillingCycleStatus::Finalized, $cycle->status);
            $this->assertSame($bill->id, $cycle->final_invoice_id);
        });
    }

    public function test_owner_settlement_integrates_agreement_adjustments(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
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

            // Approved DebitNote adjustment: +3,000 lessor addition (e.g. bonus allowance)
            $debitAdj = new AgreementAdjustment;
            $debitAdj->tenant_id = $context->tenantId;
            $debitAdj->organization_unit_id = $context->organizationUnitId;
            $debitAdj->owner_agreement_id = $ownerAg->id;
            $debitAdj->adjustment_type = AgreementAdjustmentType::DebitNote;
            $debitAdj->category = AgreementAdjustmentCategory::Other;
            $debitAdj->status = AgreementAdjustmentStatus::Authorized;
            $debitAdj->amount = '3000.000000';
            $debitAdj->original_amount = '3000.000000';
            $debitAdj->tax_amount = '0.000000';
            $debitAdj->reason = 'Special cleaning allowance';
            $debitAdj->actor_id = $context->actorId;
            $debitAdj->authorized_by_user_id = $context->actorId;
            $debitAdj->authorized_at = now();
            $debitAdj->row_version = 1;
            $debitAdj->save();

            // Approved CreditNote adjustment: -5,000 lessor deduction (e.g. downtime compensation)
            $creditAdj = new AgreementAdjustment;
            $creditAdj->tenant_id = $context->tenantId;
            $creditAdj->organization_unit_id = $context->organizationUnitId;
            $creditAdj->owner_agreement_id = $ownerAg->id;
            $creditAdj->adjustment_type = AgreementAdjustmentType::CreditNote;
            $creditAdj->category = AgreementAdjustmentCategory::DowntimeCompensation;
            $creditAdj->status = AgreementAdjustmentStatus::Authorized;
            $creditAdj->amount = '5000.000000';
            $creditAdj->original_amount = '5000.000000';
            $creditAdj->tax_amount = '0.000000';
            $creditAdj->reason = 'Downtime rebate for garage maintenance';
            $creditAdj->actor_id = $context->actorId;
            $creditAdj->authorized_by_user_id = $context->actorId;
            $creditAdj->authorized_at = now();
            $creditAdj->row_version = 1;
            $creditAdj->save();

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);

            // Gross = 50,000 (base) + 3,000 (debit adj) = 53,000
            // WHT (10%) = 5,300
            // Deduction = 5,000
            // Net Payable = 53,000 - 5,300 - 5,000 = 42,700
            $this->assertEqualsWithDelta(42700.0, (float) $bill->grand_total, 0.01);

            // Both adjustments must be transitioned to Applied and linked to the bill
            $debitAdj->refresh();
            $creditAdj->refresh();
            $this->assertSame(AgreementAdjustmentStatus::Applied, $debitAdj->status);
            $this->assertSame($bill->id, $debitAdj->invoice_id);
            $this->assertSame(AgreementAdjustmentStatus::Applied, $creditAdj->status);
            $this->assertSame($bill->id, $creditAdj->invoice_id);
        });
    }

    public function test_owner_settlement_date_format_mismatch_prevention(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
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

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '0.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);

            // Attempting to generate another overlapping bill for the same period must be rejected
            $this->expectException(ValidationException::class);
            $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-15',
                'end_date' => '2026-10-15',
                'wht_rate' => '0.000000',
                'invoice_date' => '2026-10-15',
            ]);
        });
    }

    public function test_owner_settlement_rejects_due_date_before_invoice_date(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $settlementService = app(OwnerSettlementBillingService::class);

            $this->expectException(ValidationException::class);
            $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'invoice_date' => '2026-09-30',
                'due_date' => '2026-09-15',
            ]);
        });
    }

    public function test_owner_settlement_billing_generates_ap_bill_without_preexisting_base_charge_using_agreement_terms(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '60000.000000'];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Notice: NO OwnerBaseCharge record is created upfront!
            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);
            // Gross: 60,000, 10% WHT: 6,000, Net Payable: 54,000
            $this->assertEqualsWithDelta(60000.0, (float) $bill->subtotal, 0.01);
            $this->assertEqualsWithDelta(6000.0, (float) $bill->discount_total, 0.01);
            $this->assertEqualsWithDelta(54000.0, (float) $bill->grand_total, 0.01);

            // Lines must be itemized
            $this->assertNotEmpty($bill->lines);
            $this->assertStringContainsString('Gross Vehicle Lease Rent', $bill->lines->first()->description);
        });
    }

    public function test_owner_settlement_billing_daily_basis_computes_exact_daily_rate_times_days(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-10';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['basis'] = RentalBasis::Daily->value;
            $ownerData['terms'] = ['base_rate' => '5000.000000']; // 5,000 / day
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $settlementService = app(OwnerSettlementBillingService::class);
            // 5 days: Sep 1 to Sep 5 = 5 days * 5,000 = 25,000
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-05',
                'wht_rate' => '0.000000',
                'invoice_date' => '2026-09-05',
            ]);

            $this->assertNotNull($bill);
            $this->assertEqualsWithDelta(25000.0, (float) $bill->grand_total, 0.01);
        });
    }

    public function test_owner_settlement_billing_itemizes_running_charts_when_unbilled_cycles_absent(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = [
                'base_rate' => '50000.000000',
                'driver_rate' => '5000.000000',
                'included_km' => '100.000000',
                'excess_km_rate' => '50.000000',
                'normal_ot_rate' => '300.000000',
                'night_out_rate' => '1500.000000',
            ];
            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            // Plan and handover vehicle use with owner_agreement_id
            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-07T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-07T08:00:00+00:00',
                'odometer' => '10000.000000',
                'reason' => 'Customer handover',
            ]);

            // Create and finalize a running chart with 150 km (50 excess km @ 50 = 2500), 120 normal OT mins (2 hrs @ 300 = 600), 1 night out (@ 1500 = 1500)
            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-OWNER-001',
                'starts_at' => '2026-09-10T08:00:00+00:00',
                'ends_at' => '2026-09-10T20:00:00+00:00',
                'start_odometer' => '10000.000000',
                'end_odometer' => '10150.000000',
                'commercial_km' => '150.000000',
                'normal_ot_minutes' => 120,
                'double_ot_minutes' => 0,
                'triple_ot_minutes' => 0,
                'night_outs' => 1,
            ]);
            $chart = $charts->change($context, $chart->id, $chart->row_version, RunningChartAction::Finalize, ['reason' => 'Trip complete']);

            $settlementService = app(OwnerSettlementBillingService::class);
            $bill = $settlementService->generateOwnerSettlementBill($context, $ownerAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '10.000000',
                'invoice_date' => '2026-09-30',
            ]);

            $this->assertNotNull($bill);
            // Gross = 50,000 (base) + 5,000 (driver) + 2,500 (excess km) + 600 (OT) + 1,500 (night out) = 59,600
            // WHT (10%) = 5,960
            // Net Payable = 59,600 - 5,960 = 53,640
            $this->assertEqualsWithDelta(59600.0, (float) $bill->subtotal, 0.01);
            $this->assertEqualsWithDelta(5960.0, (float) $bill->discount_total, 0.01);
            $this->assertEqualsWithDelta(53640.0, (float) $bill->grand_total, 0.01);

            // Assert itemized lines: Base Rent, Driver Allowance, Excess KM, Normal OT, Night Out
            $lineDescriptions = $bill->lines->pluck('description')->all();
            $this->assertTrue(collect($lineDescriptions)->contains(fn ($d) => str_contains($d, 'Gross Vehicle Lease Rent')));
            $this->assertTrue(collect($lineDescriptions)->contains(fn ($d) => str_contains($d, 'Lessor Driver Services & Allowance')));
            $this->assertTrue(collect($lineDescriptions)->contains(fn ($d) => str_contains($d, 'Excess Mileage Charge')));
            $this->assertTrue(collect($lineDescriptions)->contains(fn ($d) => str_contains($d, 'Driver Overtime - Normal')));
            $this->assertTrue(collect($lineDescriptions)->contains(fn ($d) => str_contains($d, 'Driver Night-Out Allowance')));
        });
    }
}
