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
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\Enums\InvoicePostingPlanStatus;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Reporting\Services\ReportingAuthorizationService;
use Modules\Reporting\Services\ReportService;
use Modules\Vehicle\Enums\VehicleDocumentStatus;
use Modules\Vehicle\Enums\VehicleDocumentType;
use Modules\Vehicle\Models\Vehicle;
use Modules\Vehicle\Models\VehicleDocument;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\IncidentReviewAction;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\VehicleUse;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\FleetUtilizationReportService;
use Modules\VehicleRental\Services\LesseeOutstandingReportService;
use Modules\VehicleRental\Services\OwnerDisbursementReportService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalFinancialReportTables;
use Modules\VehicleRental\Services\RentalIncidentService;
use Modules\VehicleRental\Services\RentalReconciliationReportService;
use Modules\VehicleRental\Services\RentalRevenueReportService;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\VehicleProfitabilityReportService;
use Modules\VehicleRental\Services\VehicleRevenueLicenseReportService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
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
            $chart = $charts->create($context, (int) $use->id, (int) $use->row_version, array_replace($facts, [
                'end_odometer' => '150.250125',
                'commercial_km' => '40.000125',
                'garage_km' => '10.250000',
                'driver_identity_source' => 'external',
                'driver_name_snapshot' => 'Recorded Driver',
                'driver_reference_snapshot' => 'DRV-REPORT',
            ]));
            Vehicle::query()->forceCreate([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'UNRELATED-FLEET-MASTER',
                'status' => 'active',
            ]);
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
            self::assertSame(50.250125, $result['summary']['total_distance_km']);
            self::assertSame(1, $result['summary']['total_vehicles']);
            self::assertSame(1, $result['summary']['owner_leased_count']);
            self::assertSame(0, $result['summary']['company_owned_count']);
            $later = $service->generate($context, array_replace($params, ['start_date' => '2026-09-20']));
            self::assertSame('150.250125', $later['rows'][0]['current_odometer']);
            self::assertSame('Recorded Driver', $later['rows'][0]['current_driver']);
            self::assertSame(0, $later['summary']['total_distance_km']);
            $profit = app(VehicleProfitabilityReportService::class)->generate($context, $params);
            self::assertSame('40.000125', $profit['summary']['fleet_total_distance_km']);
            self::assertSame('40.000125', $profit['rows'][0]['distance_km']);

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

            Vehicle::query()->whereKey($use->vehicle_id)->update(['deleted_at' => '2026-09-15 00:00:00']);
            self::assertSame(50.250125, $service->generate($context, $params)['summary']['total_distance_km']);
            self::assertSame([], $service->generate($context, array_replace($params, ['start_date' => '2026-09-20']))['rows']);
        });
    }

    public function test_vehicle_revenue_license_report_generates_and_detects_expiry(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T12:00:00Z'));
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
            $leased = $service->generate($context, ['ownership_type' => 'owner_leased', 'vehicle_id' => $use->vehicle_id]);
            self::assertSame('Owner Leased', $leased['data'][0]['ownership_type']);
            self::assertNotEmpty($leased['data'][0]['owner_agreement']);

            $this->travelTo(now()->setDate(2026, 3, 1), function () use ($service, $context, $use): void {
                $invalid = VehicleDocument::query()->forceCreate([
                    'tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId,
                    'vehicle_id' => $use->vehicle_id, 'document_type' => VehicleDocumentType::RevenueLicense,
                    'document_number' => 'RL-EXPLICITLY-EXPIRED', 'issued_date' => '2026-01-02', 'expiry_date' => '2026-12-31',
                    'status' => VehicleDocumentStatus::Expired,
                ]);
                $result = $service->generate($context, ['status' => 'active']);
                $matched = collect($result['data'])->firstWhere('vehicle_id', $use->vehicle_id);
                self::assertSame(61, $matched['days_remaining'] ?? null);
                self::assertSame('RL-2026-8899', $matched['document_number']);
                self::assertSame(1, $result['summary']['active_count']);
                self::assertSame(0, $result['summary']['expiring_soon_count']);
                $invalid->forceFill(['status' => VehicleDocumentStatus::Revoked])->save();
            });
            VehicleDocument::query()->where('document_number', 'RL-2026-8899')->firstOrFail()
                ->forceFill(['status' => VehicleDocumentStatus::Revoked])->save();
            $missing = $service->generate($context, ['status' => 'missing', 'vehicle_id' => $use->vehicle_id]);
            self::assertSame(1, $missing['summary']['missing_count']);
            self::assertSame('missing', $missing['data'][0]['status']);
            $bounded = $service->generate($context, ['start_date' => '2026-01-01', 'vehicle_id' => $use->vehicle_id]);
            self::assertSame([], $bounded['data']);
        });
    }

    public function test_licence_expiry_uses_workspace_dates_and_distinguishes_missing_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-09T20:00:00Z'));
        [$context] = $this->loginFixture();
        $this->mock(TimezoneResolverInterface::class, function ($mock) use ($context): void {
            $mock->shouldReceive('resolve')->with($context->tenantId, $context->organizationUnitId)->andReturn('Asia/Colombo');
            $mock->shouldReceive('now')->with($context->tenantId, $context->organizationUnitId)
                ->andReturn(CarbonImmutable::parse('2026-09-10T01:30:00+05:30'));
        });

        $this->withTenantExecutionContext($context->tenantId, function () use ($context): void {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $vehicles = [];
            $records = [
                'TODAY' => ['2026-01-01', '2026-09-10', VehicleDocumentStatus::Active],
                'WARN-LIMIT' => ['2026-01-01', '2026-10-10', VehicleDocumentStatus::Active],
                'NEXT-DAY' => ['2026-01-01', '2026-10-11', VehicleDocumentStatus::Active],
                'YESTERDAY' => ['2026-01-01', '2026-09-09', VehicleDocumentStatus::Active],
                'NO-EXPIRY' => ['2026-08-01', null, VehicleDocumentStatus::Active],
                'WRONG-DATES' => ['2026-09-01', '2026-08-31', VehicleDocumentStatus::Active],
                'ISSUED-LATER' => ['2026-09-11', '2026-10-11', VehicleDocumentStatus::Active],
                'PENDING-RECORD' => ['2026-01-01', '2027-01-01', VehicleDocumentStatus::Pending],
                'MARKED-EXPIRED' => ['2026-01-01', '2027-01-01', VehicleDocumentStatus::Expired],
            ];
            foreach ($records as $number => [$issue, $expiry, $status]) {
                $vehicle = Vehicle::query()->forceCreate($scope + [
                    'vehicle_number' => $number,
                    'status' => $number === 'NO-EXPIRY' ? 'rented' : 'active',
                    'metadata' => ['revenue_license_expiry' => '2027-01-01'],
                ]);
                $vehicles[$number] = $vehicle;
                $vehicle->documents()->forceCreate($scope + [
                    'document_type' => VehicleDocumentType::RevenueLicense, 'document_number' => 'LIC-'.$number,
                    'issued_date' => $issue, 'expiry_date' => $expiry, 'status' => $status,
                ]);
            }
            $vehicles['NO-EXPIRY']->documents()->forceCreate($scope + [
                'document_type' => VehicleDocumentType::RevenueLicense, 'document_number' => 'OLD-EXPIRED',
                'issued_date' => '2025-01-01', 'expiry_date' => '2026-05-01', 'status' => VehicleDocumentStatus::Expired,
            ]);
            foreach (['LEGACY-LICENCE' => '2026-10-10', 'BAD-LEGACY' => '2026-02-30'] as $number => $expiry) {
                Vehicle::query()->forceCreate($scope + [
                    'vehicle_number' => $number, 'status' => 'active', 'metadata' => ['revenue_license_expiry' => $expiry],
                ]);
            }
        });

        $path = self::ROOT.'/reports/revenue-licenses';
        $report = $this->getJson($path)->assertOk()->assertJsonPath('header.as_of_date', '2026-09-10')
            ->assertJsonPath('header.warning_days', 30)->json();
        $rows = collect($report['data'])->keyBy('vehicle_no');
        foreach ([
            'TODAY' => ['expiring_soon', 0, 'document'],
            'WARN-LIMIT' => ['expiring_soon', 30, 'document'],
            'NEXT-DAY' => ['active', 31, 'document'],
            'YESTERDAY' => ['expired', -1, 'document'],
            'NO-EXPIRY' => ['missing', null, 'missing_expiry'],
            'WRONG-DATES' => ['missing', null, 'invalid_dates'],
            'ISSUED-LATER' => ['missing', null, 'future_issue'],
            'PENDING-RECORD' => ['missing', null, 'inactive'],
            'MARKED-EXPIRED' => ['expired', null, 'document'],
            'LEGACY-LICENCE' => ['expiring_soon', 30, 'legacy'],
            'BAD-LEGACY' => ['missing', null, 'invalid_dates'],
        ] as $vehicle => $expected) {
            self::assertSame($expected, [$rows[$vehicle]['status'], $rows[$vehicle]['days_remaining'], $rows[$vehicle]['evidence']], $vehicle);
        }
        self::assertSame('LIC-NO-EXPIRY', $rows['NO-EXPIRY']['document_number']);
        self::assertSame('1 day ago', $rows['YESTERDAY']['days_remaining_label']);
        $this->getJson($path.'?status=expiring_soon&warning_days=0')->assertOk()
            ->assertJsonPath('header.warning_days', 0)->assertJsonPath('summary.total_vehicles', 1)
            ->assertJsonPath('data.0.vehicle_no', 'TODAY');
        $this->getJson($path.'?start_date=2026-10-10&end_date=2026-10-10')->assertOk()
            ->assertJsonPath('summary.total_vehicles', 2);
        $query = '?evidence=missing_expiry&vehicle_status=rented&ownership_type=unverified&search=lic-no-expiry';
        $this->getJson($path.$query)->assertOk()->assertJsonPath('summary.total_vehicles', 1)
            ->assertJsonPath('data.0.vehicle_no', 'NO-EXPIRY');
        $this->get($path.'/export/print'.$query)->assertOk()
            ->assertSee(['LIC-NO-EXPIRY', 'Expiry date missing', '2026-08-01'])->assertDontSee(['OLD-EXPIRED', 'LIC-TODAY']);
        $this->getJson(self::ROOT.'/reports/lessee-outstanding')->assertOk()
            ->assertJsonPath('header.as_of_date', '2026-09-10')
            ->assertJsonPath('header.generated_at', '2026-09-10T01:30:00+05:30');

        $this->withTenantExecutionContext($context->tenantId, function () use ($context): void {
            $vehicle = Vehicle::query()->where('vehicle_number', 'TODAY')->firstOrFail();
            $vehicle->forceFill(['registration_number' => 'CAB-0242'])->save();
            $vehicle->documents()->forceCreate([
                'tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId,
                'document_type' => VehicleDocumentType::Insurance, 'document_number' => 'POLICY-TODAY',
                'issued_date' => '2026-01-01', 'expiry_date' => '2026-09-10', 'status' => VehicleDocumentStatus::Active,
            ]);
            $otherUnit = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'POLICY-OTHER', 'name' => 'Other policy branch']);
            $vehicle->documents()->forceCreate([
                'tenant_id' => $context->tenantId, 'organization_unit_id' => $otherUnit,
                'document_type' => VehicleDocumentType::Insurance, 'document_number' => 'OTHER-BRANCH-POLICY',
                'issued_date' => '2026-01-01', 'expiry_date' => '2027-01-01', 'status' => VehicleDocumentStatus::Active,
            ]);
            foreach ([
                [$context->organizationUnitId, 'Documented owner', '2026-01-01 00:00:00', null],
                [$otherUnit, 'Other branch owner', '2026-01-01 00:00:00', null],
                [$context->organizationUnitId, 'Former owner', '2025-01-01 00:00:00', '2026-01-01 00:00:00'],
                [$context->organizationUnitId, 'Future owner', '2027-01-01 00:00:00', null],
            ] as $index => [$branch, $name, $startedAt, $endedAt]) {
                $vehicle->ownerships()->forceCreate([
                    'tenant_id' => $context->tenantId, 'organization_unit_id' => $branch,
                    'owner_type' => 'supplier', 'owner_id' => $index + 1, 'owner_key' => 'supplier:'.($index + 1),
                    'owner_code_snapshot' => 'SUP-'.$index, 'owner_name_snapshot' => $name, 'ownership_type' => 'owned',
                    'started_at' => $startedAt, 'ended_at' => $endedAt,
                ]);
            }
        });
        $insurance = self::ROOT.'/reports/insurance-expiry';
        $this->getJson($insurance.'?status=expiring_soon&warning_days=0')->assertOk()
            ->assertJsonPath('header.report_title', 'Vehicle Insurance Expiry Report')
            ->assertJsonPath('summary.total_vehicles', 1)->assertJsonPath('data.0.document_number', 'POLICY-TODAY')
            ->assertJsonPath('data.0.ownership_records', ['Documented owner']);
        foreach (['cab0242', 'CAB 0242', 'Documented owner'] as $search) {
            $this->getJson($insurance.'?'.http_build_query(['search' => $search]))->assertOk()
                ->assertJsonPath('summary.total_vehicles', 1)->assertJsonPath('data.0.vehicle_no', 'CAB-0242');
        }
        $this->getJson($insurance.'?search=LEGACY-LICENCE')->assertOk()
            ->assertJsonPath('data.0.evidence_label', 'No insurance policy on file');
        $this->get($insurance.'/export/print?status=expiring_soon&warning_days=0')
            ->assertOk()->assertSee(['Policy number', 'POLICY-TODAY', 'Documented owner'])
            ->assertDontSee(['LIC-TODAY', 'OTHER-BRANCH-POLICY', 'Other branch owner', 'Former owner', 'Future owner']);
    }

    public function test_licence_report_paginates_scoped_rows_and_exports_the_full_filtered_result(): void
    {
        [$context] = $this->loginFixture();
        [$otherTenant] = $this->fixture();
        $foreignVehicle = $this->withTenantExecutionContext($otherTenant->tenantId, fn () => Vehicle::query()->forceCreate(['tenant_id' => $otherTenant->tenantId, 'vehicle_number' => 'PAGE-TENANT-PRIVATE', 'status' => 'active']));
        $this->withTenantExecutionContext($context->tenantId, function () use ($context): void {
            $otherUnit = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'LIC-OTHER', 'name' => 'Other licence branch']);
            for ($i = 1; $i <= 52; $i++) {
                $vehicle = Vehicle::query()->forceCreate([
                    'tenant_id' => $context->tenantId, 'vehicle_number' => sprintf('PAGE-LICENCE-%02d', $i), 'status' => 'active',
                ]);
                if ($i === 1) {
                    $vehicle->documents()->forceCreate([
                        'tenant_id' => $context->tenantId, 'organization_unit_id' => $otherUnit,
                        'document_type' => VehicleDocumentType::RevenueLicense, 'document_number' => 'HIDDEN-BRANCH-LICENCE',
                        'expiry_date' => '2027-01-01', 'status' => VehicleDocumentStatus::Active,
                    ]);
                }
            }
            Vehicle::query()->forceCreate([
                'tenant_id' => $context->tenantId, 'organization_unit_id' => $otherUnit, 'vehicle_number' => 'PAGE-OTHER-BRANCH', 'status' => 'active',
            ]);
        });

        $path = self::ROOT.'/reports/revenue-licenses';
        $query = '?search=page-&status=missing';
        $this->getJson($path.$query)->assertOk()->assertJsonPath('pagination.total', 52)->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.evidence', 'no_record');
        $this->getJson($path.$query.'&page=2')->assertOk()->assertJsonPath('pagination.page', 2)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.vehicle_no', 'PAGE-LICENCE-51')->assertJsonPath('summary.missing_count', 52);
        $this->get($path.'/export/html'.$query.'&page=2')->assertOk()
            ->assertSee(['PAGE-LICENCE-01', 'PAGE-LICENCE-52'])->assertDontSee(['PAGE-OTHER-BRANCH', 'HIDDEN-BRANCH-LICENCE', 'PAGE-TENANT-PRIVATE']);
        $this->getJson($path.'?vehicle_id='.$foreignVehicle->id)->assertOk()->assertJsonCount(0, 'data');

        $invalid = '?warning_days=-1&vehicle_status=ready&ownership_type=invalid&evidence=invalid&start_date=2026-12-02&end_date=2026-12-01&page=0';
        foreach ([$path, $path.'/export/pdf'] as $url) {
            $this->getJson($url.$invalid)->assertUnprocessable()
                ->assertJsonValidationErrors(['warning_days', 'vehicle_status', 'ownership_type', 'evidence', 'end_date', 'page'], 'error.details.fields');
        }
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

            $longer = $report->generate($context, array_replace($params, ['start_date' => '2026-09-01', 'end_date' => '2026-09-30']));
            self::assertSame(4, $longer['summary']['supply_days']);
            self::assertSame(2, $longer['summary']['covered_custody_days']);
            self::assertSame(50.0, $longer['summary']['average_utilization_rate']);
            $future = $report->generate($context, array_replace($params, ['start_date' => '2026-09-11', 'end_date' => '2026-09-30']));
            self::assertNull($future['rows'][0]['utilization_rate']);
            self::assertNull($future['summary']['average_utilization_rate']);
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
            self::assertSame(0, $result['summary']['total_agreements']);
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
                'source_type' => 'vehicle_rental_legacy_charge',
                'source_id' => 1,
                'source_document_number' => $agreement->reference,
            ]);

            $paymentId = DB::table('payments')->insertGetId($scope + [
                'payment_number' => 'PAY-TEST-001',
                'direction' => 'inbound',
                'payment_type' => 'customer_receipt',
                'payment_date' => '2026-10-02',
                'total_amount' => '10000.000000',
                'posting_status' => 'posted',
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

            $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00 UTC'), function () use ($service, $context): void {
                $current = $service->generate($context, []);
                self::assertSame('2026-10-01', $current['header']['as_of_date']);
                self::assertSame('50000.00', $current['groups'][0]['invoices'][0]['balance_amount']);
            });

            $afterPayment = $service->generate($context, ['as_of_date' => '2026-10-11', 'aging_bucket' => '31_60']);
            self::assertSame('40000.00', $afterPayment['groups'][0]['invoices'][0]['balance_amount']);
            self::assertSame(31, $afterPayment['groups'][0]['invoices'][0]['age_days']);

            $revenue = app(RentalRevenueReportService::class);
            $filters = ['start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'report_type' => 'invoice_listing'];
            $listing = $revenue->generate($context, $filters + ['agreement_id' => $agreement->id]);
            self::assertSame([$invoiceId], array_column($listing['invoices'], 'invoice_id'));
            self::assertSame([], $revenue->generate($context, $filters + ['agreement_id' => $agreement->id + 1])['invoices']);

            $backdated = Invoice::query()->forceCreate(array_replace($invoiceValues, [
                'invoice_number' => 'POSTED-AFTER-CUTOFF',
                'status' => InvoiceStatus::Posted,
            ]));
            $backdated->sources()->forceCreate($scope + [
                'source_type' => 'vehicle_rental_legacy_charge',
                'source_id' => $agreement->id,
                'source_document_number' => $agreement->reference,
            ]);
            $backdated->balance()->forceCreate($scope + [
                'invoice_total' => '50000.000000', 'remaining_amount' => '50000.000000', 'status' => 'unpaid',
            ]);
            $backdated->postingPlan()->forceCreate($scope + [
                'posting_profile_code' => FinancePostingProfileCode::CustomerRentalInvoice,
                'posting_date' => '2026-10-12',
                'lines' => [],
                'status' => InvoicePostingPlanStatus::Posted,
            ]);
            $beforePosting = $service->generate($context, ['as_of_date' => '2026-10-11', 'agreement_id' => $agreement->id]);
            self::assertSame(['INV-TEST-001'], array_column($beforePosting['groups'][0]['invoices'], 'invoice_number'));
            $onPostingDate = $service->generate($context, ['as_of_date' => '2026-10-12', 'agreement_id' => $agreement->id]);
            self::assertSame(2, $onPostingDate['summary']['total_invoices_count']);

            foreach ([InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed] as $status) {
                $excluded = Invoice::query()->forceCreate(array_replace($invoiceValues, [
                    'invoice_number' => 'EXCLUDED-'.$status->value,
                    'status' => $status,
                    'grand_total' => $status === InvoiceStatus::Reversed ? '0' : '50000',
                ]));
                $excluded->sources()->forceCreate($scope + [
                    'source_type' => 'vehicle_rental_legacy_charge',
                    'source_id' => $agreement->id,
                    'source_document_number' => $agreement->reference,
                ]);
            }
            self::assertSame(2, $service->generate($context, ['as_of_date' => '2026-10-12'])['summary']['total_invoices_count']);

            DB::table('payments')->where('id', $paymentId)->update(['posting_status' => 'reversed']);
            DB::table('payment_allocations')->where('payment_id', $paymentId)->update(['status' => AllocationStatus::Reversed->value]);
            DB::table('invoice_balances')->where('invoice_id', $invoiceId)->update(['paid_amount' => '0', 'remaining_amount' => '50000']);
            DB::table('payment_reversals')->insert($scope + [
                'payment_id' => $paymentId, 'reversal_number' => 'FUTURE-RECEIPT-REVERSAL',
                'finance_reversal_reference' => 'FUTURE-RECEIPT-JOURNAL', 'reversal_date' => '2026-10-04',
                'original_amount' => '10000', 'reversed_amount' => '10000', 'reason' => 'Fixture reversal',
            ]);
            $this->travelTo(CarbonImmutable::parse('2026-10-03 12:00:00 UTC'), function () use ($service, $context): void {
                self::assertSame('40000.00', $service->generate($context, [])['groups'][0]['invoices'][0]['balance_amount']);
            });
            $this->travelTo(CarbonImmutable::parse('2026-10-04 12:00:00 UTC'), function () use ($service, $context): void {
                self::assertSame('50000.00', $service->generate($context, [])['groups'][0]['invoices'][0]['balance_amount']);
            });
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
            self::assertSame([], $ownerData['summary']['by_currency']);

            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $owner = $use->ownerAgreement;
            $recordedRegistration = $owner->vehicle_registration_snapshot;
            Vehicle::query()->whereKey($use->vehicle_id)->update(['registration_number' => 'RENAMED-FLEET-VEHICLE']);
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
                'posting_status' => 'posted',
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
            self::assertSame([], $whtLedgerData['wht_ledger']);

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
            self::assertSame(['OWNER-PAYMENT-001'], array_column($detail1Data['settlements'], 'reference'));
            self::assertSame('500.000000', $detail1Data['settlements'][0]['amount']);
            self::assertSame('2026-09-18', $detail1Data['settlements'][0]['date']);

            // A top-up replaces the active row on its own date. Preserve both period movements.
            $allocation = DB::table('payment_allocations')->where('payment_id', $paymentId)->first();
            DB::table('payment_allocations')->where('id', $allocation->id)->update([
                'status' => AllocationStatus::Reversed->value,
                'active_identity_slot' => null,
                'metadata' => json_encode(['reversal' => ['reversal_date' => '2026-10-03']]),
            ]);
            DB::table('payment_allocations')->insert($scope + [
                'payment_id' => $paymentId,
                'invoice_id' => $billId,
                'invoice_number_snapshot' => 'RENTAL-BILL-001',
                'invoice_exchange_rate_snapshot' => '1.000000',
                'invoice_total' => '2500.000000',
                'invoice_balance_before' => '2500.000000',
                'invoice_balance_after' => '1749.999999',
                'allocated_amount' => '750.000001',
                'previously_allocated_amount' => '500.000000',
                'allocation_date' => '2026-10-03',
                'status' => AllocationStatus::Reversed->value,
                'metadata' => json_encode(['supersedes_allocation_id' => $allocation->id]),
            ]);
            DB::table('payments')->where('id', $paymentId)->update(['posting_status' => 'reversed']);
            DB::table('payment_reversals')->insert($scope + [
                'payment_id' => $paymentId,
                'reversal_number' => 'OWNER-REVERSAL-001',
                'finance_reversal_reference' => 'REV-JRN-001',
                'reversal_date' => '2026-11-04',
                'original_amount' => '1500.000000',
                'reversed_amount' => '1500.000000',
                'reason' => 'Fixture reversal',
            ]);
            $activity = fn (string $date): array => $ownerService->generate($context, [
                'start_date' => $date, 'end_date' => $date, 'report_type' => 'statement_detail_1',
            ]);
            self::assertSame('500.000000', $activity('2026-09-18')['summary']['settlements_by_currency'][0]['amount']);
            $october = $activity('2026-10-03');
            self::assertSame(['Allocation reversal', 'Allocation'], array_column($october['settlements'], 'activity'));
            self::assertSame('250.000001', $october['summary']['settlements_by_currency'][0]['amount']);
            self::assertSame('-750.000001', $activity('2026-11-04')['summary']['settlements_by_currency'][0]['amount']);
            self::assertSame([], $activity('2026-11-05')['settlements']);
            self::assertContains('250.000001', app(RentalFinancialReportTables::class)->owner($october)['tables'][0]['rows'][0]);

            $statement = fn (string $start, string $end): array => $ownerService->generate($context, [
                'start_date' => $start, 'end_date' => $end, 'report_type' => 'vehicle_statement',
            ]);
            $account = $statement('2026-10-01', '2026-10-31');
            self::assertSame('2000.000000', $account['balances'][0]['opening']);
            self::assertSame('-250.000001', $account['balances'][0]['settlements']);
            self::assertSame('1749.999999', $account['balances'][0]['closing']);
            self::assertSame($recordedRegistration, $account['balances'][0]['vehicle_number']);
            self::assertSame('2500.000000', $statement('2026-11-01', '2026-11-30')['balances'][0]['closing']);

            $detail2Data = $ownerService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'statement_detail_2',
            ]);
            self::assertSame('statement_detail_2', $detail2Data['header']['report_type']);
            self::assertSame('RENTAL-BILL-001', $detail2Data['rows'][0]['invoice_number']);
            self::assertSame($recordedRegistration, $detail2Data['rows'][0]['vehicle_number']);
            self::assertSame('2500.000000', $detail2Data['rows'][0]['document_total']);

            DB::table('payment_reversals')->where('payment_id', $paymentId)->delete();
            $incomplete = $statement('2026-10-01', '2026-10-31');
            self::assertNull($incomplete['balances'][0]['closing']);
            self::assertCount(1, $incomplete['statement_issues']);
            $params = ['start_date' => '2026-09-01', 'end_date' => '2026-10-31'];
            $bills = $ownerService->generate($context, $params);
            self::assertFalse($bills['summary']['settlement_coverage_complete']);
            self::assertSame([], $bills['summary']['settlements_by_currency']);
            self::assertStringContainsString('Net settlements require reconciliation', app(RentalFinancialReportTables::class)->owner($bills)['description']);
            self::assertSame(['RENTAL-BILL-001'], array_column($bills['rows'], 'invoice_number'));
            self::assertSame([], $ownerService->generate($context, $params + ['report_type' => 'wht_ledger'])['wht_ledger']);
            try {
                $ownerService->generate($context, $params + ['report_type' => 'statement_detail_1']);
                self::fail('Settlement activity reported a net amount with an undated reversal.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('start_date', $error->errors());
            }

            // An independently posted allocation may have been reversed before the voucher itself.
            DB::table('payment_reversals')->insert($scope + [
                'payment_id' => $paymentId,
                'reversal_number' => 'OWNER-REVERSAL-002',
                'finance_reversal_reference' => 'REV-JRN-002',
                'reversal_date' => '2026-11-04',
                'original_amount' => '1500', 'reversed_amount' => '1500', 'reason' => 'Later voucher reversal',
            ]);
            $independent = DB::table('payment_allocations')->where('payment_id', $paymentId)->where('id', '!=', $allocation->id)->first();
            DB::table('payment_allocations')->where('id', $independent->id)->update([
                'metadata' => json_encode(['finance_posting_reference' => 'ALLOC-ORIGINAL']),
            ]);
            $incomplete = $statement('2026-10-01', '2026-11-30');
            self::assertSame('2000.000000', $incomplete['balances'][0]['opening']);
            self::assertNull($incomplete['balances'][0]['closing']);
            $journalData = $scope + [
                'source_module' => 'payment', 'source_type' => 'payment_allocation', 'source_id' => $independent->id,
            ];
            $original = FinanceJournalEntry::query()->forceCreate($journalData + [
                'journal_number' => 'ALLOC-ORIGINAL', 'journal_date' => '2026-10-03', 'status' => 'reversed',
            ]);
            FinanceJournalEntry::query()->forceCreate($journalData + [
                'journal_number' => 'ALLOC-REVERSAL', 'journal_date' => '2026-10-20',
                'journal_type' => 'reversal', 'status' => 'posted', 'reversal_of_id' => $original->id,
            ]);
            self::assertSame('-750.000001', $activity('2026-10-20')['summary']['settlements_by_currency'][0]['amount']);
            self::assertSame([], $activity('2026-11-04')['settlements']);
            self::assertSame('2500.000000', $statement('2026-10-01', '2026-10-31')['balances'][0]['closing']);

            // Test Rental Revenue - Lessee's All Invoice Listing (Summary)
            $revService = app(RentalRevenueReportService::class);
            $invoiceListingData = $revService->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'report_type' => 'invoice_listing',
            ]);
            self::assertSame('Rental Invoice and Credit Note Listing', $invoiceListingData['header']['report_title']);
            self::assertArrayHasKey('invoices', $invoiceListingData);
            self::assertArrayHasKey('invoice_grand_total', $invoiceListingData['summary']);

            $otherUnit = OrganizationUnitFixture::create([
                'tenant_id' => $context->tenantId, 'code' => 'MOVED-REPORT-VEHICLE', 'name' => 'Vehicle destination branch',
            ]);
            Vehicle::query()->whereKey($use->vehicle_id)->update(['organization_unit_id' => $otherUnit]);
            $movedVehicle = $profitService->generate($context, $params);
            self::assertSame([], $movedVehicle['rows']);
            self::assertSame('2500.000000', $movedVehicle['summary']['unattributed_by_currency'][0]['owner_lease_cost']);
        });
    }

    public function test_owner_statement_combines_vouchers_and_preserves_vehicle_allocations(): void
    {
        [$context, , $ownerInput] = $this->loginFixture(
            [...array_keys(RentalAuthorization::descriptions()), ReportingAuthorizationService::REPORTS_VIEW, ReportingAuthorizationService::REPORTS_EXPORT],
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::REPORTING],
        );
        $vehicleId = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerInput): int {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $secondVehicle = Vehicle::query()->forceCreate($scope + [
                'vehicle_number' => 'STATEMENT-V02', 'registration_number' => 'STATEMENT-V02', 'status' => 'active',
            ]);
            $agreements = app(AgreementService::class);
            $first = $agreements->create(AgreementKind::Owner, $context, $ownerInput);
            $second = $agreements->create(AgreementKind::Owner, $context, array_replace($ownerInput, [
                'reference' => 'STATEMENT-02', 'vehicle_id' => $secondVehicle->id,
            ]));
            $voucher = DB::table('payments')->insertGetId($scope + [
                'payment_number' => 'OWNER-MULTI-VOUCHER', 'payment_type' => 'supplier_payment',
                'direction' => 'outbound', 'party_type' => 'supplier', 'party_id' => $ownerInput['party_id'],
                'payment_date' => '2026-10-03', 'cheque_number' => 'CHEQUE-STATEMENT',
                'total_amount' => '150', 'posting_status' => 'posted',
            ]);
            foreach ([
                [$first, 'PRIOR-BILL', '2026-09-20', '100', InvoiceType::Rental, null],
                [$first, 'OCT-A', '2026-09-29', '80', InvoiceType::Rental, '60'],
                [$second, 'OCT-B', '2026-10-01', '120', InvoiceType::Rental, '90'],
                [$first, 'REPAIR-CREDIT', '2026-10-02', '10', InvoiceType::Credit, null],
            ] as [$agreement, $number, $date, $amount, $type, $payment]) {
                $invoice = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => $number, 'direction' => 'inbound', 'party_type' => 'supplier',
                    'party_code_snapshot' => 'OWNER-QA',
                    'party_id' => $ownerInput['party_id'], 'invoice_type' => $type, 'invoice_date' => $date,
                    'grand_total' => $amount, 'currency_id' => $ownerInput['currency_id'], 'status' => InvoiceStatus::Posted,
                ]);
                $invoice->sources()->forceCreate($scope + [
                    'source_type' => 'vehicle_rental_owner_settlement', 'source_id' => $agreement->id,
                ]);
                if ($number === 'OCT-A') {
                    $invoice->postingPlan()->forceCreate($scope + [
                        'posting_profile_code' => FinancePostingProfileCode::SupplierRentalInvoice,
                        'posting_date' => '2026-10-06', 'lines' => [], 'status' => InvoicePostingPlanStatus::Posted,
                    ]);
                    $invoice->lines()->forceCreate($scope + [
                        'line_number' => 1, 'description' => 'Rental charge', 'quantity' => '1', 'unit_price' => '100', 'line_total' => '100',
                    ]);
                    $invoice->adjustments()->forceCreate($scope + [
                        'name' => 'Recorded workshop offset', 'adjustment_type' => 'discount', 'effect' => 'decrease', 'amount' => '20',
                    ]);
                }
                if ($number === 'REPAIR-CREDIT') {
                    $invoice->lines()->forceCreate($scope + [
                        'line_number' => 1, 'description' => 'Recorded repair deduction', 'quantity' => '1',
                        'unit_price' => '10', 'line_total' => '10',
                    ]);
                }
                if ($payment !== null) {
                    DB::table('payment_allocations')->insert($scope + [
                        'payment_id' => $voucher, 'invoice_id' => $invoice->id,
                        'invoice_number_snapshot' => $number, 'invoice_exchange_rate_snapshot' => '1',
                        'invoice_total' => $amount, 'invoice_balance_before' => $amount, 'allocated_amount' => $payment,
                        'invoice_balance_after' => (string) ((int) $amount - (int) $payment),
                        'allocation_date' => '2026-10-04', 'status' => AllocationStatus::Active->value,
                    ]);
                }
            }

            return $secondVehicle->id;
        });

        $endpoint = self::ROOT.'/reports/owner-disbursements';
        $period = '?start_date=2026-10-01&end_date=2026-10-31';
        $this->getJson($endpoint.$period.'&report_type=owner_statement')->assertOk()
            ->assertJsonCount(1, 'balances')
            ->assertJsonPath('balances.0.opening', '100.000000')
            ->assertJsonPath('balances.0.bills', '200.000000')
            ->assertJsonPath('balances.0.credits', '-10.000000')
            ->assertJsonPath('balances.0.closing', '140.000000')
            ->assertJsonPath('balances.0.owner_code', 'OWNER-QA')
            ->assertJsonCount(1, 'statement_payments')
            ->assertJsonPath('statement_payments.0.amount', '-150.000000')
            ->assertJsonPath('statement_payments.0.tender', 'CHEQUE-STATEMENT')
            ->assertJsonPath('statement_payments.0.payment_date', '2026-10-03')
            ->assertJsonPath('statement_payments.0.date', '2026-10-04')
            ->assertJsonCount(2, 'statement_allocations');
        $this->getJson($endpoint.$period.'&report_type=vehicle_statement')->assertOk()
            ->assertJsonCount(2, 'balances')->assertJsonCount(2, 'statement_payments')
            ->assertJsonPath('statement_lines.1.description', 'Recorded repair deduction')
            ->assertJsonPath('statement_lines.1.line_total', '-10.000000')
            ->assertJsonPath('statement_adjustments.0.name', 'Recorded workshop offset')
            ->assertJsonPath('statement_adjustments.0.type', 'Discount')
            ->assertJsonPath('statement_adjustments.0.amount', '-20.000000');
        $this->getJson($endpoint.$period)->assertOk()
            ->assertJsonPath('tables.1.title', 'Net allocations by currency')
            ->assertJsonPath('summary.settlements_by_currency.0.amount', '150.000000');
        $this->getJson($endpoint.'?start_date=2026-10-01&end_date=2026-10-04&report_type=owner_statement')->assertOk()
            ->assertJsonPath('balances.0.bills', '120.000000')
            ->assertJsonPath('balances.0.settlements', '-150.000000')
            ->assertJsonPath('balances.0.closing', '60.000000');
        $this->getJson($endpoint.$period.'&report_type=vehicle_statement&vehicle_id='.$vehicleId)->assertOk()
            ->assertJsonCount(1, 'balances')->assertJsonPath('balances.0.vehicle_number', 'STATEMENT-V02')
            ->assertJsonPath('balances.0.closing', '30.000000')->assertJsonPath('statement_payments.0.amount', '-90.000000');
        $this->get($endpoint.'/export/print'.$period.'&report_type=vehicle_statement')->assertOk()
            ->assertSee(['A4 portrait', 'Balance brought forward', 'Recorded repair deduction', 'Recorded workshop offset', 'CHEQUE-STATEMENT', 'OWNER-QA']);

        $register = '/api/v1/reports/vehicle-rental.owner-vouchers';
        $voucherDate = '?date_from=2026-10-03&date_to=2026-10-03';
        $this->getJson($register.'/run'.$voucherDate)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_number', 'OWNER-MULTI-VOUCHER')
            ->assertJsonPath('data.0.payment_number_url', fn (string $url): bool => str_starts_with($url, '/payments/'))
            ->assertJsonPath('data.0.bills', 'OCT-A, OCT-B')
            ->assertJsonPath('data.0.tender', 'CHEQUE-STATEMENT');
        $this->getJson($register.'/run?date_from=2026-10-04&date_to=2026-10-04')->assertOk()->assertJsonCount(0, 'data');
        $this->get($register.'/export/print'.$voucherDate)->assertOk()
            ->assertSee(['OWNER-MULTI-VOUCHER', 'OCT-A, OCT-B', 'CHEQUE-STATEMENT']);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerInput): void {
            $otherUnit = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'VOUCHER-BRANCH', 'name' => 'Other voucher branch']);
            foreach ([
                ['OWNER-CASH', $context->organizationUnitId, 'vehicle_rental_owner_payment', 'posted'],
                ['OWNER-REVERSED', $context->organizationUnitId, 'vehicle_rental_owner_payment', 'reversed'],
                ['UNRELATED-SUPPLIER', $context->organizationUnitId, null, 'posted'],
                ['OWNER-DRAFT', $context->organizationUnitId, 'vehicle_rental_owner_payment', 'not_posted'],
                ['HIDDEN-BRANCH-VOUCHER', $otherUnit, 'vehicle_rental_owner_payment', 'posted'],
            ] as [$number, $branch, $source, $status]) {
                DB::table('payments')->insert([
                    'tenant_id' => $context->tenantId, 'organization_unit_id' => $branch,
                    'payment_number' => $number, 'payment_type' => 'supplier_payment', 'source_type' => $source,
                    'direction' => 'outbound', 'party_type' => 'supplier', 'party_id' => $ownerInput['party_id'],
                    'payment_date' => '2026-10-05', 'reference_number' => 'CASH-REFERENCE',
                    'total_amount' => '12.120001', 'posting_status' => $status,
                ]);
            }
        });
        $date = '?date_from=2026-10-05&date_to=2026-10-05';
        $this->getJson($register.'/run'.$date)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.payment_number', 'OWNER-REVERSED')
            ->assertJsonPath('data.1.payment_number', 'OWNER-CASH')
            ->assertJsonPath('data.1.tender', 'CASH-REFERENCE')
            ->assertJsonPath('data.1.total_amount', '12.120001');
        $this->get($register.'/export/print'.$date)->assertOk()
            ->assertSee(['OWNER-CASH', 'OWNER-REVERSED', '12.120001'])
            ->assertDontSee(['UNRELATED-SUPPLIER', 'OWNER-DRAFT', 'HIDDEN-BRANCH-VOUCHER']);
    }

    public function test_posted_reports_reconcile_currency_credit_and_ambiguous_vehicle_attribution(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assertReport', 'assert', 'assertUse')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use): void {
            $agreement = $use->customerAgreement;
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $vehicle = Vehicle::query()->forceCreate($scope + ['vehicle_number' => 'REPORT-REPLACEMENT', 'status' => 'active']);
            VehicleUse::query()->forceCreate($scope + [
                'customer_agreement_id' => $agreement->id,
                'vehicle_id' => $vehicle->id,
                'vehicle_label_snapshot' => 'REPORT-REPLACEMENT',
                'starts_at' => '2026-09-09 00:00:00',
                'starts_at_input' => '2026-09-09T05:30:00+05:30',
                'status' => 'returned',
                'handed_over_at' => '2026-09-09 00:00:00',
                'returned_at' => '2026-09-10 00:00:00',
            ]);
            $currency = CurrencyFixture::create(['code' => 'QZZ', 'decimal_places' => 3]);
            $records = [
                ['REPORT-CHARGE', InvoiceType::Rental, InvoiceStatus::Posted, '200.000000', $agreement->currency_id],
                ['REPORT-CREDIT', InvoiceType::Credit, InvoiceStatus::Posted, '25.000000', $agreement->currency_id],
                ['REPORT-FOREIGN', InvoiceType::Rental, InvoiceStatus::Posted, '10.125000', $currency],
                ['REPORT-DRAFT', InvoiceType::Rental, InvoiceStatus::Draft, '777.000000', $currency],
            ];
            foreach ($records as [$number, $type, $status, $amount, $currencyId]) {
                $invoice = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => $number,
                    'invoice_type' => $type,
                    'status' => $status,
                    'direction' => 'outbound',
                    'party_type' => 'customer',
                    'party_id' => $agreement->customer_id,
                    'invoice_date' => '2026-09-30',
                    'currency_id' => $currencyId,
                    'subtotal' => $amount,
                    'tax_total' => $number === 'REPORT-CHARGE' ? '24.123456' : '0',
                    'grand_total' => $amount,
                ]);
                $invoice->sources()->forceCreate($scope + [
                    'source_type' => 'vehicle_rental_legacy_charge',
                    'source_id' => $agreement->id,
                    'source_document_number' => $agreement->reference,
                ]);
                $invoice->balance()->forceCreate($scope + [
                    'invoice_total' => $amount,
                    'remaining_amount' => $amount,
                    'status' => 'unpaid',
                ]);
                if ($number === 'REPORT-CHARGE') {
                    $invoice->lines()->forceCreate($scope + [
                        'line_number' => 1, 'description' => 'Base rent', 'quantity' => '1', 'unit_price' => '200.123456',
                        'tax_amount' => '22.123456', 'line_total' => '212.123456',
                        'metadata' => [InvoiceTaxMetadata::WITHHOLDING_AMOUNT => '10.123456'],
                    ]);
                    $invoice->adjustments()->forceCreate($scope + [
                        'name' => 'Recorded withholding', 'adjustment_type' => 'withholding',
                        'effect' => 'decrease', 'amount' => '10.123456',
                    ]);
                    $invoice->adjustments()->forceCreate($scope + [
                        'name' => 'Legacy tax decrease', 'adjustment_type' => 'tax', 'effect' => 'decrease', 'amount' => '2',
                    ]);
                    FinanceJournalEntry::query()->forceCreate($scope + [
                        'source_module' => 'invoice',
                        'source_type' => 'invoice',
                        'source_id' => $invoice->id,
                        'journal_number' => 'JRN-REPORT-CHARGE',
                        'journal_date' => '2026-09-30',
                        'status' => 'posted',
                        'total_debit' => $amount,
                        'total_credit' => $amount,
                    ]);
                }
            }

            $filters = ['start_date' => '2026-09-30', 'end_date' => '2026-09-30'];
            $revenueService = app(RentalRevenueReportService::class);
            $revenue = $revenueService->generate($context, $filters);
            self::assertCount(3, $revenue['invoices']);
            self::assertNull($revenue['summary']['invoice_grand_total']);
            self::assertSame('200.123456', $revenue['invoices'][0]['base_rent']);
            self::assertSame('10.000000', $revenue['invoices'][0]['tax_amount']);
            self::assertSame('0.000000', $revenue['invoices'][0]['deductions']);
            self::assertSame(['165.000000', '10.125000'], array_column($revenue['summary']['by_currency'], 'net_of_tax'));
            self::assertSame(['175.123456', '10.125000'], array_column($revenue['summary']['by_currency'], 'net_before_withholding'));

            $profitability = app(VehicleProfitabilityReportService::class)->generate($context, $filters);
            self::assertSame([], $profitability['summary']['by_currency']);
            self::assertSame(['175.123456', '10.125000'], array_column($profitability['summary']['unattributed_by_currency'], 'customer_revenue'));

            $reconcile = app(RentalReconciliationReportService::class);
            $trace = $reconcile->generate($context, $filters);
            $outOfRange = $reconcile->generate($context, $filters + ['page' => 2]);
            self::assertSame(1, $outOfRange['pagination']['page']);
            self::assertSame($trace['rows'], $outOfRange['rows']);
            self::assertSame(3, $trace['summary']['outbound']);
            self::assertSame(3, $trace['summary']['exceptions']);
            self::assertSame('JRN-REPORT-CHARGE', $trace['rows'][0]['journals'][0]['reference']);
            self::assertSame(['Invoice posting plan reference missing'], $trace['rows'][0]['issues']);
            self::assertSame(['REPORT-CHARGE', 'REPORT-CREDIT', 'REPORT-FOREIGN'], array_column($reconcile->generate($context, $filters + ['exceptions_only' => true])['rows'], 'invoice_number'));

            $charge = Invoice::query()->where('invoice_number', 'REPORT-CHARGE')->firstOrFail();
            $journal = FinanceJournalEntry::query()->where('source_id', $charge->id)->firstOrFail();
            $charge->balance()->update(['invoice_total' => '250']);
            FinanceJournalEntry::query()->forceCreate($scope + [
                'source_module' => 'invoice',
                'source_type' => 'invoice',
                'source_id' => $charge->id,
                'journal_number' => 'JRN-REPORT-REVERSAL',
                'journal_date' => '2026-10-01',
                'status' => 'posted',
                'reversal_of_id' => $journal->id,
            ]);
            $row = $reconcile->generate($context, $filters)['rows'][0];
            self::assertContains('Balance record total differs from the document total', $row['issues']);
            self::assertContains('Journal reversal exists for a document that is still posted', $row['issues']);
            self::assertNotContains('More than one posted journal exists for this document', $row['issues']);
            self::assertSame(['JRN-REPORT-CHARGE', 'JRN-REPORT-REVERSAL'], array_column($row['journals'], 'reference'));

            $otherUnit = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'OTHER-RECONCILIATION', 'name' => 'Other branch']);
            $foreignSource = $charge->sources()->forceCreate(array_replace($scope, [
                'organization_unit_id' => $otherUnit,
                'source_type' => 'vehicle_rental_legacy_charge',
                'source_id' => 100,
                'source_document_number' => 'OTHER-BRANCH-REFERENCE',
            ]));
            $document = $revenueService->generate($context, $filters)['invoices'][0];
            self::assertSame([$agreement->reference], array_column($document['sources'], 'reference'));

            $secondAgreement = $agreement->replicate();
            $secondAgreement->forceFill(['reference' => 'REPORT-SECOND-AGREEMENT'])->save();
            $charge->sources()->forceCreate($scope + [
                'source_type' => 'vehicle_rental_legacy_charge',
                'source_id' => $foreignSource->source_id + 1,
                'source_document_number' => $secondAgreement->reference,
            ]);
            $document = $revenueService->generate($context, $filters)['invoices'][0];
            self::assertNull($document['agreement']);
            self::assertNull($document['vehicle']);
            self::assertSame([$agreement->reference, $secondAgreement->reference], array_column($document['sources'], 'reference'));

            $foreign = Invoice::query()->where('invoice_number', 'REPORT-FOREIGN')->firstOrFail();
            $cycle = BillingCycle::query()->forceCreate($scope + [
                'cycle_number' => 'ARCHIVED-VEHICLE-CYCLE',
                'customer_agreement_id' => $agreement->id,
                'period_from' => '2026-09-30',
                'period_until' => '2026-09-30',
                'initial_invoice_id' => $foreign->id,
                'currency_id' => $currency,
            ]);
            $cycle->items()->forceCreate([
                'tenant_id' => $context->tenantId,
                'vehicle_id' => $vehicle->id,
                'item_type' => 'addition',
                'category' => 'other',
                'description' => 'Archived vehicle charge',
            ]);
            $vehicle->delete();
            $documents = collect($revenueService->generate($context, $filters)['invoices'])->keyBy('invoice_number');
            self::assertNull($documents['REPORT-FOREIGN']['vehicle']);
        });
    }

    public function test_shared_rental_catalogue_filters_and_formats_the_same_civil_day(): void
    {
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assert', 'assertUse', 'assertChart')->zeroOrMoreTimes();
        });

        $this->custodyFixture(function ($context, $use, $facts): void {
            app(RunningChartService::class)->create($context, $use->id, $use->row_version, $facts);
            $this->mock(TimezoneResolverInterface::class, function ($mock) use ($context): void {
                $mock->shouldReceive('resolve')->with($context->tenantId, $context->organizationUnitId)->andReturn('Pacific/Honolulu');
            });

            $reports = app(ReportService::class);
            $filters = ['date_from' => '2026-09-06', 'date_to' => '2026-09-06', 'search' => $use->vehicle_label_snapshot];
            foreach (['vehicle-rental.running-chart', 'vehicle-rental.driver-overtime'] as $key) {
                $result = $reports->run($key, $context->tenantId, $context->organizationUnitId, $filters, 10);
                self::assertSame(1, $result['meta']['total']);
                self::assertSame('2026-09-06', $result['data'][0]['starts_at']);
                $document = $reports->document($key, $context->tenantId, $context->organizationUnitId, $filters);
                self::assertSame($result['data'], $document->rows);
            }
            foreach (['vehicle-rental.expenses', 'vehicle-rental.reservations', 'vehicle-rental.lease-installments'] as $key) {
                $columns = collect($reports->definition($key)['columns']);
                self::assertTrue($columns->contains('key', 'currency'));
                self::assertFalse($columns->where('format', 'money')->contains('summarized', true));
            }
        });
    }

    public function test_incident_report_and_export_require_incident_view_permission(): void
    {
        $this->loginFixture([RentalAuthorization::REPORT_VIEW]);
        $filters = '?start_date=2026-09-01&end_date=2026-09-30';

        $this->getJson(self::ROOT.'/reports/incidents-summary'.$filters)->assertForbidden();
        $this->getJson(self::ROOT.'/reports/incidents-summary/export/html'.$filters)->assertForbidden();
        $this->getJson(self::ROOT.'/reports/reconciliation'.$filters)->assertOk();
    }

    public function test_populated_incident_report_and_export_agree_on_review_and_evidence(): void
    {
        [$context, $customerInput, $ownerInput] = $this->loginFixture();
        $incident = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerInput, $ownerInput) {
            $agreements = app(AgreementService::class);
            $customer = $agreements->create(AgreementKind::Customer, $context, $customerInput);
            $owner = $agreements->create(AgreementKind::Owner, $context, $ownerInput);
            $customer = $agreements->change(AgreementKind::Customer, $context, $customer->id, $customer->row_version, AgreementAction::Activate);
            $owner = $agreements->change(AgreementKind::Owner, $context, $owner->id, $owner->row_version, AgreementAction::Activate);
            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customer->id, $customer->row_version, [
                'vehicle_id' => $owner->vehicle_id, 'owner_agreement_id' => $owner->id,
                'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-08T09:00:00+05:30',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-07T09:00:00+05:30', 'odometer' => '100', 'reason' => 'Collected',
            ]);
            $incidents = app(RentalIncidentService::class);
            $incident = $incidents->create($context, [
                'vehicle_use_id' => $use->id, 'expected_use_version' => $use->row_version,
                'incident_type' => 'accident_damage', 'occurred_on' => '2026-09-07',
                'evidence_reference' => 'REVIEW-EXHIBIT-01', 'description' => 'Damage recorded by the rental desk',
            ]);

            return $incidents->review($context, $incident->id, $incident->row_version, IncidentReviewAction::Confirm, 'Evidence reviewed');
        });

        $url = self::ROOT.'/reports/incidents-summary';
        $filters = '?start_date=2026-09-07&end_date=2026-09-07&status=confirmed&incident_type=accident_damage';
        $this->getJson($url.$filters)->assertOk()
            ->assertJsonPath('summary.confirmed_count', 1)
            ->assertJsonPath('rows.0.status_key', 'confirmed')
            ->assertJsonPath('rows.0.status', 'Confirmed')
            ->assertJsonPath('rows.0.reference', $incident->reference)
            ->assertJsonPath('rows.0.evidence_reference', 'REVIEW-EXHIBIT-01');
        $this->get($url.'/export/html'.$filters)->assertOk()
            ->assertSee('Accident / damage')->assertSee('Confirmed')->assertSee('REVIEW-EXHIBIT-01');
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
        $licPrint->assertOk()->assertSee('Vehicle Revenue Licence Expiry Report', false)->assertSee('Print Report');

        // Test Rental Revenue endpoint & print preview
        $revResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/rental-revenue?start_date=2026-09-01&end_date=2026-09-30');
        $revResp->assertOk()->assertJsonStructure(['header', 'summary', 'rows']);

        $revPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/rental-revenue/export/print?start_date=2026-09-01&end_date=2026-09-30');
        $revPrint->assertOk()->assertSee('Rental Revenue', false);

        // Test Lessee Outstanding endpoint & print preview
        $outResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/lessee-outstanding?as_of_date=2026-09-30');
        $outResp->assertOk()->assertJsonStructure(['header', 'summary', 'groups']);

        $outPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/lessee-outstanding/export/print?as_of_date=2026-09-30');
        $outPrint->assertOk()->assertSee('Outstanding', false)->assertSee('Print Analysis');

        // Test Owner Disbursement endpoint & WHT ledger print preview
        $ownerResp = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->getJson(self::ROOT.'/reports/owner-disbursements?start_date=2026-09-01&end_date=2026-09-30&wht_rate=10');
        $ownerResp->assertOk()->assertJsonStructure(['header', 'summary', 'rows', 'wht_ledger']);

        $ownerWhtPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=wht_ledger&wht_rate=10');
        $ownerWhtPrint->assertOk()->assertSee('Recorded Owner Withholding', false);

        // Test Owner Statement Detail I & Detail II print exports
        $ownerDetail1Print = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=statement_detail_1');
        $ownerDetail1Print->assertOk()->assertSee('Owner Settlement Activity', false);

        $ownerDetail2Print = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/owner-disbursements/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=statement_detail_2');
        $ownerDetail2Print->assertOk()->assertSee('Owner Bill Breakdown', false);

        $query = '?start_date=2026-09-01&end_date=2026-09-30';
        $this->getJson(self::ROOT.'/reports/reconciliation'.$query)->assertOk()->assertJsonPath('pagination.total', 0);
        $this->get(self::ROOT.'/reports/reconciliation/export/html'.$query)->assertOk()->assertSee('Rental Document Reconciliation');
        $pdf = $this->get(self::ROOT.'/reports/reconciliation/export/pdf'.$query)->assertOk();
        $pdf->assertHeader('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF', $pdf->getContent());

        // Test Lessee Invoice Listing print export
        $invListingPrint = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)
            ->get(self::ROOT.'/reports/rental-revenue/export/print?start_date=2026-09-01&end_date=2026-09-30&report_type=invoice_listing');
        $invListingPrint->assertOk()->assertSee('Rental Invoice and Credit Note Listing', false);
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
