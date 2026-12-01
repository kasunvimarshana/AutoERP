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
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\VehicleRental\Enums\VehicleFinanceAgreementStatus;
use Modules\VehicleRental\Enums\VehicleFinanceInstallmentStatus;
use Modules\VehicleRental\Models\VehicleFinanceAgreement;
use Modules\VehicleRental\Models\VehicleFinanceStatusHistory;
use Modules\VehicleRental\Services\VehicleFinanceService;
use Tests\TestCase;

final class VehicleFinanceTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_vehicle_finance_agreement_schedule_and_payable(): void
    {
        [$context, , $ownerData] = $this->fixture();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $service = app(VehicleFinanceService::class);

            $agreement = $service->create([
                'agreement_number' => 'VFA-TEST-001',
                'supplier_id' => $ownerData['party_id'],
                'vehicle_id' => $ownerData['vehicle_id'],
                'agreement_date' => '2026-01-01',
                'starts_at' => '2026-01-01T00:00:00+05:30',
                'matures_at' => '2027-01-01T00:00:00+05:30',
                'currency_id' => $ownerData['currency_id'],
                'principal_amount' => '1200000.000000',
                'initial_deposit_amount' => '200000.000000',
                'annual_interest_rate' => '12.000000',
                'installment_frequency' => 'monthly',
                'installment_count' => 12,
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $this->assertSame(VehicleFinanceAgreementStatus::Draft, $agreement->status);
            $this->assertCount(12, $agreement->installments);

            // Test first installment calculation
            $first = $agreement->installments->first();
            $this->assertSame(1, $first->installment_number);
            $this->assertSame(VehicleFinanceInstallmentStatus::Scheduled, $first->status);
            $this->assertGreaterThan(0, (float) $first->total_due);

            // Activate agreement
            $activated = $service->activate($agreement, $agreement->row_version, $context->actorId);
            $this->assertSame(VehicleFinanceAgreementStatus::Active, $activated->status);

            // Generate payable invoice
            $invoice = $service->createPayableInvoice($first, '2026-01-15', $first->row_version, $context->actorId);
            $this->assertNotNull($invoice);
            $this->assertSame(InvoiceType::Purchase, $invoice->invoice_type);
            $this->assertSame(InvoiceDirection::Inbound, $invoice->direction);

            $first->refresh();
            $this->assertSame($invoice->id, $first->invoice_id);

            $invoice->balance->forceFill(['remaining_amount' => '1.000000'])->save();
            $service->refreshDueStatuses($context->tenantId, $context->organizationUnitId, '2026-01-20');
            $first->refresh();
            $this->assertSame($first->total_due, $first->balance_due);
            $this->assertSame('0.000000', $first->paid_amount);
            $this->assertSame(VehicleFinanceInstallmentStatus::Scheduled, $first->status);
            $this->assertSame(0, $service->refreshDueStatuses($context->tenantId, $context->organizationUnitId, '2026-01-20'));

            app(InvoiceStatusService::class)->transition($invoice, InvoiceStatus::Cancelled, $context->actorId, 'Incorrect payable');
            $first->refresh();
            $this->assertNull($first->invoice_id);
            $this->assertSame('0.000000', $first->paid_amount);
            $this->assertSame($first->total_due, $first->balance_due);
            $this->assertSame('Incorrect payable', VehicleFinanceStatusHistory::query()->where('installment_id', $first->id)->latest('id')->firstOrFail()->reason);
        });
    }

    public function test_vehicle_finance_api_endpoints(): void
    {
        [$context, , $ownerData] = $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        // 1. Index agreements returns 200 without requiring POST fields
        $this->getJson($this->rentalRoot.'/finance-agreements')
            ->assertOk()
            ->assertJsonPath('data', []);

        // 2. Store finance agreement
        $financeTerms = [
            'agreement_number' => 'VFA-API-001',
            'supplier_id' => $ownerData['party_id'],
            'vehicle_id' => $ownerData['vehicle_id'],
            'agreement_date' => '2026-02-01',
            'starts_at' => '2026-02-01T00:00:00+05:30',
            'matures_at' => '2027-02-01T00:00:00+05:30',
            'currency_id' => $ownerData['currency_id'],
            'principal_amount' => '600000.000000',
            'initial_deposit_amount' => '100000.000000',
            'annual_interest_rate' => '10.000000',
            'installment_frequency' => 'monthly',
            'installment_count' => 6,
        ];
        $this->postJson($this->rentalRoot.'/finance-agreements', $financeTerms + ['interest_method' => 'reducing'])
            ->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->postJson($this->rentalRoot.'/finance-agreements', array_replace($financeTerms, ['matures_at' => '2026-04-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('matures_at');

        $preview = $this->postJson($this->rentalRoot.'/finance-agreements/schedule-preview', $financeTerms)
            ->assertOk()
            ->assertJsonPath('data.source', 'automatic')
            ->assertJsonPath('data.period_days', 365)
            ->assertJsonPath('data.totals.principal_due', '500000.000000')
            ->assertJsonPath('data.totals.interest_due', '50000.000000')
            ->assertJsonPath('data.totals.total_due', '550000.000000');
        $this->getJson($this->rentalRoot.'/finance-agreements')->assertOk()->assertJsonCount(0, 'data');
        $createResponse = $this->postJson($this->rentalRoot.'/finance-agreements', $financeTerms)->assertCreated();
        foreach ($preview->json('data.installments') as $index => $installment) {
            foreach ($installment as $field => $value) {
                $createResponse->assertJsonPath("data.installments.$index.$field", $value);
            }
        }

        $agreementId = $createResponse->json('data.id');
        $version = $createResponse->json('data.row_version');

        // 3. Show agreement
        $showResponse = $this->getJson($this->rentalRoot.'/finance-agreements/'.$agreementId)
            ->assertOk()
            ->assertJsonPath('data.id', $agreementId)
            ->assertJsonPath('data.status', 'draft');

        $installmentId = $showResponse->json('data.installments.0.id');
        $installmentVersion = $showResponse->json('data.installments.0.row_version');

        // 4. Activate agreement
        $this->patchJson($this->rentalRoot.'/finance-agreements/'.$agreementId.'/activate', [
            'expected_version' => $version,
        ])->assertOk()->assertJsonPath('data.status', 'active');

        // 5. Create payable invoice for installment
        $this->postJson($this->rentalRoot.'/finance-agreements/installments/'.$installmentId.'/payable', [
            'expected_version' => $installmentVersion,
            'invoice_date' => '2026-03-15',
        ])->assertCreated()->assertJsonPath('data.direction', 'inbound')->assertJsonPath('data.due_date', '2026-03-15');

        // 6. Refresh due statuses
        $this->patchJson($this->rentalRoot.'/finance-agreements/installments/refresh-due-statuses')
            ->assertOk()
            ->assertJsonStructure(['updated']);

        // 7. Test cancelling a draft agreement with custom schedule
        $lenderTerms = [
            'agreement_number' => 'VFA-CUSTOM-001',
            'supplier_id' => $ownerData['party_id'],
            'vehicle_id' => $ownerData['vehicle_id'],
            'agreement_date' => '2026-03-01',
            'starts_at' => '2026-03-01T00:00:00+05:30',
            'matures_at' => '2026-05-01T00:00:00+05:30',
            'currency_id' => $ownerData['currency_id'],
            'principal_amount' => '200000.000000',
            'annual_interest_rate' => '10.000000',
            'installment_frequency' => 'monthly',
            'installment_count' => 2,
            'schedule' => [
                [
                    'installment_number' => 1,
                    'due_date' => '2026-04-01',
                    'principal_due' => '100000.000000',
                    'interest_due' => '10000.000000',
                ],
                [
                    'installment_number' => 2,
                    'due_date' => '2026-05-01',
                    'principal_due' => '100000.000000',
                    'interest_due' => '5000.000000',
                ],
            ],
        ];
        $invalid = $lenderTerms;
        $invalid['schedule'][1]['installment_number'] = 1;
        $this->postJson($this->rentalRoot.'/finance-agreements', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('schedule.1.installment_number');
        $invalid = $lenderTerms;
        $invalid['schedule'][1]['due_date'] = '2026-06-01';
        $this->postJson($this->rentalRoot.'/finance-agreements', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('schedule.1.due_date');
        $invalid = $lenderTerms;
        $invalid['schedule'][1]['principal_due'] = '15.00';
        $this->postJson($this->rentalRoot.'/finance-agreements', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $customDraft = $this->postJson($this->rentalRoot.'/finance-agreements', $lenderTerms)->assertCreated()->json('data');

        $this->assertCount(2, $customDraft['installments']);
        $this->assertSame('100000.000000', $customDraft['installments'][0]['principal_due']);
        $this->assertSame('10000.000000', $customDraft['installments'][0]['interest_due']);

        // Cancel the draft agreement
        $this->patchJson($this->rentalRoot.'/finance-agreements/'.$customDraft['id'].'/cancel', [
            'expected_version' => $customDraft['row_version'],
            'reason' => 'Duplicate agreement entered in error',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->withTenantExecutionContext($context->tenantId, fn () => $this->assertSame(
            'Duplicate agreement entered in error',
            VehicleFinanceStatusHistory::query()->where('finance_agreement_id', $customDraft['id'])->latest('id')->firstOrFail()->reason,
        ));
    }

    public function test_vehicle_finance_agreement_search_filtering(): void
    {
        [$context, , $ownerData] = $this->fixture();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $service = app(VehicleFinanceService::class);

            $a1 = $service->create([
                'agreement_number' => 'VFA-SEARCH-ALPHA',
                'supplier_id' => $ownerData['party_id'],
                'vehicle_id' => $ownerData['vehicle_id'],
                'agreement_date' => '2026-03-01',
                'starts_at' => '2026-03-01T00:00:00+05:30',
                'matures_at' => '2027-03-01T00:00:00+05:30',
                'currency_id' => $ownerData['currency_id'],
                'principal_amount' => '500000.000000',
                'installment_frequency' => 'monthly',
                'installment_count' => 6,
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $a2 = $service->create([
                'agreement_number' => 'VFA-SEARCH-BETA',
                'supplier_id' => $ownerData['party_id'],
                'vehicle_id' => $ownerData['vehicle_id'],
                'agreement_date' => '2026-03-01',
                'starts_at' => '2026-03-01T00:00:00+05:30',
                'matures_at' => '2027-03-01T00:00:00+05:30',
                'currency_id' => $ownerData['currency_id'],
                'principal_amount' => '500000.000000',
                'installment_frequency' => 'monthly',
                'installment_count' => 6,
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $resultsAlpha = $service->paginate($context->tenantId, $context->organizationUnitId, ['search' => 'ALPHA'], 15);
            $this->assertCount(1, $resultsAlpha->items());
            $this->assertSame($a1->id, $resultsAlpha->items()[0]->id);

            $resultsBeta = $service->paginate($context->tenantId, $context->organizationUnitId, ['search' => 'BETA'], 15);
            $this->assertCount(1, $resultsBeta->items());
            $this->assertSame($a2->id, $resultsBeta->items()[0]->id);
        });
    }

    public function test_vehicle_finance_handles_empty_optional_fields_and_query_filters(): void
    {
        [$context, , $ownerData] = $this->loginFixture();

        // 1. Create finance agreement with empty optional fields
        $response = $this->postJson($this->rentalRoot.'/finance-agreements', [
            'supplier_id' => $ownerData['party_id'],
            'vehicle_id' => $ownerData['vehicle_id'],
            'agreement_number' => '',
            'agreement_date' => '2026-04-01',
            'starts_at' => '2026-04-01T00:00:00+05:30',
            'matures_at' => '2026-07-01T00:00:00+05:30',
            'currency_id' => $ownerData['currency_id'],
            'principal_amount' => '300000.000000',
            'initial_deposit_amount' => '',
            'residual_value' => '',
            'interest_method' => '',
            'payment_term_days' => '',
            'tax_group_id' => '',
            'remarks' => '',
            'annual_interest_rate' => '10.000000',
            'installment_frequency' => 'monthly',
            'installment_count' => 3,
        ])->assertCreated();

        $this->assertNotEmpty($response->json('data.agreement_number'));
        $this->assertSame('0.000000', (string) $response->json('data.initial_deposit_amount'));
        $this->assertSame('0.000000', (string) $response->json('data.residual_value'));
        $this->assertNull($response->json('data.remarks'));

        // 2. Query agreements with empty query parameters
        $this->getJson($this->rentalRoot.'/finance-agreements?search=&supplier_id=&vehicle_id=&status=&from=&until=')
            ->assertOk();

        // 3. Refresh due statuses with empty as_at
        $this->patchJson($this->rentalRoot.'/finance-agreements/installments/refresh-due-statuses', [
            'as_at' => '',
        ])->assertOk();
    }

    public function test_vehicle_finance_delete_is_strictly_prohibited(): void
    {
        [$context, , $ownerData] = $this->loginFixture();

        $response = $this->postJson($this->rentalRoot.'/finance-agreements', [
            'supplier_id' => $ownerData['party_id'],
            'vehicle_id' => $ownerData['vehicle_id'],
            'agreement_date' => '2026-03-01',
            'starts_at' => '2026-03-01T00:00:00+05:30',
            'matures_at' => '2027-03-01T00:00:00+05:30',
            'currency_id' => $ownerData['currency_id'],
            'principal_amount' => '300000.000000',
            'annual_interest_rate' => '10.000000',
            'installment_frequency' => 'monthly',
            'installment_count' => 3,
        ])->assertCreated();

        $agreementId = (int) $response->json('data.id');

        $this->deleteJson($this->rentalRoot.'/finance-agreements/'.$agreementId)->assertStatus(405);

        $this->withTenantExecutionContext($context->tenantId, function () use ($agreementId): void {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('Vehicle finance agreements must be preserved for audit history.');
            VehicleFinanceAgreement::query()->findOrFail($agreementId)->delete();
        });
    }
}
