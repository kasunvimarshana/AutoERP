<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\VehicleRental\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\Payment;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalReservationStatus;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalExpenseService;
use Modules\VehicleRental\Services\RentalReservationService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class RentalWorkReportTest extends TestCase
{
    use BuildsRentalFixture, RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental/reports/work/';

    public function test_operational_reports_use_civil_dates_current_states_and_active_organization(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-10T12:00:00Z'));
        [$context, $customer, $owner] = $this->loginFixture();
        [$dispatch, $reservation] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customer, $owner): array {
            $agreements = app(AgreementService::class);
            $cus = $agreements->create(AgreementKind::Customer, $context, $customer);
            $own = $agreements->create(AgreementKind::Owner, $context, $owner);
            $cus = $agreements->change(AgreementKind::Customer, $context, $cus->id, $cus->row_version, AgreementAction::Activate);
            $own = $agreements->change(AgreementKind::Owner, $context, $own->id, $own->row_version, AgreementAction::Activate);
            $uses = app(VehicleUseService::class);
            $plan = ['vehicle_id' => $own->vehicle_id, 'owner_agreement_id' => $own->id];
            $dispatch = $uses->plan($context, $cus->id, $cus->row_version, $plan + [
                'starts_at' => '2026-09-09T00:00:00+05:30', 'ends_at' => '2026-09-09T01:00:00+05:30',
            ]);
            $open = $uses->plan($context, $cus->id, $cus->row_version, $plan + ['starts_at' => '2026-09-10T09:00:00+05:30']);
            $uses->transition($context, $open->id, $open->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-10T09:00:00+05:30', 'odometer' => '100', 'reason' => 'Pickup',
            ]);
            $otherBranch = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'OTHER', 'name' => 'Other Branch']);
            $reservations = app(RentalReservationService::class);
            $input = [
                'customer_id' => $customer['party_id'], 'currency_id' => $customer['currency_id'],
                'rental_mode' => 'self_drive', 'billing_cycle' => 'daily',
                'requested_start_at' => '2026-09-09T00:00:00+05:30', 'requested_end_at' => '2026-09-12T17:00:00+05:30',
            ];
            $reservation = $reservations->create($input, $context->tenantId, $context->organizationUnitId, $context->actorId);
            $reservation = $reservations->transition($reservation, RentalReservationStatus::Confirmed, $reservation->row_version, $context->actorId, 'Booking confirmed');
            $other = $reservations->create($input, $context->tenantId, $otherBranch, $context->actorId);
            $reservations->transition($other, RentalReservationStatus::Confirmed, $other->row_version, $context->actorId, 'Other branch');
            $reservations->create($input, $context->tenantId, $context->organizationUnitId, $context->actorId);

            return [$dispatch, $reservation];
        });
        $this->mock(TimezoneResolverInterface::class, function ($mock) use ($context): void {
            $mock->shouldReceive('resolve')->andReturn('Asia/Colombo');
            $mock->shouldReceive('now')->with($context->tenantId, $context->organizationUnitId)
                ->andReturn(CarbonImmutable::now('Asia/Colombo'));
        });

        $day = '?start_date=2026-09-09&end_date=2026-09-09';
        $this->getJson(self::ROOT.'dispatch-schedule'.$day)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.0.0', $dispatch->vehicle_label_snapshot)->assertJsonPath('tables.0.rows.0.6', 'Overdue');
        $this->getJson(self::ROOT.'return-schedule'.$day)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.0.6', 'No return date');
        $this->getJson(self::ROOT.'reservation-pipeline'.$day.'&page=99')->assertOk()
            ->assertJsonPath('pagination.page', 1)->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.0.0', $reservation->reservation_number);
        $today = '?start_date=2026-09-10&end_date=2026-09-10';
        $this->getJson(self::ROOT.'dispatch-schedule'.$today)->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson(self::ROOT.'dispatch-schedule'.$today.'&include_earlier=1')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->get(self::ROOT.'reservation-pipeline/export/html'.$day.'&page=99')->assertOk()->assertSee($reservation->reservation_number);
        $pdf = $this->get(self::ROOT.'return-schedule/export/pdf'.$day)->assertOk()->assertHeader('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_renewals_billing_and_expense_reports_show_scoped_recorded_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-10T12:00:00Z'));
        [$context, $customer, $owner] = $this->loginFixture();
        [$customerRef, $ownerRef, $successorRef, $cycleNumber, $expenseNumber] = $this->withTenantExecutionContext(
            $context->tenantId, function () use ($context, $customer, $owner): array {
                $agreements = app(AgreementService::class);
                $customer = array_replace($customer, ['ends_on' => '2026-09-30', 'terms' => ['base_rate' => '1000']]);
                $cus = $agreements->create(AgreementKind::Customer, $context, $customer);
                $own = $agreements->create(AgreementKind::Owner, $context, array_replace($owner, [
                    'ends_on' => '2026-09-30', 'terms' => ['base_rate' => '800'],
                ]));
                $cus = $agreements->change(AgreementKind::Customer, $context, $cus->id, $cus->row_version, AgreementAction::Activate);
                $own = $agreements->change(AgreementKind::Owner, $context, $own->id, $own->row_version, AgreementAction::Activate);
                $successor = $agreements->successor(AgreementKind::Customer, $context, $cus->id, $cus->row_version, [
                    'reference' => 'SUCCESSOR-01', 'agreed_on' => '2026-09-10', 'starts_on' => '2026-10-01', 'reason' => 'Renewal',
                ]);
                $billing = app(TwoStageInvoicingService::class);
                $period = ['period_from' => '2026-09-07', 'period_until' => '2026-09-30'];
                $cycle = $billing->createCycle(AgreementKind::Customer, $context, $cus->id, $period);
                $ownerCycle = $billing->createCycle(AgreementKind::Owner, $context, $own->id, $period);
                $ownerCycle->status = BillingCycleStatus::Cancelled;
                $ownerCycle->save();

                $expenses = app(RentalExpenseService::class);
                $expense = $expenses->create([
                    'vehicle_id' => $own->vehicle_id, 'expense_type' => 'toll', 'expense_date' => '2026-09-08',
                    'currency_id' => $cus->currency_id, 'net_amount' => '32.260125',
                ], $context->tenantId, $context->organizationUnitId, $context->actorId);
                foreach ([RentalExpenseStatus::Submitted, RentalExpenseStatus::Approved] as $status) {
                    $expense = $expenses->transition($expense, $status, $expense->row_version, $context->actorId);
                }
                $expenses->transition($expense, RentalExpenseStatus::Allocated, $expense->row_version, $context->actorId, [
                    ['allocation_type' => 'customer_recovery', 'target_customer_agreement_id' => $cus->id, 'net_amount' => '20.260125'],
                    ['allocation_type' => 'company_cost', 'net_amount' => '12'],
                ]);

                return [$cus->reference, $own->reference, $successor->reference, $cycle->cycle_number, $expense->expense_number];
            });

        $expiry = '?start_date=2026-09-30&end_date=2026-09-30';
        $this->getJson(self::ROOT.'customer-renewals'.$expiry)->assertOk()->assertJsonPath('tables.0.rows.0.0', $customerRef)
            ->assertJsonPath('tables.0.rows.0.4', $successorRef)->assertJsonPath('tables.0.rows.0.5', 'Draft');
        $this->getJson(self::ROOT.'owner-renewals'.$expiry)->assertOk()->assertJsonPath('tables.0.rows.0.0', $ownerRef);
        $overlap = '?start_date=2026-09-09&end_date=2026-09-12';
        $this->getJson(self::ROOT.'customer-billing-cycles'.$overlap.'&unfinished_only=1')->assertOk()
            ->assertJsonPath('tables.0.rows.0.0', $cycleNumber)->assertJsonPath('tables.0.rows.0.5', 'Draft');
        $this->getJson(self::ROOT.'owner-billing-cycles'.$overlap.'&unfinished_only=1')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson(self::ROOT.'owner-billing-cycles'.$overlap)->assertOk()->assertJsonPath('tables.0.rows.0.5', 'Cancelled');
        $this->getJson(self::ROOT.'expense-recoveries'.$overlap.'&include_earlier=1')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.0.rows.0.0', $expenseNumber)->assertJsonPath('tables.0.rows.0.6', '20.260125');
        $this->get(self::ROOT.'expense-recoveries/export/print'.$overlap.'&include_earlier=1')->assertOk()
            ->assertSee($expenseNumber)->assertSee('20.260125');
    }

    public function test_deposits_use_live_posted_unapplied_amount_and_source_identity(): void
    {
        $permissions = [...array_keys(RentalAuthorization::descriptions()), PaymentPermission::PAYMENTS_VIEW];
        [$context, $customer] = $this->loginFixture($permissions, [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT]);
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customer): void {
            $agreement = app(AgreementService::class)->create(AgreementKind::Customer, $context, $customer);
            $base = [
                'tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId,
                'source_type' => PaymentSourceType::RentalAgreementDeposit->value, 'source_id' => $agreement->id,
                'party_id' => $agreement->customer_id, 'party_type' => 'customer', 'payment_type' => 'advance',
                'direction' => 'inbound', 'document_status' => 'approved', 'posting_status' => 'posted',
                'payment_date' => '2026-09-08', 'currency_id' => $agreement->currency_id, 'currency_code_snapshot' => 'USD',
                'total_amount' => '154.000001', 'refunded_amount' => '12', 'unapplied_amount' => '42.000001',
            ];
            Payment::query()->forceCreate($base + ['payment_number' => 'HELD-DEPOSIT']);
            foreach ([
                ['posting_status' => 'not_posted', 'document_status' => 'draft'],
                ['unapplied_amount' => '0'],
                ['source_id' => $agreement->id + 1],
                ['source_type' => null],
            ] as $excluded) {
                Payment::query()->forceCreate($excluded + $base + ['payment_number' => 'EXCLUDED-'.Str::random(8)]);
            }
        });

        $filters = '?start_date=2026-09-10&end_date=2026-09-30&include_earlier=1';
        $this->getJson(self::ROOT.'security-deposits'.$filters)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.0.0', 'HELD-DEPOSIT')->assertJsonPath('tables.0.rows.0.5', 'USD')
            ->assertJsonPath('tables.0.rows.0.8', '42.000001');
        $this->get(self::ROOT.'security-deposits/export/html'.$filters)->assertOk()
            ->assertSee('HELD-DEPOSIT')->assertSee('42.000001')->assertDontSee('EXCLUDED-');
    }

    public function test_branch_reports_require_the_source_permission_for_screen_and_export(): void
    {
        $this->loginFixture([RentalAuthorization::REPORT_VIEW, RentalAuthorization::CUSTOMER_VIEW]);
        $filters = '?start_date=2026-09-01&end_date=2026-09-30';

        $this->getJson(self::ROOT.'customer-renewals'.$filters)->assertOk();
        foreach (['owner-renewals', 'owner-billing-cycles', 'reservation-pipeline', 'dispatch-schedule', 'return-schedule', 'security-deposits', 'expense-recoveries'] as $report) {
            $this->getJson(self::ROOT.$report.$filters)->assertForbidden();
            $this->getJson(self::ROOT.$report.'/export/html'.$filters)->assertForbidden();
        }
        $this->getJson(self::ROOT.'missing'.$filters)->assertNotFound();
        $this->getJson(self::ROOT.'customer-renewals?start_date=2026-10-01&end_date=2026-09-30')->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date'], 'error.details.fields');
    }
}
