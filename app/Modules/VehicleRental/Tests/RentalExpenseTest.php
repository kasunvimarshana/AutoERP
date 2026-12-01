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
use InvalidArgumentException;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalExpenseService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class RentalExpenseTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_rental_expense_workflow_and_allocations(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $service = app(RentalExpenseService::class);

            $expense = $service->create([
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Fuel->value,
                'expense_date' => '2026-09-10',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '10000.000000',
                'tax_amount' => '0.000000',
                'reference_number' => 'FUEL-001',
                'description' => 'Operational fuel fillup',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $this->assertSame(RentalExpenseStatus::Draft, $expense->status);
            $this->assertSame('10000.000000', (string) $expense->gross_amount);

            // Submit
            $submitted = $service->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $this->assertSame(RentalExpenseStatus::Submitted, $submitted->status);

            // Approve
            $approved = $service->transition($submitted, RentalExpenseStatus::Approved, $submitted->row_version, $context->actorId);
            $this->assertSame(RentalExpenseStatus::Approved, $approved->status);

            // Allocate
            $allocated = $service->transition($approved, RentalExpenseStatus::Allocated, $approved->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'customer_id' => $customerData['party_id'],
                    'net_amount' => '6000.000000',
                    'tax_amount' => '0.000000',
                ],
                [
                    'allocation_type' => RentalExpenseAllocationType::CompanyCost->value,
                    'net_amount' => '4000.000000',
                    'tax_amount' => '0.000000',
                ],
            ]);

            $this->assertSame(RentalExpenseStatus::Allocated, $allocated->status);
            $this->assertCount(2, $allocated->allocations);
        });
    }

    public function test_rental_expense_allocates_to_customer_and_owner_agreements(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);

            $service = app(RentalExpenseService::class);
            $expense = $service->create([
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Toll->value,
                'expense_date' => '2026-09-15',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '5000.000000',
                'reference_number' => 'EX-AG-ALLOC',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $submitted = $service->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $approved = $service->transition($submitted, RentalExpenseStatus::Approved, $submitted->row_version, $context->actorId);

            $allocated = $service->transition($approved, RentalExpenseStatus::Allocated, $approved->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $customerAg->id,
                    'net_amount' => '3000.000000',
                ],
                [
                    'allocation_type' => RentalExpenseAllocationType::OwnerDeduction->value,
                    'target_owner_agreement_id' => $ownerAg->id,
                    'net_amount' => '2000.000000',
                ],
            ]);

            $this->assertSame(RentalExpenseStatus::Allocated, $allocated->status);
            $this->assertCount(2, $allocated->allocations);

            $alloc1 = $allocated->allocations[0];
            $this->assertSame($customerAg->id, $alloc1->target_customer_agreement_id);
            $this->assertSame($customerAg->customer_id, $alloc1->customer_id);

            $alloc2 = $allocated->allocations[1];
            $this->assertSame($ownerAg->id, $alloc2->target_owner_agreement_id);
            $this->assertSame($ownerAg->supplier_id, $alloc2->supplier_id);
        });
    }

    public function test_duplicate_expense_fingerprint_rejected(): void
    {
        [$context, , $ownerData] = $this->fixture();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            $service = app(RentalExpenseService::class);

            $payload = [
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Toll->value,
                'expense_date' => '2026-09-10',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '1500.000000',
                'reference_number' => 'TOLL-EXACT',
            ];

            $service->create($payload, $context->tenantId, $context->organizationUnitId, $context->actorId);

            $this->expectException(InvalidArgumentException::class);
            $service->create($payload, $context->tenantId, $context->organizationUnitId, $context->actorId);
        });
    }

    public function test_rental_expense_api_endpoints(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture();

        // 1. Index expenses returns 200 without requiring POST fields
        $this->getJson($this->rentalRoot.'/expenses')
            ->assertOk()
            ->assertJsonPath('data', []);

        // 2. Store expense
        $createResponse = $this->postJson($this->rentalRoot.'/expenses', [
            'vehicle_id' => $ownerData['vehicle_id'],
            'expense_type' => RentalExpenseType::Maintenance->value,
            'expense_date' => '2026-09-12',
            'currency_id' => $ownerData['currency_id'],
            'net_amount' => '8000.000000',
            'reference_number' => 'MAINT-001',
            'description' => 'Regular service',
        ])->assertCreated();

        $expenseId = $createResponse->json('data.id');
        $version = $createResponse->json('data.row_version');

        // 3. Show expense
        $this->getJson($this->rentalRoot.'/expenses/'.$expenseId)
            ->assertOk()
            ->assertJsonPath('data.id', $expenseId)
            ->assertJsonPath('data.status', 'draft');
        $this->getJson($this->rentalRoot.'/expenses?date_from=2026-09-12&date_to=2026-09-12')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->rentalRoot.'/expenses?date_to=2026-09-11')
            ->assertOk()->assertJsonCount(0, 'data');

        $edited = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId, [
            'expected_version' => $version,
            'net_amount' => '7500.000000',
            'tax_amount' => '500.000000',
            'description' => null,
        ])->assertOk()
            ->assertJsonPath('data.gross_amount', '8000.000000')
            ->assertJsonPath('data.reference_number', 'MAINT-001')
            ->assertJsonPath('data.description', null);
        $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId, [
            'expected_version' => $version,
            'tax_amount' => '100',
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $version = $edited->json('data.row_version');

        // 4. Transition to submitted
        $submittedResponse = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $version,
            'status' => RentalExpenseStatus::Submitted->value,
        ])->assertOk();

        $version = $submittedResponse->json('data.row_version');

        // 5. Transition to approved
        $approvedResponse = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $version,
            'status' => RentalExpenseStatus::Approved->value,
        ])->assertOk();

        $version = $approvedResponse->json('data.row_version');

        $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId, [
            'expected_version' => $version,
            'net_amount' => '5.00',
        ])->assertConflict();
        $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $version,
            'status' => RentalExpenseStatus::Allocated->value,
            'allocations' => [
                ['allocation_type' => 'unknown', 'net_amount' => '-100'],
                ['allocation_type' => 'company_cost', 'net_amount' => '8100'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['allocations.0.allocation_type', 'allocations.0.net_amount']);

        // 6. Transition to allocated
        $allocatedResponse = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $version,
            'status' => RentalExpenseStatus::Allocated->value,
            'allocations' => [
                [
                    'allocation_type' => RentalExpenseAllocationType::CompanyCost->value,
                    'net_amount' => '7500.000000',
                    'tax_amount' => '500.000000',
                ],
            ],
        ])->assertOk();

        $this->assertSame('allocated', $allocatedResponse->json('data.status'));
        $this->assertCount(1, $allocatedResponse->json('data.allocations'));
    }

    public function test_expense_handles_empty_optional_fields_and_query_filters(): void
    {
        [$context, , $ownerData] = $this->loginFixture();

        // 1. Create expense with empty string optional fields
        $createResponse = $this->postJson($this->rentalRoot.'/expenses', [
            'vehicle_id' => $ownerData['vehicle_id'],
            'expense_type' => RentalExpenseType::Fuel->value,
            'expense_date' => '2026-09-15',
            'currency_id' => $ownerData['currency_id'],
            'net_amount' => '5000.000000',
            'expense_number' => '',
            'customer_agreement_id' => '',
            'vehicle_use_id' => '',
            'running_chart_id' => '',
            'supplier_id' => '',
            'employee_id' => '',
            'tax_group_id' => '',
            'tax_amount' => '',
            'reference_number' => '',
            'description' => '',
        ])->assertCreated();

        $expenseId = $createResponse->json('data.id');
        $version = $createResponse->json('data.row_version');

        $this->assertNotEmpty($createResponse->json('data.expense_number'));
        $this->assertSame('0.000000', (string) $createResponse->json('data.tax_amount'));
        $this->assertSame('5000.000000', (string) $createResponse->json('data.gross_amount'));
        $this->assertNull($createResponse->json('data.reference_number'));
        $this->assertNull($createResponse->json('data.description'));

        // 2. Query index with empty filter parameters
        $this->getJson($this->rentalRoot.'/expenses?search=&expense_type=&vehicle_id=&status=&from=&until=')
            ->assertOk();

        // 3. Transition to submitted then approved
        $submitted = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $version,
            'status' => RentalExpenseStatus::Submitted->value,
        ])->assertOk();

        $approved = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $submitted->json('data.row_version'),
            'status' => RentalExpenseStatus::Approved->value,
        ])->assertOk();

        // 4. Transition to allocated with empty optional allocation fields
        $allocated = $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', [
            'expected_version' => $approved->json('data.row_version'),
            'status' => RentalExpenseStatus::Allocated->value,
            'allocations' => [
                [
                    'allocation_type' => RentalExpenseAllocationType::CompanyCost->value,
                    'net_amount' => '5000.000000',
                    'tax_amount' => '',
                    'markup_amount' => '',
                    'withholding_amount' => '',
                    'target_customer_agreement_id' => '',
                    'customer_id' => '',
                    'supplier_id' => '',
                    'employee_id' => '',
                    'notes' => '',
                ],
            ],
        ])->assertOk();

        $this->assertSame('allocated', $allocated->json('data.status'));
        $this->assertCount(1, $allocated->json('data.allocations'));
        $alloc = $allocated->json('data.allocations.0');
        $this->assertSame('0.000000', (string) $alloc['tax_amount']);
        $this->assertSame('5000.000000', (string) $alloc['total_amount']);
    }

    public function test_expense_rejects_amounts_outside_decimal_storage_precision(): void
    {
        [, $customer, $owner] = $this->loginFixture();
        $url = $this->rentalRoot.'/expenses';
        $payload = [
            'vehicle_id' => $owner['vehicle_id'],
            'expense_type' => 'fuel',
            'expense_date' => '2026-11-20',
            'currency_id' => $customer['currency_id'],
        ];

        $this->postJson($url, $payload + ['net_amount' => '1e2'])
            ->assertUnprocessable()->assertJsonValidationErrors('net_amount');
        $this->postJson($url, $payload + ['net_amount' => '99999999999999.00', 'tax_amount' => '1.00'])
            ->assertUnprocessable()->assertJsonValidationErrors('tax_amount');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_rental_expense_delete_is_strictly_prohibited(): void
    {
        [$context, , $ownerData] = $this->loginFixture();

        $createResponse = $this->postJson($this->rentalRoot.'/expenses', [
            'vehicle_id' => $ownerData['vehicle_id'],
            'expense_type' => RentalExpenseType::Fuel->value,
            'expense_date' => '2026-09-15',
            'currency_id' => $ownerData['currency_id'],
            'net_amount' => '3000.000000',
        ])->assertCreated();

        $expenseId = (int) $createResponse->json('data.id');

        $this->deleteJson($this->rentalRoot.'/expenses/'.$expenseId)->assertStatus(405);

        $this->withTenantExecutionContext($context->tenantId, function () use ($expenseId): void {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('Rental expenses must be preserved for audit history.');
            RentalExpense::query()->findOrFail($expenseId)->delete();
        });
    }

    public function test_customer_recovery_allocation_can_be_billed_as_invoice_and_double_billing_is_rejected(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);
            $customerAg->refresh();

            $service = app(RentalExpenseService::class);
            $expense = $service->create([
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Fuel->value,
                'expense_date' => '2026-09-15',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '4500.000000',
                'reference_number' => 'FUEL-RECOVER-01',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $submitted = $service->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $approved = $service->transition($submitted, RentalExpenseStatus::Approved, $submitted->row_version, $context->actorId);

            $allocated = $service->transition($approved, RentalExpenseStatus::Allocated, $approved->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $customerAg->id,
                    'net_amount' => '4500.000000',
                ],
            ]);

            $allocation = $allocated->allocations->first();
            $this->assertNull($allocation->invoice_id);

            // Bill allocation as invoice
            $invoice = $service->billAllocation($allocation, $context, [
                'expected_allocation_version' => $allocation->row_version,
                'expected_agreement_version' => $customerAg->row_version,
                'invoice_date' => '2026-09-16',
                'exchange_rate' => '1.000000',
            ]);

            $this->assertNotNull($invoice->id);
            $allocation->refresh();
            $this->assertSame($invoice->id, $allocation->invoice_id);

            // Double billing is rejected
            $this->expectException(ConflictHttpException::class);
            $service->billAllocation($allocation, $context, [
                'expected_allocation_version' => $allocation->row_version,
                'expected_agreement_version' => $customerAg->row_version,
                'invoice_date' => '2026-09-16',
                'exchange_rate' => '1.000000',
            ]);
        });
    }

    public function test_bill_allocation_api_endpoint(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(modules: [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        [$allocId, $agreementVersion, $expenseId, $expenseVersion] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): array {
            $agreements = app(AgreementService::class);
            $customerAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $activated = $agreements->change(AgreementKind::Customer, $context, $customerAg->id, $customerAg->row_version, AgreementAction::Activate);

            $service = app(RentalExpenseService::class);
            $expense = $service->create([
                'vehicle_id' => $ownerData['vehicle_id'],
                'expense_type' => RentalExpenseType::Toll->value,
                'expense_date' => '2026-09-18',
                'currency_id' => $ownerData['currency_id'],
                'net_amount' => '1200.000000',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            $submitted = $service->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $approved = $service->transition($submitted, RentalExpenseStatus::Approved, $submitted->row_version, $context->actorId);
            $allocated = $service->transition($approved, RentalExpenseStatus::Allocated, $approved->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $customerAg->id,
                    'net_amount' => '1200.000000',
                ],
            ]);

            return [$allocated->allocations->first()->id, $activated->row_version, $allocated->id, $allocated->row_version];
        });

        $resp = $this->postJson($this->rentalRoot.'/expenses/allocations/'.$allocId.'/bill', [
            'expected_allocation_version' => 1,
            'expected_agreement_version' => $agreementVersion,
            'invoice_date' => '2026-09-19',
            'exchange_rate' => '1.000000',
            'is_debit_note' => true,
        ])->assertCreated();

        $this->assertSame('1200.000000', $resp->json('data.grand_total'));
        $this->getJson($this->rentalRoot.'/expenses/'.$expenseId)->assertOk()
            ->assertJsonPath('data.allocations.0.invoice.status', InvoiceStatus::Draft->value);

        $reversal = ['status' => RentalExpenseStatus::Reversed->value, 'expected_version' => $expenseVersion];
        $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', $reversal)->assertConflict();

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $resp): void {
            $invoice = Invoice::query()->findOrFail($resp->json('data.id'));
            app(InvoiceStatusService::class)->transition($invoice, InvoiceStatus::Cancelled, $context->actorId, 'Cancel expense recovery');
        });
        $this->patchJson($this->rentalRoot.'/expenses/'.$expenseId.'/transition', $reversal)
            ->assertOk()->assertJsonPath('data.allocations.0.status', 'reversed');
        $this->postJson($this->rentalRoot.'/expenses/allocations/'.$allocId.'/bill', [
            'expected_allocation_version' => 4,
            'invoice_date' => '2026-09-19',
            'exchange_rate' => '1.000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('allocation');
    }
}
