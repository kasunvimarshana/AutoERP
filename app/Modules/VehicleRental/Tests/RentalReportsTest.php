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

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Vehicle\Enums\VehicleDocumentStatus;
use Modules\Vehicle\Enums\VehicleDocumentType;
use Modules\Vehicle\Models\VehicleDocument;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Services\FleetUtilizationReportService;
use Modules\VehicleRental\Services\LesseeOutstandingReportService;
use Modules\VehicleRental\Services\OwnerDisbursementReportService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalRevenueReportService;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\VehicleProfitabilityReportService;
use Modules\VehicleRental\Services\VehicleRevenueLicenseReportService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\TestCase;

final class RentalReportsTest extends TestCase
{
    use BuildsRentalFixture, RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental';

    public function test_fleet_utilization_report_generates_kpis_and_exports(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
            $mock->shouldReceive('assertChart')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use, $facts): void {
            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, (int) $use->id, (int) $use->row_version, $facts);
            $service = app(FleetUtilizationReportService::class);
            $params = [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'ownership_type' => 'all',
                'custody_status' => 'all',
            ];
            self::assertSame(0, $service->generate($context, $params)['summary']['total_distance_km']);
            $charts->change($context, (int) $chart->id, (int) $chart->row_version, RunningChartAction::Finalize);
            $result = $service->generate($context, $params);
            self::assertSame(50, $result['summary']['total_distance_km']);

            self::assertArrayHasKey('header', $result);
            self::assertArrayHasKey('summary', $result);
            self::assertArrayHasKey('rows', $result);
            self::assertGreaterThanOrEqual(1, $result['summary']['total_vehicles']);
            self::assertGreaterThanOrEqual(1, count($result['rows']));

            $row = $result['rows'][0];
            self::assertArrayHasKey('vehicle_id', $row);
            self::assertArrayHasKey('registration_number', $row);
            self::assertArrayHasKey('utilization_rate', $row);
            self::assertArrayHasKey('custody_status', $row);
        });
    }

    public function test_vehicle_revenue_license_report_generates_and_detects_expiry(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use): void {
            // Attach a revenue license document to the vehicle
            VehicleDocument::create([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'vehicle_id' => $use->vehicle_id,
                'document_type' => VehicleDocumentType::RevenueLicense,
                'document_number' => 'RL-2026-8899',
                'issued_date' => '2025-05-01',
                'expiry_date' => '2026-05-01',
                'status' => VehicleDocumentStatus::Active,
            ]);

            $service = app(VehicleRevenueLicenseReportService::class);
            $result = $service->generate($context, [
                'status' => 'all',
            ]);

            self::assertArrayHasKey('header', $result);
            self::assertArrayHasKey('summary', $result);
            self::assertArrayHasKey('data', $result);

            $matched = collect($result['data'])->firstWhere('vehicle_id', $use->vehicle_id);
            self::assertNotNull($matched);
            self::assertSame('01/05/2026', $matched['expire_date']);
            self::assertSame('RL-2026-8899', $matched['document_number']);

            $this->travelTo(now()->setDate(2026, 3, 1), function () use ($service, $context, $use): void {
                $result = $service->generate($context, ['status' => 'active']);
                $matched = collect($result['data'])->firstWhere('vehicle_id', $use->vehicle_id);
                self::assertSame(61, $matched['days_remaining'] ?? null);
                self::assertSame(1, $result['summary']['active_count']);
                self::assertSame(0, $result['summary']['expiring_soon_count']);
            });
        });
    }

    public function test_fleet_utilization_counts_actual_custody_once_per_civil_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-10T12:00:00Z'));
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport', 'assert', 'assertUse', 'assertChart')->zeroOrMoreTimes();
        });

        $this->activeFixture(function ($context, $customer, $owner, $input): void {
            $uses = app(VehicleUseService::class);
            $report = app(FleetUtilizationReportService::class);
            $first = $uses->plan($context, $customer->id, $customer->row_version, $input);
            $first = $uses->transition($context, $first->id, $first->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-08T08:00:00+05:30',
                'reason' => 'Late pickup',
            ]);
            $params = ['start_date' => '2026-09-09', 'end_date' => '2026-09-09', 'vehicle_id' => $input['vehicle_id']];
            $row = $report->generate($context, $params)['rows'][0];
            self::assertSame(1, $row['days_in_custody']);
            self::assertSame(100.0, $row['utilization_rate']);

            $uses->transition($context, $first->id, $first->row_version, VehicleUseAction::ReturnVehicle, [
                'occurred_at' => '2026-09-09T13:00:00+05:30',
                'reason' => 'Returned after planned time',
            ]);
            $second = $uses->plan($context, $customer->id, $customer->row_version, array_replace($input, [
                'starts_at' => '2026-09-09T14:00:00+05:30',
                'ends_at' => '2026-09-09T17:00:00+05:30',
            ]));
            $second = $uses->transition($context, $second->id, $second->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-09T14:00:00+05:30',
                'reason' => 'Collected again',
            ]);
            $uses->transition($context, $second->id, $second->row_version, VehicleUseAction::ReturnVehicle, [
                'occurred_at' => '2026-09-09T17:00:00+05:30',
                'reason' => 'Returned at planned time',
            ]);
            $row = $report->generate($context, array_replace($params, ['start_date' => '2026-09-07']))['rows'][0];
            self::assertSame(2, $row['days_in_custody']);
            self::assertSame(66.7, $row['utilization_rate']);
        });
    }

    public function test_rental_revenue_report_aggregates_billings(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use): void {
            $service = app(RentalRevenueReportService::class);
            $result = $service->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
            ]);

            self::assertArrayHasKey('header', $result);
            self::assertArrayHasKey('summary', $result);
            self::assertArrayHasKey('rows', $result);
            self::assertGreaterThanOrEqual(1, $result['summary']['total_agreements']);
        });
    }

    public function test_lessee_outstanding_uses_business_date_and_agreement_attribution(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use): void {
            $agreement = $use->customerAgreement;
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $invoiceValues = $scope + [
                'party_type' => 'customer',
                'party_id' => $agreement->customer_id,
                'invoice_type' => 'rental',
                'direction' => 'outbound',
                'invoice_date' => '2026-09-10',
                'due_date' => '2026-09-25',
                'subtotal' => '50000.000000',
                'grand_total' => '50000.000000',
                'status' => InvoiceStatus::PartiallyPaid->value,
            ];
            $invoiceId = DB::table('invoices')->insertGetId($invoiceValues + ['invoice_number' => 'INV-TEST-001']);

            DB::table('invoice_balances')->insert($scope + [
                'invoice_id' => $invoiceId,
                'invoice_total' => '50000.000000',
                'paid_amount' => '10000.000000',
                'remaining_amount' => '40000.000000',
                'status' => 'partially_paid',
            ]);

            DB::table('invoice_sources')->insert($scope + [
                'invoice_id' => $invoiceId,
                'source_type' => BaseChargeSource::Customer->value,
                'source_id' => 1,
                'source_document_number' => $agreement->reference,
            ]);

            $paymentId = DB::table('payments')->insertGetId($scope + [
                'payment_number' => 'PAY-TEST-001',
                'direction' => 'inbound',
                'payment_type' => 'customer_receipt',
                'payment_date' => '2026-10-02',
                'total_amount' => '10000.000000',
            ]);
            DB::table('payment_allocations')->insert($scope + [
                'payment_id' => $paymentId,
                'invoice_id' => $invoiceId,
                'invoice_number_snapshot' => 'INV-TEST-001',
                'invoice_exchange_rate_snapshot' => '1.000000',
                'invoice_total' => '50000.000000',
                'invoice_balance_before' => '50000.000000',
                'allocated_amount' => '10000.000000',
                'invoice_balance_after' => '40000.000000',
                'allocation_date' => '2026-10-02',
                'status' => AllocationStatus::Active->value,
            ]);

            $unrelatedId = DB::table('invoices')->insertGetId($invoiceValues + ['invoice_number' => 'UNRELATED-001']);
            DB::table('invoice_balances')->insert($scope + [
                'invoice_id' => $unrelatedId,
                'invoice_total' => '50000.000000',
                'remaining_amount' => '50000.000000',
                'status' => 'open',
            ]);

            $service = app(LesseeOutstandingReportService::class);
            $beforePayment = $service->generate($context, ['as_of_date' => '2026-10-01']);
            $group = $beforePayment['groups'][0];
            self::assertSame($agreement->customer_id, $group['customer_id']);
            self::assertCount(1, $group['invoices']);
            self::assertSame('INV-TEST-001', $group['invoices'][0]['invoice_number']);
            self::assertSame('50000.00', $group['invoices'][0]['balance_amount']);
            self::assertSame(21, $group['invoices'][0]['age_days']);

            $afterPayment = $service->generate($context, ['as_of_date' => '2026-10-11', 'aging_bucket' => '31_60']);
            self::assertSame('40000.00', $afterPayment['groups'][0]['invoices'][0]['balance_amount']);
            self::assertSame(31, $afterPayment['groups'][0]['invoices'][0]['age_days']);

            $revenue = app(RentalRevenueReportService::class);
            $filters = ['start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'report_type' => 'invoice_listing'];
            $listing = $revenue->generate($context, $filters + ['agreement_id' => $agreement->id]);
            self::assertSame([$invoiceId], array_column($listing['invoices'], 'invoice_id'));
            self::assertSame([], $revenue->generate($context, $filters + ['agreement_id' => $agreement->id + 1])['invoices']);
        });
    }

    public function test_owner_disbursement_and_profitability_reports(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use): void {
            $ownerService = app(OwnerDisbursementReportService::class);
            $ownerData = $ownerService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => 10.0,
            ]);

            self::assertArrayHasKey('header', $ownerData);
            self::assertArrayHasKey('summary', $ownerData);
            self::assertArrayHasKey('rows', $ownerData);
            self::assertArrayHasKey('wht_ledger', $ownerData);
            self::assertArrayHasKey('total_gross_payable', $ownerData['summary']);
            self::assertArrayHasKey('total_wht_amount', $ownerData['summary']);

            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $owner = $use->ownerAgreement;
            $billId = DB::table('invoices')->insertGetId($scope + [
                'invoice_number' => 'RENTAL-BILL-001',
                'invoice_type' => 'purchase',
                'direction' => 'inbound',
                'party_type' => 'supplier',
                'party_id' => $owner->supplier_id,
                'invoice_date' => '2026-09-15',
                'grand_total' => '2500.000000',
                'status' => InvoiceStatus::PartiallyPaid->value,
            ]);
            DB::table('invoice_sources')->insert($scope + [
                'invoice_id' => $billId,
                'source_type' => 'vehicle_rental_owner_settlement',
                'source_id' => $owner->id,
            ]);
            $paymentId = DB::table('payments')->insertGetId($scope + [
                'payment_number' => 'OWNER-PAYMENT-001',
                'payment_type' => 'supplier_payment',
                'direction' => 'outbound',
                'party_type' => 'supplier',
                'party_id' => $owner->supplier_id,
                'payment_date' => '2026-09-16',
                'total_amount' => '1500.000000',
            ]);
            DB::table('payment_allocations')->insert($scope + [
                'payment_id' => $paymentId,
                'invoice_id' => $billId,
                'invoice_number_snapshot' => 'RENTAL-BILL-001',
                'invoice_exchange_rate_snapshot' => '1.000000',
                'invoice_total' => '2500.000000',
                'invoice_balance_before' => '2500.000000',
                'allocated_amount' => '500.000000',
                'invoice_balance_after' => '2000.000000',
                'allocation_date' => '2026-09-18',
                'status' => AllocationStatus::Active->value,
            ]);

            $whtLedgerData = $ownerService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'wht_ledger',
                'wht_rate' => 10.0,
            ]);
            self::assertSame('wht_ledger', $whtLedgerData['header']['report_type']);
            self::assertSame(':3305-000 WHT', $whtLedgerData['header']['account_code']);

            $profitService = app(VehicleProfitabilityReportService::class);
            $profitData = $profitService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'ownership_type' => 'all',
            ]);

            self::assertArrayHasKey('header', $profitData);
            self::assertArrayHasKey('summary', $profitData);
            self::assertArrayHasKey('rows', $profitData);

            // Test Statement of Accounts (Vehicle Wise Detail I & Detail II)
            $detail1Data = $ownerService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'statement_detail_1',
            ]);
            self::assertSame('statement_detail_1', $detail1Data['header']['report_type']);
            self::assertNotNull($detail1Data['statement']);
            self::assertArrayHasKey('balance_bf', $detail1Data['statement']);
            self::assertArrayHasKey('payables', $detail1Data['statement']);
            self::assertArrayHasKey('settlements', $detail1Data['statement']);
            self::assertArrayHasKey('repair_deductions', $detail1Data['statement']);
            self::assertArrayHasKey('balance_closing', $detail1Data['statement']);
            self::assertSame(['OWNER-PAYMENT-001'], array_column($detail1Data['statement']['settlements'], 'reference'));
            self::assertSame('500.00', $detail1Data['statement']['settlements'][0]['amount_raw']);
            self::assertSame('18/09/2026', $detail1Data['statement']['settlements'][0]['date']);

            $detail2Data = $ownerService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'statement_detail_2',
            ]);
            self::assertSame('statement_detail_2', $detail2Data['header']['report_type']);
            self::assertNotNull($detail2Data['statement']);
            self::assertArrayHasKey('detail_ii_row', $detail2Data['statement']);
            self::assertArrayHasKey('client_name', $detail2Data['statement']['detail_ii_row']);
            self::assertArrayHasKey('hire_amount', $detail2Data['statement']['detail_ii_row']);

            // Test Rental Revenue - Lessee's All Invoice Listing (Summary)
            $revService = app(RentalRevenueReportService::class);
            $invoiceListingData = $revService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'invoice_listing',
            ]);
            self::assertSame("Lessee's All Invoice Listing (Summary)", $invoiceListingData['header']['report_title']);
            self::assertArrayHasKey('invoices', $invoiceListingData);
            self::assertArrayHasKey('invoice_grand_total', $invoiceListingData['summary']);
        });
    }

    public function test_reports_http_endpoints_and_print_exports(): void
    {
        [$context, $customer, $owner] = $this->loginFixture();

        // Test Fleet Utilization endpoint & print preview
        $response = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/fleet-utilization?start_date=2026-09-01&end_date=2026-09-30');
        $response->assertOk()->assertJsonStructure(['header', 'summary', 'rows']);

        $printResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/fleet-utilization/export/print?start_date=2026-09-01&end_date=2026-09-30');
        $printResp->assertOk()->assertSee('FLEET UTILIZATION', false);

        // Test Revenue Licenses endpoint & print preview
        $licResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/revenue-licenses?status=all');
        $licResp->assertOk()->assertJsonStructure(['header', 'summary', 'data']);

        $licPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/revenue-licenses/export/print?status=all');
        $licPrint->assertOk()->assertSee('Vehicle Revenue Licence Expire Report', false);

        // Test Rental Revenue endpoint & print preview
        $revResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/rental-revenue?start_date=2026-09-01&end_date=2026-09-30');
        $revResp->assertOk()->assertJsonStructure(['header', 'summary', 'rows']);

        $revPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/rental-revenue/export/print?start_date=2026-09-01&end_date=2026-09-30');
        $revPrint->assertOk()->assertSee('RENTAL REVENUE', false);

        // Test Lessee Outstanding endpoint & print preview
        $outResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/lessee-outstanding?as_of_date=2026-09-30');
        $outResp->assertOk()->assertJsonStructure(['header', 'summary', 'groups']);

        $outPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/lessee-outstanding/export/print?as_of_date=2026-09-30');
        $outPrint->assertOk()->assertSee('Outstanding', false);

        // Test Owner Disbursement endpoint & WHT ledger print preview
        $ownerResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/owner-disbursements?start_date=2026-09-01&end_date=2026-09-30&wht_rate=10');
        $ownerResp->assertOk()->assertJsonStructure(['header', 'summary', 'rows', 'wht_ledger']);

        $ownerWhtPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=wht_ledger&wht_rate=10');
        $ownerWhtPrint->assertOk()->assertSee('3305-000 WHT', false);

        // Test Owner Statement Detail I & Detail II print exports
        $ownerDetail1Print = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=statement_detail_1');
        $ownerDetail1Print->assertOk()->assertSee('Statement of Accounts - Vehicle Wise (Detail)', false);

        $ownerDetail2Print = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=statement_detail_2');
        $ownerDetail2Print->assertOk()->assertSee('Statement of Accounts - Vehicle Wise (Detail II)', false);

        // Test Lessee Invoice Listing print export
        $invListingPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/rental-revenue/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=invoice_listing');
        $invListingPrint->assertOk()->assertSee('Lessee&#039;s All Invoice Listing', false);
    }

    public function test_reports_accept_empty_optional_query_filters(): void
    {
        [$context] = $this->loginFixture();

        // 1. Fleet Utilization with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/fleet-utilization?start_date=2026-09-01&end_date=2026-09-30&ownership_type=&custody_status=&vehicle_id=')
            ->assertOk();

        // 2. Revenue Licenses with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/revenue-licenses?status=&vehicle_id=&start_date=&end_date=')
            ->assertOk();

        // 3. Rental Revenue with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/rental-revenue?start_date=2026-09-01&end_date=2026-09-30&customer_id=&agreement_id=')
            ->assertOk();

        // 4. Lessee Outstanding with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/lessee-outstanding?as_of_date=2026-09-30&customer_id=&agreement_id=&aging_bucket=')
            ->assertOk();

        // 5. Owner Disbursement with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/owner-disbursements?start_date=2026-09-01&end_date=2026-09-30&supplier_id=&owner_agreement_id=&wht_rate=')
            ->assertOk();

        // 6. Vehicle Profitability with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/vehicle-profitability?start_date=2026-09-01&end_date=2026-09-30&ownership_type=&vehicle_id=')
            ->assertOk();

        // 7. Incident Report with empty optional filters
        $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/incidents-summary?start_date=2026-09-01&end_date=2026-09-30&incident_type=&status=&vehicle_id=')
            ->assertOk();
    }
}
