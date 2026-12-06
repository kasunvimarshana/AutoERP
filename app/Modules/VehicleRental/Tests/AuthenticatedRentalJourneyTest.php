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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Finance\Constants\FinanceSystemAccountCode;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\User\Constants\UserOrganizationUnitStatus;
use Modules\Vehicle\Enums\VehicleOwnershipType;
use Modules\Vehicle\Enums\VehicleOwnerType;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\IncidentPermission;
use Modules\VehicleRental\Enums\MileagePolicy;
use Modules\VehicleRental\Services\RentalAuthorization;
use Tests\Support\CurrencyFixture;
use Tests\Support\FinancePostingFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

/** Real Auth login and all middleware; no mocked authorization or injected request context. */
final class AuthenticatedRentalJourneyTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental';

    private const FIXTURE_PASSWORD = 'secret-password';

    public function test_billing_cycle_requires_invoice_entitlement_to_issue_a_document(): void
    {
        [, $input] = $this->loginFixture();
        $input['terms']['base_rate'] = '3000';
        $agreement = $this->activate('customer', $input);
        $url = self::ROOT.'/customer/agreements/'.$agreement['id'].'/billing-cycles';
        $period = ['period_from' => '2026-09-07', 'period_until' => '2026-10-06'];
        $this->postJson($url, $period + ['issue_initial_invoice' => true])->assertForbidden();
        $cycle = $this->postJson($url, $period)->assertCreated()->json('data');
        $this->postJson(self::ROOT.'/billing-cycles/'.$cycle['id'].'/finalize', [
            'expected_version' => $cycle['row_version'], 'invoice_date' => '2026-10-06',
        ])->assertForbidden();
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_authenticated_base_billing_requires_its_permission_and_invoice_entitlement(): void
    {
        $this->postJson(self::ROOT.'/customer/agreements/1/base-charges', [])->assertUnauthorized();
        [, $customerInput] = $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $customerInput['terms']['base_rate'] = '3000';
        $customer = $this->activate('customer', $customerInput);
        $url = self::ROOT.'/customer/agreements/'.$customer['id'].'/base-charges';
        $input = ['policy' => BaseRentPolicy::ActualCalendarDays->value, 'expected_version' => $customer['row_version'],
            'from' => '2026-09-07', 'until' => '2026-10-06', 'invoice_date' => '2026-09-12', 'exchange_rate' => '1'];
        $invoice = $this->postJson($url, $input)->assertCreated()->assertJsonPath('data.grand_total', '3000.000000')->json('data');
        $charge = $this->getJson($url)->assertOk()->assertJsonPath('data.0.invoices.0.status', 'draft')->assertJsonMissingPath('data.0.tenant_id')->json('data.0');
        $this->postJson($url, $input)->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonCount(1, 'error.details.overlapping_charges')
            ->assertJsonPath('error.details.overlapping_charges.0.id', $charge['id'])
            ->assertJsonPath('error.details.overlapping_charges.0.from', $input['from'])
            ->assertJsonPath('error.details.overlapping_charges.0.until', $input['until'])
            ->assertJsonPath('error.details.overlapping_charges.0.invoices.0.id', $invoice['id'])
            ->assertJsonPath('error.details.overlapping_charges.0.invoices.0.number', $invoice['invoice_number'])
            ->assertJsonPath('error.details.overlapping_charges.0.invoices.0.status', 'draft');
        $this->postJson($url, array_replace($input, ['expected_version' => 1]))->assertConflict();
        $this->loginFixture(permissions: [RentalAuthorization::CUSTOMER_VIEW], modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $this->postJson($url, $input)->assertForbidden();
        $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $this->postJson($url, $input)->assertNotFound();
        $this->loginFixture();
        $this->postJson($url, $input)->assertForbidden();
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_authenticated_base_rent_preview_enforces_scope_policy_and_revision_without_writes(): void
    {
        $this->postJson(self::ROOT.'/customer/agreements/1/base-rent-preview', [])->assertUnauthorized();
        [, $customerInput, $ownerInput] = $this->loginFixture();
        $customerInput['terms']['base_rate'] = '3000';
        $customer = $this->activate('customer', $customerInput);
        $url = self::ROOT.'/customer/agreements/'.$customer['id'].'/base-rent-preview';
        $input = ['policy' => BaseRentPolicy::ActualCalendarDays->value, 'expected_version' => $customer['row_version'], 'from' => '2026-09-07', 'until' => '2026-10-06'];
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.base_rent', '3000.000000')->assertJsonPath('data.segments.0.denominator_days', 30);
        $this->postJson($url, array_replace($input, ['policy' => 'unverified']))->assertUnprocessable();
        $this->postJson($url, array_replace($input, ['expected_version' => 1]))->assertConflict();
        $owner = $this->activate('owner', $ownerInput);
        $this->postJson(self::ROOT.'/owner/agreements/'.$owner['id'].'/base-rent-preview', $input)->assertUnprocessable();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('vehicle_rental_customer_agreements_history', 2);
        $this->loginFixture(permissions: [RentalAuthorization::OWNER_VIEW]);
        $this->postJson($url, $input)->assertForbidden();
        $this->loginFixture();
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_authenticated_chart_component_billing_rechecks_scope_permission_and_evidence(): void
    {
        $this->postJson(self::ROOT.'/running-charts/1/customer/charges', [])->assertUnauthorized();
        [, $customerInput, $ownerInput] = $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $customerInput['terms']['normal_ot_rate'] = '500';
        $customerInput['terms']['included_km'] = '100';
        $ownerInput['terms']['normal_ot_rate'] = '250';
        $customer = $this->activate('customer', $customerInput);
        $owner = $this->activate('owner', $ownerInput);
        $use = $this->postJson(self::ROOT.'/customer/agreements/'.$customer['id'].'/vehicles', [
            'expected_version' => $customer['row_version'], 'vehicle_id' => $ownerInput['vehicle_id'], 'owner_agreement_id' => $owner['id'],
            'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-08T09:00:00+05:30',
        ])->assertCreated()->json('data');
        $use = $this->postJson(self::ROOT.'/vehicle-uses/'.$use['id'].'/handover', ['expected_version' => $use['row_version'],
            'occurred_at' => '2026-09-07T09:00:00+05:30', 'reason' => 'Collected'])->assertOk()->json('data');
        $chart = $this->postJson(self::ROOT.'/vehicle-uses/'.$use['id'].'/running-charts', ['expected_version' => $use['row_version'],
            'reference' => 'AUTH-OT', 'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-07T18:00:00+05:30', 'normal_ot_minutes' => 90, 'commercial_km' => '40',
        ])->assertCreated()->json('data');
        $path = self::ROOT.'/running-charts/'.$chart['id'];
        $input = ['expected_version' => $customer['row_version'], 'expected_chart_version' => $chart['row_version'], 'invoice_date' => '2026-09-10',
            'exchange_rate' => '1', 'component' => 'normal_ot', 'policy' => 'recorded_minutes_and_nights_v1'];
        $this->postJson($path.'/customer/charges', $input)->assertConflict();
        $chart = $this->postJson($path.'/finalize', ['expected_version' => $chart['row_version']])->assertOk()->json('data');
        $input['expected_chart_version'] = $chart['row_version'];
        $this->postJson($path.'/customer/charges', array_replace($input, ['policy' => 'guess']))->assertUnprocessable();
        $this->postJson($path.'/customer/charges', $input)->assertCreated()->assertJsonPath('data.grand_total', '750.000000');
        $this->postJson($path.'/customer/charges', $input)->assertConflict();
        $this->postJson($path.'/owner/charges', array_replace($input, ['expected_version' => $owner['row_version']]))->assertCreated()->assertJsonPath('data.grand_total', '375.000000');
        $list = $this->getJson($path.'/customer/charges')->assertOk()->assertJsonPath('agreement.reference', $customer['reference'])
            ->assertJsonPath('charges.data.0.invoices.0.status', 'draft')->assertJsonMissingPath('charges.data.0.tenant_id')->json();
        $charge = $list['charges']['data'][0];
        $this->postJson($path.'/customer/charges/'.$charge['id'].'/void', $input + ['expected_charge_version' => $charge['row_version'], 'reason' => 'Invalid while live'])->assertConflict();
        $this->postJson($path.'/reverse', ['expected_version' => $chart['row_version'], 'reason' => 'Consumed'])->assertConflict();
        $quote = $this->getJson($path.'/customer/charges/mileage')->assertOk()->assertJsonPath('amount', '0.000000')->json();
        $mileageInput = array_replace($input, ['policy' => MileagePolicy::CommercialCalendarCycles->value,
            'expected_pool_head' => $quote['pool_head'], 'expected_timezone' => $quote['timezone']]);
        $assessment = $this->postJson($path.'/customer/charges/mileage', $mileageInput)->assertCreated()->assertJsonPath('invoice', null)->json('assessment');
        $this->postJson($path.'/customer/charges/mileage', $mileageInput)->assertConflict();
        $this->postJson($path.'/customer/charges/'.$assessment['id'].'/void', $input + ['expected_charge_version' => $assessment['row_version'], 'reason' => 'Correction'])->assertNoContent();
        $quote = $this->getJson($path.'/owner/charges/mileage')->assertOk()->assertJsonPath('amount', '2400.000000')->json();
        $this->postJson($path.'/owner/charges/mileage', array_replace($mileageInput, ['expected_version' => $owner['row_version'],
            'expected_pool_head' => $quote['pool_head'], 'expected_timezone' => $quote['timezone']]))->assertCreated()->assertJsonPath('invoice.grand_total', '2400.000000');
        $this->loginFixture(permissions: [RentalAuthorization::CHART_VIEW, RentalAuthorization::CUSTOMER_VIEW], modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $this->getJson($path.'/customer/charges')->assertForbidden();
        $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);
        $this->postJson($path.'/customer/charges', $input)->assertNotFound();
        $this->loginFixture();
        $this->postJson($path.'/customer/charges', $input)->assertForbidden();
        $this->assertDatabaseCount('invoices', 3);
    }

    public function test_deposit_receipt_idempotency_limits_posting_and_refund_through_real_apis(): void
    {
        $permissions = array_keys(RentalAuthorization::descriptions() + PaymentPermission::descriptions());
        [$context, $input] = $this->loginFixture($permissions, [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT, TenantFeature::INVOICE]);
        $input['terms']['deposit_requirement'] = '1000';
        $input['terms']['base_rate'] = '300';
        $agreement = $this->activate('customer', $input);
        $method = DB::table('payment_methods')->insertGetId(['tenant_id' => $context->tenantId, 'scope_key' => 'tenant:'.$context->tenantId,
            'code' => 'DEPOSIT-CASH', 'name' => 'Deposit cash', 'method_type' => 'cash', 'direction_allowed' => 'both', 'is_active' => true]);
        FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
        FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
        $url = self::ROOT.'/customer/agreements/'.$agreement['id'].'/deposits';
        $payload = ['expected_version' => $agreement['row_version'], 'payment_date' => '2026-09-09', 'exchange_rate' => '1',
            'notes' => 'Customer security deposit receipt',
            'lines' => [['payment_method_id' => $method, 'amount' => '1000']]];
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->withHeader('Idempotency-Key', 'deposit-a');
        $this->postJson($url, array_replace($payload, ['payment_date' => '2099-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $payment = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.total_amount', '1000.000000')
            ->assertJsonPath('data.party.id', $input['party_id'])->assertJsonPath('data.currency.id', $input['currency_id'])->json('data');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $payment['id']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '0.000000')
            ->assertJsonPath('data.posted_receipts', '0.000000')->assertJsonPath('data.pending_receipts', '1000.000000')
            ->assertJsonPath('data.unapplied_receipts', '0.000000')->assertJsonCount(1, 'data.payments');
        $financialSummary = self::ROOT.'/customer/agreements/'.$agreement['id'].'/financial-summary';
        $this->getJson($financialSummary)->assertOk()
            ->assertJsonPath('data.deposit.net_receipts', '0.000000')
            ->assertJsonPath('data.deposit.receipts_count', 0)
            ->assertJsonPath('data.deposit.pending_receipts', '1000.000000')
            ->assertJsonPath('data.deposit.remaining', '1000.000000');
        $this->withHeader('Idempotency-Key', 'deposit-b')->postJson($url, $payload)->assertConflict();
        $this->postJson($url, $payload + ['party_id' => $input['party_id']])->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['expected_version' => 1]))->assertConflict();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('idempotency_records', 1);
        $path = '/api/v1/payments/'.$payment['id'];
        foreach (['submit-approval', 'approve', 'post'] as $action) {
            $payment = $this->postJson($path.'/'.$action, ['expected_version' => $payment['row_version']])->assertOk()->json('data');
        }
        $this->assertSame('posted', $payment['posting_status']);
        $this->getJson($financialSummary)
            ->assertOk()
            ->assertJsonPath('data.deposit.net_receipts', '1000.000000')
            ->assertJsonPath('data.deposit.pending_receipts', '0.000000')
            ->assertJsonPath('data.deposit.unapplied_receipts', '1000.000000')
            ->assertJsonPath('data.deposit.receipts_count', 1)
            ->assertJsonPath('data.summary.total_unapplied_advance', '0.000000')
            ->assertJsonPath('data.summary.net_account_balance', '0.000000');
        $authenticatedHeaders = $this->defaultHeaders;
        $receipt = $path.'/receipt/export/print';
        $this->withoutHeader('Authorization')->get($receipt)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'AUTHENTICATION_FAILED');
        $this->withHeaders($authenticatedHeaders)->get($receipt)
            ->assertOk()
            ->assertSee($payment['payment_number']);
        $this->assertDatabaseCount('finance_journal_entries', 1);
        $invoice = $this->postJson(self::ROOT.'/customer/agreements/'.$agreement['id'].'/base-charges', [
            'policy' => BaseRentPolicy::ActualCalendarDays->value, 'expected_version' => $agreement['row_version'],
            'from' => '2026-09-07', 'until' => '2026-10-06', 'invoice_date' => '2026-09-09', 'exchange_rate' => '1',
        ])->assertCreated()->json('data');
        $this->withTenantExecutionContext($context->tenantId, function () use ($invoice, $context): void {
            $row = Invoice::query()->findOrFail($invoice['id']);
            $statuses = app(InvoiceStatusService::class);
            $row = $statuses->transitionIfVersion($row, InvoiceStatus::Approved, $row->row_version, $context->actorId);
            $statuses->transitionIfVersion($row, InvoiceStatus::Posted, $row->row_version, $context->actorId);
        });
        $this->postJson($url.'/allocate', [
            'expected_version' => $payment['row_version'], 'payment_id' => $payment['id'],
            'invoice_id' => $invoice['id'], 'amount' => '300', 'allocation_date' => '2099-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('allocation_date');
        $payment = $this->postJson($path.'/allocations', ['expected_version' => $payment['row_version'],
            'allocations' => [['invoice_id' => $invoice['id'], 'allocated_amount' => '300', 'allocation_date' => '2026-09-09', 'allocation_method' => 'specific_invoice']],
        ])->assertOk()->assertJsonPath('data.allocated_amount', '300.000000')->json('data');
        $this->getJson($financialSummary)->assertOk()
            ->assertJsonPath('data.documents.0.id', $invoice['id'])
            ->assertJsonPath('data.documents.0.balance_status', 'paid')
            ->assertJsonPath('data.deposit.net_receipts', '1000.000000')
            ->assertJsonPath('data.deposit.unapplied_receipts', '700.000000')
            ->assertJsonPath('data.summary.total_remaining_balance', '0.000000');
        $this->getJson(self::ROOT.'/reports/reconciliation?start_date=2026-09-09&end_date=2026-09-09')
            ->assertOk()
            ->assertJsonPath('summary.outbound', 1)
            ->assertJsonPath('summary.exceptions', 0)
            ->assertJsonPath('rows.0.gl_control_amount', '300.000000')
            ->assertJsonPath('rows.0.paid_amount', '300.000000')
            ->assertJsonPath('rows.0.outstanding', '0.000000');
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '0.000000');
        $refund = [
            'expected_version' => $payment['row_version'],
            'refund_date' => '2026-09-09',
            'amount' => '400',
            'payment_method_id' => $method,
            'exchange_rate' => '1',
            'reason' => 'Return surplus security',
        ];
        $refundId = $this->postJson($path.'/refunds', $refund)->assertCreated()->json('data.refund_payment_id');
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '0.000000')
            ->assertJsonPath('data.payments.0.refunded_amount', '0.000000')->assertJsonPath('data.payments.0.unapplied_amount', '700.000000');
        $payment = $this->getJson($path)->assertOk()->json('data');
        $this->postJson($path.'/refunds', array_replace($refund, ['expected_version' => $payment['row_version']]))->assertUnprocessable();

        $refundPath = '/api/v1/payments/'.$refundId;
        $refundPayment = $this->getJson($refundPath)->assertOk()->assertJsonPath('data.document_status', 'draft')->json('data');
        foreach (['submit-approval', 'approve', 'post'] as $action) {
            $refundPayment = $this->postJson($refundPath.'/'.$action, ['expected_version' => $refundPayment['row_version']])
                ->assertOk()
                ->json('data');
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '400.000000')
            ->assertJsonPath('data.payments.0.refunded_amount', '400.000000')->assertJsonPath('data.payments.0.unapplied_amount', '300.000000');
        $this->assertDatabaseCount('finance_journal_entries', 4);
        $this->assertDatabaseCount('invoices', 1);
        $payment = $this->getJson($path)->assertOk()->json('data');
        $this->postJson($path.'/reverse', ['expected_version' => $payment['row_version'], 'reversal_date' => '2026-09-09', 'reason' => 'Cannot reverse active refund'])->assertUnprocessable();
        $this->postJson($refundPath.'/reverse', ['expected_version' => $refundPayment['row_version'], 'reversal_date' => '2026-09-09', 'reason' => 'Refund correction'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '0.000000')->assertJsonPath('data.payments.0.refunded_amount', '0.000000');
        $payment = $this->getJson($path)->assertOk()->json('data');
        $this->postJson($path.'/reverse', ['expected_version' => $payment['row_version'], 'reversal_date' => '2026-09-09', 'reason' => 'Receipt correction'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '1000.000000')->assertJsonPath('data.payments.0.document_status', 'reversed');
        $this->getJson($financialSummary)->assertOk()
            ->assertJsonPath('data.documents.0.balance_status', 'unpaid')
            ->assertJsonPath('data.summary.total_remaining_balance', '300.000000');
        $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT]);
        $this->getJson($url)->assertForbidden();
        $this->loginFixture($permissions, [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT]);
        $this->getJson($url)->assertNotFound();
        $this->loginFixture($permissions);
        $this->getJson($url)->assertForbidden();
    }

    public function test_foreign_currency_deposit_allocation_refund_and_reversals_preserve_realized_fx(): void
    {
        $permissions = array_keys(RentalAuthorization::descriptions() + PaymentPermission::descriptions());
        [$context, $input] = $this->loginFixture(
            $permissions,
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT, TenantFeature::INVOICE],
        );
        $foreignCurrencyId = (int) $input['currency_id'];
        $baseCurrencyId = CurrencyFixture::create(['name' => 'Base currency for Rental FX']);
        DB::table('tenants')->where('id', $context->tenantId)->update(['base_currency_id' => $baseCurrencyId]);

        $input['terms']['deposit_requirement'] = '1000';
        $input['terms']['base_rate'] = '300';
        $agreement = $this->activate('customer', $input);
        $method = (int) DB::table('payment_methods')->insertGetId([
            'tenant_id' => $context->tenantId,
            'scope_key' => 'tenant:'.$context->tenantId,
            'code' => 'FX-DEPOSIT-CASH',
            'name' => 'FX deposit cash',
            'method_type' => 'cash',
            'direction_allowed' => 'both',
            'is_active' => true,
        ]);
        FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
        FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

        $depositUrl = self::ROOT.'/customer/agreements/'.$agreement['id'].'/deposits';
        $this->withHeader('Idempotency-Key', 'foreign-deposit');
        $payment = $this->postJson($depositUrl, [
            'expected_version' => $agreement['row_version'],
            'payment_date' => '2026-09-09',
            'exchange_rate' => '2',
            'notes' => 'Foreign currency security deposit receipt',
            'lines' => [['payment_method_id' => $method, 'amount' => '1000']],
        ])->assertCreated()->assertJsonPath('data.currency.id', $foreignCurrencyId)->json('data');

        $paymentPath = '/api/v1/payments/'.$payment['id'];
        foreach (['submit-approval', 'approve', 'post'] as $action) {
            $payment = $this->postJson($paymentPath.'/'.$action, ['expected_version' => $payment['row_version']])
                ->assertOk()
                ->json('data');
        }

        $invoice = $this->postJson(self::ROOT.'/customer/agreements/'.$agreement['id'].'/base-charges', [
            'policy' => BaseRentPolicy::ActualCalendarDays->value,
            'expected_version' => $agreement['row_version'],
            'from' => '2026-09-07',
            'until' => '2026-10-06',
            'invoice_date' => '2026-09-09',
            'exchange_rate' => '1.5',
        ])->assertCreated()->assertJsonPath('data.grand_total', '300.000000')->json('data');
        $this->withTenantExecutionContext($context->tenantId, function () use ($invoice, $context): void {
            $row = Invoice::query()->findOrFail($invoice['id']);
            $statuses = app(InvoiceStatusService::class);
            $row = $statuses->transitionIfVersion($row, InvoiceStatus::Approved, $row->row_version, $context->actorId);
            $statuses->transitionIfVersion($row, InvoiceStatus::Posted, $row->row_version, $context->actorId);
        });

        $otherAgreement = $this->activate('customer', array_replace($input, ['reference' => 'OTHER-FX-RENTAL']));
        $otherInvoice = $this->postJson(self::ROOT.'/customer/agreements/'.$otherAgreement['id'].'/base-charges', [
            'policy' => BaseRentPolicy::ActualCalendarDays->value,
            'expected_version' => $otherAgreement['row_version'],
            'from' => '2026-09-07',
            'until' => '2026-10-06',
            'invoice_date' => '2026-09-09',
            'exchange_rate' => '1.5',
        ])->assertCreated()->json('data');
        $this->withTenantExecutionContext($context->tenantId, function () use ($otherInvoice, $context): void {
            $statuses = app(InvoiceStatusService::class);
            $row = $statuses->transition(Invoice::query()->findOrFail($otherInvoice['id']), InvoiceStatus::Approved, $context->actorId);
            $statuses->transition($row, InvoiceStatus::Posted, $context->actorId);
        });
        $this->postJson($paymentPath.'/allocations', [
            'expected_version' => $payment['row_version'],
            'allocations' => [[
                'invoice_id' => $otherInvoice['id'],
                'allocated_amount' => '300',
                'allocation_date' => '2026-09-09',
                'allocation_method' => 'specific_invoice',
            ]],
        ])->assertUnprocessable()->assertJsonFragment(['message' => 'Security deposits can only be allocated to invoices of their rental agreement.']);
        $depositAllocation = [
            'payment_id' => $payment['id'],
            'invoice_id' => $invoice['id'],
            'amount' => '300',
            'allocation_date' => '2026-09-09',
        ];
        $this->postJson($depositUrl.'/allocate', $depositAllocation + [
            'expected_version' => $payment['row_version'] - 1,
        ])->assertConflict();
        $payment = $this->postJson($depositUrl.'/allocate', $depositAllocation + [
            'expected_version' => $payment['row_version'],
        ])->assertOk()->assertJsonPath('data.allocated_amount', '300.000000')->json('data');
        $this->get(self::ROOT."/billing/documents/{$invoice['id']}/statement?format=print")
            ->assertOk()->assertSee(['Security deposit applied', $payment['payment_number']]);

        $allocation = $this->getJson($paymentPath.'/allocations')
            ->assertOk()
            ->assertJsonPath('data.0.invoice_exchange_rate_snapshot', '1.500000')
            ->json('data.0');
        $allocationFxJournalId = (int) DB::table('finance_journal_entries')
            ->where('tenant_id', $context->tenantId)
            ->where('source_type', PaymentSourceType::PaymentAllocationFx->value)
            ->where('source_id', $allocation['id'])
            ->where('status', 'posted')
            ->value('id');
        $this->assertGreaterThan(0, $allocationFxJournalId);
        $this->assertFinanceLine(
            $allocationFxJournalId,
            FinanceSystemAccountCode::REALIZED_FX_GAIN,
            '0.000000',
            '150.000000',
        );

        $refund = $this->postJson($paymentPath.'/refunds', [
            'expected_version' => $payment['row_version'],
            'refund_date' => '2026-09-10',
            'amount' => '400',
            'payment_method_id' => $method,
            'exchange_rate' => '3',
            'reason' => 'Return foreign-currency surplus security',
        ])->assertCreated()->json('data');
        $refundId = (int) $refund['refund_payment_id'];
        $refundPath = '/api/v1/payments/'.$refundId;
        $refundPayment = $this->getJson($refundPath)->assertOk()->json('data');
        foreach (['submit-approval', 'approve', 'post'] as $action) {
            $refundPayment = $this->postJson($refundPath.'/'.$action, ['expected_version' => $refundPayment['row_version']])
                ->assertOk()
                ->json('data');
        }

        $refundFxJournalId = (int) DB::table('finance_journal_entries')
            ->where('tenant_id', $context->tenantId)
            ->where('source_type', PaymentSourceType::PaymentRefundFx->value)
            ->where('source_id', $refundId)
            ->where('status', 'posted')
            ->value('id');
        $this->assertGreaterThan(0, $refundFxJournalId);
        $this->assertFinanceLine(
            $refundFxJournalId,
            FinanceSystemAccountCode::REALIZED_FX_LOSS,
            '400.000000',
            '0.000000',
        );
        $this->getJson($depositUrl)->assertOk()
            ->assertJsonPath('data.payments.0.refunded_amount', '400.000000')
            ->assertJsonPath('data.payments.0.unapplied_amount', '300.000000');

        $this->postJson($refundPath.'/reverse', [
            'expected_version' => $refundPayment['row_version'],
            'reversal_date' => '2026-09-10',
            'reason' => 'Refund FX correction',
        ])->assertOk();
        $this->assertDatabaseHas('finance_journal_entries', [
            'id' => $refundFxJournalId,
            'status' => 'reversed',
        ]);

        $payment = $this->getJson($paymentPath)->assertOk()->json('data');
        $allocation = $this->getJson($paymentPath.'/allocations')->assertOk()->json('data.0');
        $payment = $this->postJson($paymentPath.'/allocations/'.$allocation['id'].'/reverse', [
            'expected_payment_version' => $payment['row_version'],
            'expected_allocation_version' => $allocation['row_version'],
            'reversal_date' => '2026-09-10',
            'reason' => 'Allocation FX correction',
        ])->assertOk()->assertJsonPath('data.allocated_amount', '0.000000')->json('data');
        $this->assertDatabaseHas('finance_journal_entries', [
            'id' => $allocationFxJournalId,
            'status' => 'reversed',
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice['id'],
            'balance_due' => '300.000000',
        ]);

        $this->postJson($paymentPath.'/reverse', [
            'expected_version' => $payment['row_version'],
            'reversal_date' => '2026-09-10',
            'reason' => 'Deposit receipt FX correction',
        ])->assertOk();
        $this->getJson($depositUrl)->assertOk()
            ->assertJsonPath('data.remaining_to_receive', '1000.000000')
            ->assertJsonPath('data.payments.0.document_status', 'reversed');
    }

    public function test_deposit_requires_active_positive_terms_and_void_releases_collection_capacity(): void
    {
        [$context, $input] = $this->loginFixture(array_keys(RentalAuthorization::descriptions() + PaymentPermission::descriptions()), [TenantFeature::VEHICLE_RENTAL, TenantFeature::PAYMENT]);
        $method = DB::table('payment_methods')->insertGetId(['tenant_id' => $context->tenantId, 'scope_key' => 'tenant:'.$context->tenantId,
            'code' => 'CASH', 'name' => 'Cash', 'method_type' => 'cash', 'direction_allowed' => 'both', 'is_active' => true]);
        foreach ([null, '0', '1000'] as $index => $requirement) {
            $input['reference'] = 'DEPOSIT-'.$index;
            $input['terms']['deposit_requirement'] = $requirement;
            $draft = $this->postJson(self::ROOT.'/customer/agreements', $input)->assertCreated()->json('data');
            $url = self::ROOT.'/customer/agreements/'.$draft['id'].'/deposits';
            $payload = ['expected_version' => $draft['row_version'], 'payment_date' => '2026-09-09', 'exchange_rate' => '1',
                'lines' => [['payment_method_id' => $method, 'amount' => '600']]];
            $this->withHeader('Idempotency-Key', 'deposit-'.$index)->postJson($url, $payload)->assertUnprocessable();
            $active = $this->postJson(self::ROOT.'/customer/agreements/'.$draft['id'].'/activate', ['expected_version' => $draft['row_version']])->assertOk()->json('data');
            $payload['expected_version'] = $active['row_version'];
            if ($requirement !== '1000') {
                $this->postJson($url, $payload)->assertUnprocessable();

                continue;
            }
            $payment = $this->postJson($url, $payload)->assertCreated()->json('data');
            $this->withHeader('Idempotency-Key', 'excess')->postJson($url, $payload)->assertConflict();
            $this->postJson('/api/v1/payments/'.$payment['id'].'/void', ['expected_version' => $payment['row_version'], 'reason' => 'Receipt entered in error'])->assertOk();
            $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '1000.000000');
            $this->postJson($url, $payload)->assertCreated();
            $this->getJson($url)->assertOk()->assertJsonPath('data.remaining_to_receive', '400.000000')->assertJsonCount(2, 'data.payments');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-10T12:00:00Z'));
    }

    public function test_authenticated_owner_supply_chart_correction_return_and_closure_journey(): void
    {
        [$context, $customerInput, $ownerInput] = $this->loginFixture();
        $customerInput['executing_on'] = '2026-09-03';
        $customer = $this->activate('customer', $customerInput);
        self::assertSame('2026-09-03', $customer['executing_on']);
        $owner = $this->activate('owner', $ownerInput);
        $customerPath = self::ROOT.'/customer/agreements/'.$customer['id'];
        $this->getJson(self::ROOT.'/vehicles/'.$ownerInput['vehicle_id'].'/sources?'.http_build_query(['starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '']))->assertOk()->assertJsonPath('data.0.id', $owner['id']);
        $plan = ['vehicle_id' => $ownerInput['vehicle_id'], 'owner_agreement_id' => $owner['id'],
            'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-08T09:00:00+05:30', 'expected_version' => $customer['row_version']];
        $use = $this->postJson($customerPath.'/vehicles', $plan)->assertCreated()->assertJsonPath('data.owner_agreement.reference', $owner['reference'])->json('data');
        $usePath = self::ROOT.'/vehicle-uses/'.$use['id'];
        $this->postJson($customerPath.'/close', ['expected_version' => $customer['row_version'], 'reason' => 'Still reserved'])->assertUnprocessable();
        $use = $this->postJson($usePath.'/handover', ['expected_version' => $use['row_version'], 'occurred_at' => $plan['starts_at'], 'odometer' => '100', 'reason' => 'Customer collected'])->assertOk()->assertJsonPath('data.status', 'in_custody')->json('data');
        $facts = ['reference' => 'AUTH-CHART', 'starts_at' => '2026-09-07T09:00:15+05:30', 'ends_at' => '2026-09-07T17:00:30+05:30', 'start_odometer' => '100', 'end_odometer' => '150.25', 'garage_km' => '0', 'expected_version' => $use['row_version']];
        $chart = $this->postJson($usePath.'/running-charts', $facts)->assertCreated()->assertJsonPath('data.total_km', '50.250000')->assertJsonPath('data.commercial_km', null)->json('data');
        $chartPath = self::ROOT.'/running-charts/'.$chart['id'];
        $draftVersion = $chart['row_version'];
        $chart = $this->postJson($chartPath.'/finalize', ['expected_version' => $draftVersion])->assertOk()->assertJsonPath('data.status', 'finalized')->json('data');
        $this->postJson($chartPath.'/reverse', ['expected_version' => $draftVersion, 'reason' => 'Stale reversal'])->assertConflict();
        $this->putJson($chartPath, array_replace($facts, ['expected_version' => $chart['row_version'], 'end_odometer' => '999']))->assertUnprocessable();
        $this->postJson($chartPath.'/reverse', ['expected_version' => $chart['row_version'], 'reason' => 'Correct signed reading'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $correction = $this->postJson($usePath.'/running-charts', array_replace($facts, ['reference' => 'AUTH-CORRECTION', 'corrects_chart_id' => $chart['id'], 'end_odometer' => '155']))->assertCreated()->assertJsonPath('data.corrects_chart.reference', 'AUTH-CHART')->json('data');
        $this->postJson(self::ROOT.'/running-charts/'.$correction['id'].'/finalize', ['expected_version' => $correction['row_version']])->assertOk();
        $this->getJson(self::ROOT.'/running-charts?chart_status=finalized')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', 'AUTH-CORRECTION');
        $this->postJson($usePath.'/return', ['expected_version' => $use['row_version'], 'occurred_at' => $plan['ends_at'], 'odometer' => '155', 'reason' => 'Vehicle inspected and returned'])->assertOk()->assertJsonPath('data.status', 'returned');
        $this->postJson($customerPath.'/close', ['expected_version' => $customer['row_version'], 'reason' => 'Completed'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson(self::ROOT.'/owner/agreements/'.$owner['id'].'/close', ['expected_version' => $owner['row_version'], 'reason' => 'Supply complete'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson($chartPath.'/history')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.actor.name', 'Test User');
        $this->getJson($usePath.'/history')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::ROOT.'/vehicle-uses?use_status=returned')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer_agreement.reference', $customerInput['reference']);
        $this->assertDatabaseHas('vehicle_rental_running_charts', ['id' => $chart['id'], 'end_odometer' => '150.25', 'status' => 'reversed']);
        $this->assertDatabaseHas('vehicles', ['id' => $ownerInput['vehicle_id'], 'tenant_id' => $context->tenantId, 'status' => 'active']);
    }

    public function test_authentication_permissions_and_feature_gates_prevent_writes(): void
    {
        $this->getJson(self::ROOT.'/running-charts')->assertUnauthorized();
        $this->getJson(self::ROOT.'/vehicle-uses')->assertUnauthorized();
        [, $input] = $this->loginFixture(permissions: []);
        $this->getJson(self::ROOT.'/vehicle-uses')->assertForbidden();
        $this->getJson(self::ROOT.'/customer/agreements')->assertForbidden();
        $this->postJson(self::ROOT.'/customer/agreements', $input)->assertForbidden();
        $this->assertDatabaseCount('vehicle_rental_customer_agreements', 0);

        [, $input] = $this->loginFixture(modules: []);
        $this->getJson(self::ROOT.'/vehicle-uses')->assertForbidden();
        $this->postJson(self::ROOT.'/customer/agreements', $input)->assertForbidden();
        $this->getJson(self::ROOT.'/running-charts')->assertForbidden();
        $this->assertDatabaseCount('vehicle_rental_customer_agreements', 0);
    }

    public function test_use_view_alone_allows_register_but_not_agreements_or_writes(): void
    {
        [, $input] = $this->loginFixture(permissions: [RentalAuthorization::USE_VIEW]);
        $this->getJson(self::ROOT.'/vehicle-uses')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ROOT.'/vehicle-uses?use_status=invented')->assertUnprocessable()->assertJsonValidationErrors('use_status');
        $this->getJson(self::ROOT.'/customer/agreements')->assertForbidden();
        $this->postJson(self::ROOT.'/customer/agreements', $input)->assertForbidden();
    }

    public function test_foreign_ids_and_payload_context_cannot_change_the_authenticated_scope(): void
    {
        [$first, $firstInput, $firstOwner] = $this->loginFixture();
        $foreign = $this->activate('customer', $firstInput);
        [$second, $secondInput] = $this->loginFixture();
        $this->getJson(self::ROOT.'/customer/agreements/'.$foreign['id'])->assertNotFound();
        $this->getJson(self::ROOT.'/customer/agreements/'.$foreign['id'].'/history')->assertNotFound();
        $this->postJson(self::ROOT.'/customer/agreements/'.$foreign['id'].'/vehicles', ['expected_version' => $foreign['row_version'], 'vehicle_id' => $firstOwner['vehicle_id'], 'starts_at' => '2026-09-07T09:00:00+00:00', 'ends_at' => null])->assertNotFound();
        $created = $this->postJson(self::ROOT.'/customer/agreements', array_replace($secondInput, ['tenant_id' => $first->tenantId, 'organization_unit_id' => $first->organizationUnitId]))->assertCreated()->json('data');
        $this->assertDatabaseHas('vehicle_rental_customer_agreements', ['id' => $created['id'], 'tenant_id' => $second->tenantId, 'organization_unit_id' => $second->organizationUnitId]);
        $this->getJson(self::ROOT.'/customer/agreements')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', $secondInput['reference']);
    }

    public function test_customer_and_chart_read_permissions_do_not_grant_other_actions(): void
    {
        [, $customer, $owner] = $this->loginFixture(permissions: [RentalAuthorization::CUSTOMER_MANAGE, RentalAuthorization::CHART_VIEW]);
        $this->postJson(self::ROOT.'/customer/agreements', $customer)->assertCreated();
        $this->getJson(self::ROOT.'/customer/agreements')->assertForbidden();
        $this->postJson(self::ROOT.'/owner/agreements', $owner)->assertForbidden();
        $this->getJson(self::ROOT.'/running-charts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ROOT.'/vehicle-uses')->assertForbidden();
        $unknownChartId = 999999;
        foreach (['finalize', 'reverse'] as $action) {
            $this->postJson(self::ROOT.'/running-charts/'.$unknownChartId.'/'.$action, ['expected_version' => 1, 'reason' => 'Unauthorized'])->assertForbidden();
        }
        $this->assertDatabaseCount('vehicle_rental_owner_agreements', 0);
        $this->assertDatabaseCount('vehicle_rental_running_chart_history', 0);
    }

    public function test_authenticated_company_replacement_rolls_back_failed_source_and_preserves_lineage(): void
    {
        [$context, $customerInput, $ownerInput] = $this->loginFixture();
        $customer = $this->activate('customer', $customerInput);
        $owner = $this->activate('owner', $ownerInput);
        $start = '2026-09-07T09:00:00+05:30';
        $end = '2026-09-08T09:00:00+05:30';
        $use = $this->postJson(self::ROOT.'/customer/agreements/'.$customer['id'].'/vehicles', ['expected_version' => $customer['row_version'], 'vehicle_id' => $ownerInput['vehicle_id'], 'owner_agreement_id' => $owner['id'], 'starts_at' => $start, 'ends_at' => $end])->assertCreated()->json('data');
        $path = self::ROOT.'/vehicle-uses/'.$use['id'];
        $use = $this->postJson($path.'/handover', ['expected_version' => $use['row_version'], 'occurred_at' => $start, 'reason' => 'Collected'])->assertOk()->json('data');
        $replacementVehicle = DB::table('vehicles')->insertGetId(['tenant_id' => $context->tenantId, 'vehicle_number' => 'AUTH-COMPANY', 'registration_number' => 'AUTH-COMPANY', 'status' => 'active']);
        $exchange = ['expected_version' => $use['row_version'], 'vehicle_id' => $replacementVehicle, 'owner_agreement_id' => null, 'starts_at' => '2026-09-07T12:00:00+05:30', 'ends_at' => $end, 'notes' => 'Company replacement', 'reason' => 'Actual vehicle exchange'];
        $this->postJson($path.'/replace-vehicle', $exchange)->assertUnprocessable();
        $this->assertDatabaseHas('vehicle_rental_uses', ['id' => $use['id'], 'row_version' => $use['row_version'], 'status' => 'in_custody']);
        $this->getJson($path.'/history')->assertOk()->assertJsonCount(2, 'data');
        // Canonical company ownership is a Vehicle-owned fixture, never inferred from a missing owner agreement.
        DB::table('vehicle_ownerships')->insert(['tenant_id' => $context->tenantId, 'vehicle_id' => $replacementVehicle, 'owner_type' => VehicleOwnerType::Company->value, 'owner_key' => 'company', 'owner_code_snapshot' => 'COMPANY', 'owner_name_snapshot' => 'Company', 'ownership_type' => VehicleOwnershipType::CompanyOwned->value, 'started_at' => '2026-09-01 00:00:00']);
        $nextId = $this->postJson($path.'/replace-vehicle', $exchange)->assertCreated()
            ->assertJsonPath('data.financial_status', 'none')
            ->json('data.vehicle_use_id');
        $next = $this->getJson(self::ROOT.'/vehicle-uses/'.$nextId)->assertOk()
            ->assertJsonPath('data.status', 'in_custody')
            ->assertJsonPath('data.owner_agreement', null)
            ->assertJsonPath('data.replaces_use.id', $use['id'])
            ->assertJsonPath('data.replaces_use.vehicle_label', $use['vehicle']['label'])
            ->assertJsonPath('data.notes', 'Company replacement')
            ->assertJsonPath('data.handover_odometer', null)
            ->json('data');
        $this->assertDatabaseHas('vehicle_rental_uses', ['id' => $use['id'], 'status' => 'returned', 'vehicle_id' => $ownerInput['vehicle_id'], 'return_odometer' => null]);
        $this->postJson($path.'/replace', $exchange)->assertConflict();
        $this->postJson(self::ROOT.'/vehicle-uses/'.$next['id'].'/return', ['expected_version' => $next['row_version'], 'occurred_at' => $end, 'reason' => 'Replacement returned'])->assertOk();
        $this->assertDatabaseCount('vehicle_rental_uses', 2);
    }

    public function test_authenticated_branch_session_isolates_agreements_and_rechecks_membership(): void
    {
        [$context, $input] = $this->loginFixture();
        $first = $this->activate('customer', $input);
        $branch = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'SECOND', 'name' => 'Second branch']);
        DB::table('user_organization_units')->insert(['tenant_id' => $context->tenantId, 'organization_unit_id' => $branch, 'user_id' => $context->actorId, 'status' => UserOrganizationUnitStatus::ACTIVE, 'is_default' => false, 'default_marker' => null, 'row_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $email = DB::table('users')->where('id', $context->actorId)->value('email');
        $this->flushHeaders();
        $token = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)->postJson('/api/v1/auth/login', ['organization_unit_id' => $branch, 'identifier' => $email, 'password' => self::FIXTURE_PASSWORD])->assertOk()->json('token');
        $this->withToken($token);
        $this->getJson(self::ROOT.'/customer/agreements')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ROOT.'/customer/agreements/'.$first['id'])->assertNotFound();
        $created = $this->postJson(self::ROOT.'/customer/agreements', array_replace($input, ['reference' => 'SECOND-BRANCH', 'organization_unit_id' => $context->organizationUnitId]))->assertCreated()->json('data');
        $this->assertDatabaseHas('vehicle_rental_customer_agreements', ['id' => $created['id'], 'organization_unit_id' => $branch]);
        DB::table('user_organization_units')->where('user_id', $context->actorId)->where('organization_unit_id', $branch)->update(['status' => UserOrganizationUnitStatus::INACTIVE]);
        $this->getJson(self::ROOT.'/customer/agreements')->assertForbidden();
    }

    public function test_authenticated_incident_file_proofs_are_private_versioned_and_permission_scoped(): void
    {
        Storage::fake('tenant_private');
        $this->getJson(self::ROOT.'/incidents/1/attachments/1')->assertUnauthorized();
        [$context, $customerInput, $ownerInput] = $this->loginFixture();
        $customer = $this->activate('customer', $customerInput);
        $owner = $this->activate('owner', $ownerInput);
        $use = $this->postJson(self::ROOT.'/customer/agreements/'.$customer['id'].'/vehicles', [
            'expected_version' => $customer['row_version'], 'vehicle_id' => $ownerInput['vehicle_id'], 'owner_agreement_id' => $owner['id'],
            'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-08T09:00:00+05:30',
        ])->assertCreated()->json('data');
        $incident = $this->postJson(self::ROOT.'/incidents', [
            'vehicle_use_id' => $use['id'], 'expected_use_version' => $use['row_version'],
            'incident_type' => 'fuel', 'occurred_on' => '2026-09-07',
            'evidence_reference' => 'RECEIPT-HTTP', 'description' => 'Receipt from driver',
        ])->assertCreated()->json('data');
        $path = self::ROOT.'/incidents/'.$incident['id'];
        $content = "%PDF-1.4\nFuel receipt\n%%EOF";
        $file = fn () => UploadedFile::fake()->createWithContent('receipt.pdf', $content);
        $this->post($path.'/attachments', ['expected_version' => 1, 'file' => $file()], ['Accept' => 'application/json'])->assertCreated();
        $updated = $this->getJson($path)->assertOk()->assertJsonPath('data.row_version', 2)
            ->assertJsonMissingPath('data.attachments.0.object_key')->json('data');
        $download = $path.'/attachments/'.$updated['attachments'][0]['id'];
        $response = $this->get($download)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'application/octet-stream');
        self::assertSame($content, $response->streamedContent());
        self::assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->post($path.'/attachments', ['expected_version' => 1, 'file' => $file()], ['Accept' => 'application/json'])->assertConflict();
        $this->deleteJson($path)->assertStatus(405);
        $this->getJson(self::ROOT.'/incidents/999999/attachments/'.$updated['attachments'][0]['id'])->assertNotFound();
        $this->assertDatabaseCount('invoices', 0);
        $this->loginFixture(permissions: [IncidentPermission::View->value]);
        $this->getJson($download)->assertNotFound();
        $this->post($path.'/attachments', ['expected_version' => 2, 'file' => $file()], ['Accept' => 'application/json'])->assertForbidden();
        $this->loginFixture();
        $this->post($path.'/attachments', ['expected_version' => 2, 'file' => $file()], ['Accept' => 'application/json'])->assertNotFound();
    }

    private function assertFinanceLine(
        int $journalId,
        string $accountCode,
        string $debit,
        string $credit,
    ): void {
        $this->assertDatabaseHas('finance_journal_lines', [
            'journal_entry_id' => $journalId,
            'account_id' => DB::table('finance_accounts')->where('code', $accountCode)->value('id'),
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    private function activate(string $kind, array $input): array
    {
        $path = self::ROOT.'/'.$kind.'/agreements';
        $draft = $this->postJson($path, $input)->assertCreated()->json('data');

        return $this->postJson($path.'/'.$draft['id'].'/activate', ['expected_version' => $draft['row_version']])->assertOk()->json('data');
    }
}
