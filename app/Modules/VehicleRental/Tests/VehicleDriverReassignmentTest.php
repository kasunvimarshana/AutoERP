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
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\ReassignmentType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\VehicleRentalReassignment;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\VehicleDriverReassignmentService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class VehicleDriverReassignmentTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_driver_reassignment_on_running_chart_records_immutable_audit_log(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $driver1Id = DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'employee_number' => 'DRV-001',
                'first_name' => 'John',
                'display_name' => 'John Doe',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $driver2Id = DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'employee_number' => 'DRV-002',
                'first_name' => 'Jane',
                'display_name' => 'Jane Smith',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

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
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-REASSIGN-01',
                'starts_at' => '2026-09-08T08:00:00+00:00',
                'ends_at' => '2026-09-08T18:00:00+00:00',
                'start_odometer' => '10000.000000',
                'end_odometer' => '10200.000000',
                'driver_identity_source' => 'employee',
                'driver_employee_id' => $driver1Id,
                'driver_name_snapshot' => 'John Doe',
            ]);

            $reassignmentService = app(VehicleDriverReassignmentService::class);
            $reassignment = $reassignmentService->reassignRunningChartDriver(
                $context,
                $chart->id,
                $driver2Id,
                'Driver sick, replaced by standby driver',
                (int) $chart->row_version
            );

            $this->assertSame(ReassignmentType::DriverReassignment, $reassignment->reassignment_type);
            $this->assertSame($driver1Id, (int) $reassignment->previous_driver_employee_id);
            $this->assertSame($driver2Id, (int) $reassignment->new_driver_employee_id);
            $this->assertSame('Driver sick, replaced by standby driver', $reassignment->reason);

            $chart->refresh();
            $this->assertSame($driver2Id, (int) $chart->driver_employee_id);

            // Verify in database audit table
            $exists = VehicleRentalReassignment::query()
                ->where('running_chart_id', $chart->id)
                ->where('new_driver_employee_id', $driver2Id)
                ->exists();
            $this->assertTrue($exists);
        });
    }

    public function test_driver_reassignment_rejects_driver_booked_on_overlapping_trip(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $driverId = DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'employee_number' => 'DRV-BUSY',
                'first_name' => 'Busy',
                'display_name' => 'Busy Driver',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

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
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            // Chart 1 already has this driver
            $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-CHART-1',
                'starts_at' => '2026-09-08T08:00:00+00:00',
                'ends_at' => '2026-09-08T18:00:00+00:00',
                'driver_identity_source' => 'employee',
                'driver_employee_id' => $driverId,
            ]);

            // Chart 2 with overlapping time
            $chart2 = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-CHART-2',
                'starts_at' => '2026-09-08T10:00:00+00:00',
                'ends_at' => '2026-09-08T16:00:00+00:00',
            ]);

            $reassignmentService = app(VehicleDriverReassignmentService::class);

            $this->expectException(ValidationException::class);
            $reassignmentService->reassignRunningChartDriver(
                $context,
                $chart2->id,
                $driverId,
                'Reassign to busy driver',
                (int) $chart2->row_version
            );
        });
    }

    public function test_mid_period_vehicle_replacement_returns_previous_use_and_rebalances_owner_rent(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = ['base_rate' => '25000.000000'];
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $vehicle2Id = DB::table('vehicles')->insertGetId([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'REPLACE-VEH-02',
                'registration_number' => 'WP-CAD-5566',
                'status' => 'active',
            ]);

            $ownerData2 = array_replace($ownerData, [
                'reference' => 'AG-OWNER-2',
                'vehicle_id' => $vehicle2Id,
            ]);
            $ownerAg2 = $agreements->create(AgreementKind::Owner, $context, $ownerData2);
            $ownerAg2 = $agreements->change(AgreementKind::Owner, $context, $ownerAg2->id, $ownerAg2->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '5000.000000',
                'reason' => 'Handover',
            ]);

            $reassignmentService = app(VehicleDriverReassignmentService::class);
            $reassignment = $reassignmentService->replaceVehicle($context, $use->id, [
                'cutover_at' => '2026-09-15T12:00:00+00:00',
                'return_odometer' => '6500.000000',
                'new_vehicle_id' => $vehicle2Id,
                'new_owner_agreement_id' => $ownerAg2->id,
                'new_handover_odometer' => '1000.000000',
                'ends_at' => '2026-09-28T18:00:00+00:00',
                'notes' => 'Replacement supplied through September 28',
                'reason' => 'Engine breakdown on highway',
            ], (int) $use->row_version);

            $this->assertSame(ReassignmentType::VehicleReplacement, $reassignment->reassignment_type);
            $this->assertSame($ownerData['vehicle_id'], (int) $reassignment->previous_vehicle_id);
            $this->assertSame($vehicle2Id, (int) $reassignment->new_vehicle_id);
            $this->assertSame('2026-09-28T18:00:00+00:00', $reassignment->vehicleUse->ends_at_input);
            $this->assertSame('Replacement supplied through September 28', $reassignment->vehicleUse->notes);
            $this->assertSame($use->id, $reassignment->vehicleUse->replaces_use_id);

            // Previous use is now Returned
            $use->refresh();
            $this->assertSame(VehicleUseStatus::Returned, $use->status);
            $this->assertEqualsWithDelta(6500.0, (float) $use->return_odometer, 0.01);

            // Financial rebalancing created an unearned rent adjustment for lessor
            $adj = AgreementAdjustment::query()->where('owner_agreement_id', $ownerAg->id)->first();
            $this->assertNotNull($adj);
            $this->assertSame('credit_note', $adj->adjustment_type->value);
            $this->assertGreaterThan(0, (float) $adj->amount);
        });
    }

    public function test_reassign_vehicle_use_driver_updates_future_charts_and_records_audit(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $driver1Id = DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'employee_number' => 'DRV-USE-01',
                'first_name' => 'Original',
                'display_name' => 'Original Driver',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $driver2Id = DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'employee_number' => 'DRV-USE-02',
                'first_name' => 'Replacement',
                'display_name' => 'Replacement Driver',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '10000.000000',
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            // Chart 1: past trip on Sept 5
            $chart1 = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-USE-01',
                'starts_at' => '2026-09-05T08:00:00+00:00',
                'ends_at' => '2026-09-05T18:00:00+00:00',
                'start_odometer' => '10000.000000',
                'end_odometer' => '10100.000000',
                'driver_identity_source' => 'employee',
                'driver_employee_id' => $driver1Id,
                'driver_name_snapshot' => 'Original Driver',
            ]);

            // Chart 2: future trip on Sept 16
            $chart2 = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-USE-02',
                'starts_at' => '2026-09-16T08:00:00+00:00',
                'ends_at' => '2026-09-16T18:00:00+00:00',
                'start_odometer' => '10100.000000',
                'end_odometer' => '10250.000000',
                'driver_identity_source' => 'employee',
                'driver_employee_id' => $driver1Id,
                'driver_name_snapshot' => 'Original Driver',
            ]);

            $reversed = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-USE-REVERSED',
                'starts_at' => '2026-09-17T08:00:00+00:00',
                'ends_at' => '2026-09-17T18:00:00+00:00',
                'driver_identity_source' => 'employee',
                'driver_employee_id' => $driver1Id,
            ]);
            $reversed = $charts->change($context, $reversed->id, $reversed->row_version, RunningChartAction::Finalize);
            $reversed = $charts->change($context, $reversed->id, $reversed->row_version, RunningChartAction::Reverse, reason: 'Duplicate travel record');

            $reassignmentService = app(VehicleDriverReassignmentService::class);
            $reassignment = $reassignmentService->reassignVehicleUseDriver(
                $context,
                $use->id,
                $driver2Id,
                '2026-09-15T00:00:00+00:00',
                'Driver shift change starting Sept 15',
                (int) $use->row_version,
            );

            $this->assertSame(ReassignmentType::DriverReassignment, $reassignment->reassignment_type);
            $this->assertSame($driver2Id, (int) $reassignment->new_driver_employee_id);
            $this->assertSame($use->id, (int) $reassignment->vehicle_use_id);

            // Chart 1 (prior to cutover) remains with original driver
            $chart1->refresh();
            $this->assertSame($driver1Id, (int) $chart1->driver_employee_id);
            $this->assertSame('Original Driver', $chart1->driver_name_snapshot);

            // Chart 2 (at/after cutover) updated to replacement driver
            $chart2->refresh();
            $this->assertSame($driver2Id, (int) $chart2->driver_employee_id);
            $this->assertSame('Replacement Driver', $chart2->driver_name_snapshot);
            $this->assertSame($driver1Id, $reversed->fresh()->driver_employee_id);

            $previousVersion = $use->row_version;
            $use->refresh();
            $this->assertSame($previousVersion + 1, $use->row_version);

            $newChart = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-USE-03',
                'starts_at' => '2026-09-20T08:00:00+00:00',
                'ends_at' => '2026-09-20T18:00:00+00:00',
            ]);
            $this->assertSame($use->row_version, $newChart->vehicle_use_version);
            $this->assertSame($previousVersion, $chart2->vehicle_use_version);
            $finalizedChart = $charts->change($context, $chart2->id, $chart2->row_version, RunningChartAction::Finalize);
            $this->assertSame($use->row_version, $finalizedChart->vehicle_use_version);

            $revision = $use->history()->where('row_version', $use->row_version)->firstOrFail();
            $this->assertSame(VehicleUseAction::ReassignDriver->value, $revision->action);
            $this->assertSame($context->actorId, (int) $revision->actor_id);
            $this->assertSame($reassignment->reason, $revision->reason);
            $this->assertSame($use->attributesToArray(), $revision->snapshot);
        });
    }

    public function test_reassignments_index_http_endpoint_returns_audit_list_without_reason_validation_error(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '5000.000000',
                'reason' => 'Handover',
            ]);

            $reassignment = new VehicleRentalReassignment;
            $reassignment->tenant_id = $context->tenantId;
            $reassignment->reassignment_type = ReassignmentType::VehicleReplacement;
            $reassignment->customer_agreement_id = $customerAg->id;
            $reassignment->vehicle_use_id = $use->id;
            $reassignment->reason = 'Operational vehicle swap';
            $reassignment->occurred_at = now();
            $reassignment->save();

            $secondOrg = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'RENTAL-SECOND', 'name' => 'Rentals second branch']);
            $otherContext = new AgreementContext($context->tenantId, $secondOrg, $context->actorId);
            $otherAgreement = $agreements->create(AgreementKind::Customer, $otherContext, array_replace($customerData, [
                'reference' => 'REASSIGN-OTHER-BRANCH',
            ]));
            $otherReassignment = $reassignment->replicate();
            $otherReassignment->customer_agreement_id = $otherAgreement->id;
            $otherReassignment->vehicle_use_id = null;
            $otherReassignment->reason = 'Other organization swap';
            $otherReassignment->save();
        });

        // Query reassignments via GET without reason input - must return 200 OK
        $this->getJson('/api/v1/vehicle-rental/reassignments?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reason', 'Operational vehicle swap')
            ->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/vehicle-rental/reassignments?per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_vehicle_replacement_records_adjustment_history_for_unearned_owner_rent(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $customerAg = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['terms'] = ['base_rate' => '20000.000000'];
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $vehicle2Id = DB::table('vehicles')->insertGetId([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'V-REP-02',
                'registration_number' => 'WP-REP-2222',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $ownerData2 = $ownerData;
            $ownerData2['reference'] = 'AG-OWN-REP-02';
            $ownerData2['vehicle_id'] = $vehicle2Id;
            $ownerAg2 = $agreements->create(AgreementKind::Owner, $context, $ownerData2);
            $ownerAg2 = $agreements->change(AgreementKind::Owner, $context, $ownerAg2->id, $ownerAg2->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $customerAg->id, $customerAg->row_version, [
                'vehicle_id' => $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '5000.000000',
                'reason' => 'Handover',
            ]);

            $reassignmentService = app(VehicleDriverReassignmentService::class);
            $reassignment = $reassignmentService->replaceVehicle($context, $use->id, [
                'cutover_at' => '2026-09-15T12:00:00+00:00',
                'return_odometer' => '6500.000000',
                'new_vehicle_id' => $vehicle2Id,
                'new_owner_agreement_id' => $ownerAg2->id,
                'new_handover_odometer' => '1000.000000',
                'reason' => 'Mid-month replacement',
            ], (int) $use->row_version);

            $this->assertSame(ReassignmentType::VehicleReplacement, $reassignment->reassignment_type);

            // Verify AgreementAdjustment and AgreementAdjustmentHistory created
            $adj = AgreementAdjustment::query()->where('owner_agreement_id', $ownerAg->id)->first();
            $this->assertNotNull($adj);
            $history = AgreementAdjustmentHistory::query()->where('adjustment_id', $adj->id)->first();
            $this->assertNotNull($history);
            $this->assertSame('draft', $history->from_status->value);
            $this->assertSame('authorized', $history->to_status->value);
        });
    }
}
