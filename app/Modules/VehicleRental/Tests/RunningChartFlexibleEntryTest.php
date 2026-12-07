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
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleMode;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Http\Requests\AgreementRequest;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\FleetUtilizationReportService;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RunningChartRegisterService;
use Modules\VehicleRental\Services\RunningChartReportService;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\UsageChargeBilling;
use Modules\VehicleRental\Services\VehicleProfitabilityReportService;
use Modules\VehicleRental\Services\VehicleUseService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class RunningChartFlexibleEntryTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-10T12:00:00+00:00'));
        $this->mock(RentalAuthorization::class, function ($mock): void {
            $mock->shouldReceive('assert')->zeroOrMoreTimes();
            $mock->shouldReceive('assertUse')->zeroOrMoreTimes();
            $mock->shouldReceive('assertChart', 'assertReport')->zeroOrMoreTimes();
            $mock->shouldReceive('assertBilling')->zeroOrMoreTimes();
        });
    }

    public function test_subleased_vehicle_supports_customer_owner_and_combined_entries(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);

            // 1. Customer-specific entry
            $custChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-CUST',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:15:00+05:30',
                'ends_at' => '2026-09-07T11:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '115',
            ]));
            self::assertSame(RunningChartEntryType::Customer, $custChart->entry_type);
            self::assertTrue($custChart->appliesToCustomer());
            self::assertFalse($custChart->appliesToOwner());

            // 2. Owner-specific entry
            $ownerChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-OWNER',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T11:15:00+05:30',
                'ends_at' => '2026-09-07T13:00:00+05:30',
                'start_odometer' => '115',
                'end_odometer' => '130',
            ]));
            self::assertSame(RunningChartEntryType::Owner, $ownerChart->entry_type);
            self::assertFalse($ownerChart->appliesToCustomer());
            self::assertTrue($ownerChart->appliesToOwner());

            // 3. Combined entry
            $combChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-COMB',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-07T13:15:00+05:30',
                'ends_at' => '2026-09-07T16:00:00+05:30',
                'start_odometer' => '130',
                'end_odometer' => '150',
            ]));
            self::assertSame(RunningChartEntryType::Combined, $combChart->entry_type);
            self::assertTrue($combChart->appliesToCustomer());
            self::assertTrue($combChart->appliesToOwner());
        });
    }

    public function test_customer_only_vehicle_use_rejects_owner_entry_and_normalizes_combined(): void
    {
        [$context, $customerData] = $this->fixture();
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            $vehicle = DB::table('vehicles')->where('tenant_id', $context->tenantId)->first();
            DB::table('vehicle_ownerships')->insert([
                'tenant_id' => $context->tenantId,
                'vehicle_id' => $vehicle->id,
                'owner_type' => 'company',
                'owner_key' => 'company',
                'owner_code_snapshot' => 'COMPANY',
                'owner_name_snapshot' => 'Company',
                'ownership_type' => 'company_owned',
                'started_at' => '2026-09-01 00:00:00',
            ]);

            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            // Assign vehicle directly without owner agreement (company fleet)
            $useService = app(VehicleUseService::class);
            $use = $useService->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $vehicle->id,
                'owner_agreement_id' => null,
                'starts_at' => '2026-09-07T09:00:00+05:30',
                'ends_at' => '2026-09-08T09:00:00+05:30',
            ]);
            $use = $useService->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-07T09:00:00+05:30',
                'odometer' => '100',
                'reason' => 'Handover',
            ]);

            $service = app(RunningChartService::class);
            $facts = [
                'reference' => 'FLEET-CHART-1',
                'starts_at' => '2026-09-07T09:30:00+05:30',
                'ends_at' => '2026-09-07T11:30:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '120',
            ];

            // A. Owner-specific entry on customer-only use must fail validation
            try {
                $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                    'entry_type' => RunningChartEntryType::Owner->value,
                ]));
                self::fail('Allowed owner entry on vehicle use without owner agreement');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('entry_type', $e->errors());
            }

            // B. Combined entry gracefully normalizes to Customer-specific
            $chart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'entry_type' => RunningChartEntryType::Combined->value,
            ]));
            self::assertSame(RunningChartEntryType::Customer, $chart->entry_type);
        });
    }

    public function test_api_store_resolves_vehicle_use_from_agreements(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $this->withoutMiddleware();
            $this->app->resolving(AgreementRequest::class, function ($request) use ($context): void {
                $request->attributes->set(config('core.current_tenant.id_attribute', 'current_tenant_id'), $context->tenantId);
                $request->attributes->set(config('core.current_organization_unit.id_attribute', 'current_organization_unit_id'), $context->organizationUnitId);
                $request->attributes->set(config('core.current_user.id_attribute', 'current_user_id'), $context->actorId);
            });

            $payload = [
                'customer_agreement_id' => $use->customer_agreement_id,
                'expected_version' => $use->row_version,
                'entry_type' => 'customer',
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:10:00+05:30',
            ];
            $this->tenantPostJson($context->tenantId, '/api/v1/vehicle-rental/running-charts', array_replace($payload, [
                'expected_version' => 1,
            ]))->assertConflict();
            $this->tenantPostJson($context->tenantId, '/api/v1/vehicle-rental/running-charts', $payload + [
                'owner_agreement_id' => $use->owner_agreement_id + 1,
            ])->assertUnprocessable()->assertJsonValidationErrors('vehicle_use_id');

            // 1. Store via customer_agreement_id without vehicle_use_id
            $resCust = $this->tenantPostJson($context->tenantId, '/api/v1/vehicle-rental/running-charts', [
                'customer_agreement_id' => $use->customer_agreement_id,
                'expected_version' => $use->row_version,
                'reference' => 'API-CUST-RESOLVE',
                'entry_type' => 'customer',
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:10:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '110',
            ])->assertCreated();
            self::assertSame('customer', $resCust->json('data.entry_type'));
            self::assertSame($use->id, $resCust->json('data.vehicle_use.id'));

            // 2. Store via owner_agreement_id without vehicle_use_id
            $resOwner = $this->tenantPostJson($context->tenantId, '/api/v1/vehicle-rental/running-charts', [
                'owner_agreement_id' => $use->owner_agreement_id,
                'expected_version' => $use->row_version,
                'reference' => 'API-OWNER-RESOLVE',
                'entry_type' => 'owner',
                'starts_at' => '2026-09-07T10:20:00+05:30',
                'ends_at' => '2026-09-07T11:20:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ])->assertCreated();
            self::assertSame('owner', $resOwner->json('data.entry_type'));
            self::assertSame($use->id, $resOwner->json('data.vehicle_use.id'));
        });
    }

    public function test_customer_billing_cycle_excludes_owner_only_charts_and_forbids_attachment(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $chartService = app(RunningChartService::class);
            $invoicing = app(TwoStageInvoicingService::class);

            // Create customer, owner, and combined charts and finalize them
            $cChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-C',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '110',
            ]));
            $chartService->change($context, $cChart->id, $cChart->row_version, RunningChartAction::Finalize);

            $oChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-O',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T10:10:00+05:30',
                'ends_at' => '2026-09-07T11:00:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ]));
            $chartService->change($context, $oChart->id, $oChart->row_version, RunningChartAction::Finalize);

            $combChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-BOTH',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-07T11:10:00+05:30',
                'ends_at' => '2026-09-07T12:00:00+05:30',
                'start_odometer' => '120',
                'end_odometer' => '130',
            ]));
            $chartService->change($context, $combChart->id, $combChart->row_version, RunningChartAction::Finalize);

            DB::table('vehicle_rental_customer_agreements')
                ->where('id', $use->customer_agreement_id)
                ->update(['terms' => json_encode(array_merge($use->customerAgreement->terms ?? [], ['base_rate' => '3000']))]);
            $use->customerAgreement->refresh();

            // Create Customer Billing Cycle
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $use->customer_agreement_id, [
                'period_from' => '2026-09-07',
                'period_until' => '2026-09-30',
                'issue_initial_invoice' => false,
                'billing_mode' => BillingCycleMode::WithoutRunningChart->value,
            ]);

            // A. Candidates must include Customer and Combined, but EXCLUDE Owner-only
            $candidates = $invoicing->getCandidateRunningCharts($context, $cycle->id);
            $candidateIds = array_column($candidates, 'id');
            self::assertContains($cChart->id, $candidateIds);
            self::assertContains($combChart->id, $candidateIds);
            self::assertNotContains($oChart->id, $candidateIds, 'Owner-only running chart must not be a candidate for customer cycle');

            // B. Attaching owner-only chart to customer cycle must fail with validation error
            try {
                $invoicing->attachRunningCharts($context, $cycle->id, [$oChart->id], $cycle->row_version);
                self::fail('Owner-only running chart was illegally attached to customer billing cycle');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('chart_ids', $e->errors());
            }

            // C. Attaching Customer and Combined charts succeeds
            $cycle = $invoicing->attachRunningCharts($context, $cycle->id, [$cChart->id, $combChart->id], $cycle->row_version);
            self::assertCount(2, $cycle->charts);
        });
    }

    public function test_owner_settlement_excludes_customer_only_charts(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $chartService = app(RunningChartService::class);
            $settlement = app(OwnerSettlementBillingService::class);

            // Finalize customer-only chart (50 km)
            $cChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-CUST-ONLY',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '150',
                'commercial_km' => '50',
            ]));
            $chartService->change($context, $cChart->id, $cChart->row_version, RunningChartAction::Finalize);

            // Finalize owner-only chart (20 km)
            $oChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-OWN-ONLY',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T10:10:00+05:30',
                'ends_at' => '2026-09-07T11:00:00+05:30',
                'start_odometer' => '150',
                'end_odometer' => '170',
                'commercial_km' => '20',
            ]));
            $chartService->change($context, $oChart->id, $oChart->row_version, RunningChartAction::Finalize);

            // Preview owner settlement
            $preview = $settlement->previewOwnerSettlementBill(
                $context,
                $use->owner_agreement_id,
                [
                    'start_date' => '2026-09-07',
                    'end_date' => '2026-09-30',
                    'wht_rate' => '0.000000',
                ]
            );

            // Telematics commercial km for owner settlement must be 20 km (NOT 70 km!)
            self::assertSame('20.000000', $preview['telematics']['commercial_km']);
            self::assertSame(1, $preview['telematics']['trips_count']);
        });
    }

    public function test_usage_charge_billing_guards_commercial_sides(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $chartService = app(RunningChartService::class);
            $usageBilling = app(UsageChargeBilling::class);

            $oChart = $chartService->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-OWNER-GUARD',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '120',
                'commercial_km' => '20',
            ]));
            $chartService->change($context, $oChart->id, $oChart->row_version, RunningChartAction::Finalize);

            // Customer billing preview must fail on owner-only chart
            try {
                $usageBilling->previewMileage(AgreementKind::Customer, $context, $oChart->id);
                self::fail('Allowed customer usage charge on owner-only chart');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('chart', $e->errors());
            }

            // Owner billing preview succeeds
            $preview = $usageBilling->previewMileage(AgreementKind::Owner, $context, $oChart->id);
            self::assertArrayHasKey('agreement', $preview);
        });
    }

    public function test_register_filters_by_entry_type(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);
            $register = app(RunningChartRegisterService::class);

            $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'REG-CUST',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '110',
            ]));

            $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'REG-OWN',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T10:10:00+05:30',
                'ends_at' => '2026-09-07T11:01:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ]));

            $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'REG-COMB',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-07T11:10:00+05:30',
                'ends_at' => '2026-09-07T12:00:00+05:30',
                'start_odometer' => '120',
                'end_odometer' => '130',
            ]));

            // Filter by Customer entry type
            $custOnly = $register->list($context, ['entry_type' => 'customer'], 10);
            self::assertSame(1, $custOnly->total());
            self::assertSame('REG-CUST', $custOnly->items()[0]->reference);

            // Filter by Owner entry type
            $ownOnly = $register->list($context, ['entry_type' => 'owner'], 10);
            self::assertSame(1, $ownOnly->total());
            self::assertSame('REG-OWN', $ownOnly->items()[0]->reference);

            // Filter by Combined entry type
            $combOnly = $register->list($context, ['entry_type' => 'combined'], 10);
            self::assertSame(1, $combOnly->total());
            self::assertSame('REG-COMB', $combOnly->items()[0]->reference);
        });
    }

    public function test_draft_update_can_change_entry_type(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);

            $chart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'DRAFT-TYPE-UPDATE',
                'entry_type' => RunningChartEntryType::Customer->value,
            ]));
            self::assertSame(RunningChartEntryType::Customer, $chart->entry_type);

            $updated = $service->change($context, $chart->id, $chart->row_version, RunningChartAction::Update, [
                'entry_type' => RunningChartEntryType::Combined->value,
            ]);
            self::assertSame(RunningChartEntryType::Combined, $updated->entry_type);
        });
    }

    public function test_report_sheet_modes_filter_by_entry_type(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);
            $reports = app(RunningChartReportService::class);

            $cChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'REP-CUST',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:10:00+05:30',
                'ends_at' => '2026-09-07T10:00:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '110',
            ]));
            $service->change($context, $cChart->id, $cChart->row_version, RunningChartAction::Finalize);

            $oChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'REP-OWN',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T10:10:00+05:30',
                'ends_at' => '2026-09-07T11:00:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ]));
            $service->change($context, $oChart->id, $oChart->row_version, RunningChartAction::Finalize);

            // Generate Lessee Report: must exclude REP-OWN
            $lesseeReport = $reports->generate($context, [
                'agreement_id' => $use->customer_agreement_id,
                'start_date' => '2026-09-07',
                'end_date' => '2026-09-07',
                'sheet_mode' => 'lessee',
            ]);
            self::assertSame(10, $lesseeReport['summary']['total_comparative_mileage']); // only 10 km from REP-CUST

            // Generate Owner Report: must exclude REP-CUST
            $ownerReport = $reports->generate($context, [
                'agreement_id' => $use->owner_agreement_id,
                'start_date' => '2026-09-07',
                'end_date' => '2026-09-07',
                'sheet_mode' => 'owner',
            ]);
            self::assertSame(10, $ownerReport['summary']['total_comparative_mileage']); // only 10 km from REP-OWN
        });
    }

    public function test_customer_and_owner_entries_can_coexist_and_finalize_for_same_period_on_subleased_vehicle(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);

            // Customer entry for morning trip (e.g. customer commercial use 105 to 135) with Driver John
            $custChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-CUST-COEXIST',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T09:30:00+05:30',
                'ends_at' => '2026-09-07T12:30:00+05:30',
                'start_odometer' => '105',
                'end_odometer' => '135',
                'driver_identity_source' => 'external',
                'driver_name_snapshot' => 'Driver John',
                'driver_reference_snapshot' => 'DRV-JOHN-01',
            ]));
            $service->change($context, $custChart->id, $custChart->row_version, RunningChartAction::Finalize);

            // Owner entry for the same trip with the same Driver John
            $ownerChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-OWNER-COEXIST',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T09:15:00+05:30',
                'ends_at' => '2026-09-07T12:45:00+05:30',
                'start_odometer' => '100',
                'end_odometer' => '140',
                'driver_identity_source' => 'external',
                'driver_name_snapshot' => 'Driver John',
                'driver_reference_snapshot' => 'DRV-JOHN-01',
            ]));
            $service->change($context, $ownerChart->id, $ownerChart->row_version, RunningChartAction::Finalize);

            self::assertSame(RunningChartStatus::Finalized, $custChart->fresh()->status);
            self::assertSame(RunningChartStatus::Finalized, $ownerChart->fresh()->status);

            $nextTrip = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-OWNER-NEXT-TRIP',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T12:45:00+05:30',
                'ends_at' => '2026-09-07T13:45:00+05:30',
                'start_odometer' => '140',
                'end_odometer' => '160',
            ]));
            $service->change($context, $nextTrip->id, $nextTrip->row_version, RunningChartAction::Finalize);
            $period = ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'];
            self::assertSame(60, app(FleetUtilizationReportService::class)->generate($context, $period)['summary']['total_distance_km']);
            self::assertSame('50.000', app(VehicleProfitabilityReportService::class)->generate($context, $period)['summary']['fleet_total_distance_km']);

            // 1. Another customer chart on the SAME vehicle in that period MUST fail with timeline conflict
            $duplicateCust = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-CUST-DUP',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T10:00:00+05:30',
                'ends_at' => '2026-09-07T11:00:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ]));
            try {
                $service->change($context, $duplicateCust->id, $duplicateCust->row_version, RunningChartAction::Finalize);
                self::fail('Allowed duplicate overlapping customer running chart');
            } catch (ConflictHttpException $e) {
                self::assertStringContainsString('Finalized usage already covers this vehicle period', $e->getMessage());
            }

            // 2. A combined chart on the same vehicle in that period MUST fail with timeline conflict
            $duplicateComb = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-COMB-DUP',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-07T10:00:00+05:30',
                'ends_at' => '2026-09-07T11:02:00+05:30',
                'start_odometer' => '110',
                'end_odometer' => '120',
            ]));
            try {
                $service->change($context, $duplicateComb->id, $duplicateComb->row_version, RunningChartAction::Finalize);
                self::fail('Allowed overlapping combined running chart over customer/owner usage');
            } catch (ConflictHttpException $e) {
                self::assertStringContainsString('Finalized usage already covers this vehicle period', $e->getMessage());
            }

            self::assertTrue(true);
        });
    }

    public function test_cancelled_use_and_draft_agreement_cannot_create_or_finalize_charts(): void
    {
        $this->custodyFixture(function ($context, $use, $facts): void {
            $service = app(RunningChartService::class);
            $useService = app(VehicleUseService::class);

            // Draft chart created while in custody
            $draftChart = $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                'reference' => 'CHART-CANCEL-CHECK',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-07T14:00:00+05:30',
                'ends_at' => '2026-09-07T16:00:00+05:30',
                'start_odometer' => '200',
                'end_odometer' => '220',
            ]));

            // If the vehicle use is cancelled in the background:
            DB::table('vehicle_rental_uses')->where('id', $use->id)->update([
                'status' => 'cancelled',
            ]);

            // 1. Attempting to finalize draft chart on cancelled use must fail
            try {
                $service->change($context, $draftChart->id, $draftChart->row_version, RunningChartAction::Finalize);
                self::fail('Allowed finalizing running chart on cancelled vehicle use');
            } catch (ValidationException $e) {
                self::assertTrue($e->validator->errors()->has('status') || $e->validator->errors()->has('period'));
            }

            // 2. Attempting to create new chart on cancelled use must fail
            try {
                $service->create($context, $use->id, $use->row_version, array_replace($facts, [
                    'reference' => 'CHART-NEW-CANCELLED',
                    'starts_at' => '2026-09-07T14:00:00+05:30',
                    'ends_at' => '2026-09-07T16:00:00+05:30',
                ]));
                self::fail('Allowed creating chart on cancelled vehicle use');
            } catch (ValidationException $e) {
                self::assertTrue($e->validator->errors()->has('status') || $e->validator->errors()->has('period'));
            }
        });
    }
}
