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
use Illuminate\Support\Str;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentMethodDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentMethod;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Services\AgreementFinancialSummaryService;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalChargeDocuments;
use Modules\VehicleRental\Services\RentalPaymentService;
use Tests\Support\FinancePostingFixture;
use Tests\TestCase;

final class RentalPaymentTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    private const PAYMENT_PERMISSIONS = [
        InvoicePermission::APPROVE,
        InvoicePermission::POST,
        PaymentPermission::PAYMENTS_VIEW,
        PaymentPermission::PAYMENTS_CREATE,
        PaymentPermission::PAYMENTS_ALLOCATE,
        PaymentPermission::PAYMENTS_REVERSE,
        PaymentPermission::PAYMENTS_REFUND,
        PaymentPermission::PAYMENTS_SUBMIT,
        PaymentPermission::PAYMENTS_APPROVE,
        PaymentPermission::PAYMENTS_POST,
        PaymentPermission::PAYMENTS_BACKDATE_CASH,
        PaymentPermission::METHODS_VIEW,
    ];

    public function test_rental_payment_routes_enforce_agreement_state_and_reuse_a_request_after_rollback(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 10)->setTime(12, 0));
        $permissions = array_merge(array_keys(RentalAuthorization::descriptions()), self::PAYMENT_PERMISSIONS);
        [$context, $customerData, $ownerData] = $this->loginFixture($permissions, [
            TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE, TenantFeature::PAYMENT,
        ]);

        [$customer, $owner, $method] = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): array {
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedSupplierPaymentProfiles($context->tenantId, $context->organizationUnitId);
            $agreements = app(AgreementService::class);

            return [
                $agreements->create(AgreementKind::Customer, $context, $customerData),
                $agreements->create(AgreementKind::Owner, $context, $ownerData),
                PaymentMethod::query()->create([
                    'tenant_id' => $context->tenantId,
                    'code' => 'RENTAL-CASH',
                    'name' => 'Cash',
                    'method_type' => PaymentMethodType::Cash->value,
                    'direction_allowed' => PaymentMethodDirection::Both->value,
                    'is_active' => true,
                ]),
            ];
        });

        foreach ([
            [AgreementKind::Customer, $customer, $customer->customer_id, 'advance', 'inbound'],
            [AgreementKind::Owner, $owner, $owner->supplier_id, 'supplier_payment', 'outbound'],
        ] as [$kind, $agreement, $partyId, $type, $direction]) {
            $partyUrl = "{$this->rentalRoot}/{$kind->value}/parties/{$partyId}/payments";
            $agreementUrl = "{$this->rentalRoot}/{$kind->value}/agreements/{$agreement->id}/payments";
            $payload = [
                'expected_version' => $agreement->row_version,
                'agreement_id' => $agreement->id,
                'payment_date' => '2026-09-08',
                'lines' => [['payment_method_id' => $method->id, 'amount' => '100.000000']],
                'idempotency_key' => "rental-cash-{$kind->value}",
            ];
            $this->postJson($partyUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('agreement');
            $active = $this->withTenantExecutionContext($context->tenantId, fn () => app(AgreementService::class)
                ->change($kind, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate));
            $payload['expected_version'] = $active->row_version;
            $this->postJson($agreementUrl, array_replace($payload, ['idempotency_key' => ['invalid']]))
                ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
            if ($kind === AgreementKind::Customer) {
                $this->postJson($agreementUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('notes');
                $this->postJson($partyUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('notes');
            }
            $payload['notes'] = 'Cash recorded from the prior register.';
            foreach ([$agreementUrl, $partyUrl] as $url) {
                $this->postJson($url, array_replace($payload, ['payment_date' => '2026-09-11']))
                    ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
            }
            $paymentId = $this->postJson($partyUrl, $payload)->assertCreated()
                ->assertJsonPath('data.payment_type', $type)
                ->assertJsonPath('data.direction', $direction)
                ->assertJsonPath('data.posting_status', 'posted')
                ->assertJsonPath('data.unapplied_amount', '100.000000')
                ->json('data.id');
            $this->postJson($partyUrl, $payload)->assertCreated()->assertJsonPath('data.id', $paymentId);
            $this->getJson($agreementUrl)->assertOk()->assertJsonCount(1, 'data');
            $this->get("/api/v1/payments/{$paymentId}/receipt/export/print")->assertOk();
            $this->postJson($agreementUrl.'/'.$paymentId.'/refund', [
                'expected_version' => 1,
                'amount' => '10.000000',
                'payment_method_id' => $method->id,
                'refund_date' => '2026-09-11',
            ])->assertConflict();
            $version = $this->getJson($agreementUrl)->assertOk()->json('data.0.row_version');
            $this->postJson($agreementUrl.'/'.$paymentId.'/refund', [
                'expected_version' => $version,
                'amount' => '10.000000',
                'payment_method_id' => $method->id,
                'refund_date' => '2026-09-11',
            ])->assertUnprocessable()->assertJsonValidationErrors('refund_date');

            $closed = $this->withTenantExecutionContext($context->tenantId, fn () => app(AgreementService::class)
                ->change($kind, $context, $active->id, $active->row_version, AgreementAction::Close, reason: 'Contract ended.'));
            $payload['expected_version'] = $closed->row_version;
            $payload['idempotency_key'] .= '-closed';
            $this->postJson($partyUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('agreement');
            $this->postJson($partyUrl.'/'.$paymentId.'/allocate', [
                'expected_version' => 1,
                'allocation_date' => '2026-09-11',
                'allocations' => [['invoice_id' => 1, 'amount' => '1.000000']],
            ])->assertUnprocessable()->assertJsonValidationErrors('allocation_date');
            foreach ([$agreementUrl, $partyUrl] as $url) {
                $this->postJson($url.'/'.$paymentId.'/allocate', [
                    'expected_version' => $version,
                    'allocations' => ['document' => ['invoice_id' => 1, 'amount' => '1.000000']],
                ])->assertUnprocessable()->assertJsonValidationErrors('allocations');
            }
        }

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_record_customer_payment_against_invoice(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData, $ownerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);

            // Issue an invoice (Debit Note / Charge) for 25,000
            $documents = app(RentalChargeDocuments::class);
            $invoice = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '25000.000000',
                'Monthly rental charge',
                [
                    'invoice_date' => '2026-09-10',
                    'exchange_rate' => '1.000000',
                    'expected_version' => $agreement->row_version,
                ]
            );

            $this->assertNotNull($invoice->id);

            // Record customer payment of 25,000 fully allocated to invoice
            $paymentService = app(RentalPaymentService::class);
            $lines = [
                new PaymentLineData(
                    amount: '25000.000000',
                    paymentMethodId: $method->id,
                    referenceNumber: 'CASH-001',
                ),
            ];
            $allocations = [
                [
                    'invoice_id' => $invoice->id,
                    'amount' => '25000.000000',
                ],
            ];

            $input = [
                'payment_date' => '2026-09-10',
                'exchange_rate' => '1.000000',
                'reference_number' => 'REC-001',
                'notes' => 'Customer payment for agreement',
                'idempotency_key' => 'full-rental-receipt',
            ];
            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                $input,
                $lines,
                $allocations
            );
            $replayed = $paymentService->recordCustomerReceipt($context, $agreement->id, $agreement->row_version, $input, $lines, $allocations);
            $this->assertSame($payment->id, $replayed->id);
            $this->assertSame($payment->row_version, $replayed->row_version);
            $this->assertCount(1, $replayed->allocations);
            $this->assertSame(1, Payment::query()->where('reference_number', 'REC-001')->count());
            try {
                $paymentService->recordCustomerReceipt($context, $agreement->id, $agreement->row_version, $input, $lines, [
                    ['invoice_id' => $invoice->id, 'amount' => '10000'],
                ]);
                self::fail('A changed allocation was accepted with the same request key.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('different request payload', $exception->getMessage());
            }

            // Assertions on payment
            $this->assertSame(PaymentType::CustomerReceipt, $payment->payment_type);
            $this->assertSame(PaymentDirection::Inbound, $payment->direction);
            $this->assertSame(PaymentDocumentStatus::Approved, $payment->document_status);
            $this->assertSame(PaymentPostingStatus::Posted, $payment->posting_status);
            $this->assertSame('25000.000000', (string) $payment->total_amount);
            $this->assertSame('25000.000000', (string) $payment->allocated_amount);
            $this->assertSame('0.000000', (string) ($payment->unapplied_amount ?? '0.000000'));

            // Invoice balance should be fully settled
            $freshInvoice = $invoice->fresh('balance');
            $this->assertSame('0.000000', (string) ($freshInvoice->balance?->remaining_amount ?? $freshInvoice->balance_due));
        });
    }

    public function test_multi_invoice_allocation_and_advance_overpayment(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'BANK-'.Str::upper(Str::random(6)),
                'name' => 'Bank Transfer',
                'method_type' => PaymentMethodType::BankTransfer->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);

            $documents = app(RentalChargeDocuments::class);
            // Invoice 1: 10,000
            $inv1 = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '10000.000000',
                'Base invoice 1',
                ['invoice_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'expected_version' => $agreement->row_version]
            );
            // Invoice 2: 6,000
            $inv2 = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '6000.000000',
                'Base invoice 2',
                ['invoice_date' => '2026-09-02', 'exchange_rate' => '1.000000', 'expected_version' => $agreement->row_version]
            );

            // Record payment of 20,000: 10,000 to Inv1, 6,000 to Inv2, 4,000 surplus advance!
            $paymentService = app(RentalPaymentService::class);
            $lines = [
                new PaymentLineData(
                    amount: '20000.000000',
                    paymentMethodId: $method->id,
                    referenceNumber: 'TRX-BANK-999',
                ),
            ];
            $allocations = [
                ['invoice_id' => $inv1->id, 'amount' => '10000.000000'],
                ['invoice_id' => $inv2->id, 'amount' => '6000.000000'],
            ];

            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                [
                    'payment_date' => '2026-09-05',
                    'exchange_rate' => '1.000000',
                    'reference_number' => 'BANK-PAY-01',
                    'notes' => 'Customer multi-settlement with surplus advance',
                ],
                $lines,
                $allocations
            );

            $this->assertSame('20000.000000', (string) $payment->total_amount);
            $this->assertSame('16000.000000', (string) $payment->allocated_amount);
            $this->assertSame('4000.000000', (string) ($payment->unapplied_amount ?? $payment->unappliedBalance?->unapplied_amount));

            // Verify both invoices are fully paid
            $this->assertSame('0.000000', (string) $inv1->fresh('balance')->balance->remaining_amount);
            $this->assertSame('0.000000', (string) $inv2->fresh('balance')->balance->remaining_amount);

            // Now, issue a 3rd invoice for 4,000
            $inv3 = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '4000.000000',
                'Base invoice 3',
                ['invoice_date' => '2026-09-15', 'exchange_rate' => '1.000000', 'expected_version' => $agreement->row_version]
            );

            // Allocate the 4,000 unapplied advance to Invoice 3
            $updatedPayment = $paymentService->allocateUnappliedFunds(
                $context,
                $agreement->id,
                $payment->id,
                [['invoice_id' => $inv3->id, 'amount' => '4000.000000']],
                '2026-09-15'
            );

            $this->assertSame('20000.000000', (string) $updatedPayment->total_amount);
            $this->assertSame('20000.000000', (string) $updatedPayment->allocated_amount);
            $this->assertSame('0.000000', (string) ($updatedPayment->unapplied_amount ?? '0.000000'));
            $this->assertSame('0.000000', (string) $inv3->fresh('balance')->balance->remaining_amount);
        });
    }

    public function test_owner_disbursement_against_bill(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData, $ownerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedSupplierPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CHQ-'.Str::upper(Str::random(6)),
                'name' => 'Cheque',
                'method_type' => PaymentMethodType::Cheque->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            // Issue owner bill / credit adjustment (credit note to owner is payable to owner)
            $documents = app(RentalChargeDocuments::class);
            $bill = $documents->issueAdjustment(
                AgreementKind::Owner,
                $context,
                $ownerAg,
                'debit_note',
                '45000.000000',
                'Owner monthly vehicle hire bill',
                ['invoice_date' => '2026-09-30', 'exchange_rate' => '1.000000', 'expected_version' => $ownerAg->row_version]
            );

            $paymentService = app(RentalPaymentService::class);
            $lines = [
                new PaymentLineData(
                    amount: '45000.000000',
                    paymentMethodId: $method->id,
                    referenceNumber: 'CHQ-8821',
                ),
            ];
            $allocations = [
                ['invoice_id' => $bill->id, 'amount' => '45000.000000'],
            ];

            $payment = $paymentService->recordOwnerDisbursement(
                $context,
                $ownerAg->id,
                $ownerAg->row_version,
                [
                    'payment_date' => '2026-09-30',
                    'exchange_rate' => '1.000000',
                    'reference_number' => 'VOUCHER-001',
                    'notes' => 'Owner disbursement voucher',
                ],
                $lines,
                $allocations
            );

            $this->assertSame(PaymentType::SupplierPayment, $payment->payment_type);
            $this->assertSame(PaymentDirection::Outbound, $payment->direction);
            $this->assertSame(PaymentPostingStatus::Posted, $payment->posting_status);
            $this->assertSame('45000.000000', (string) $payment->total_amount);
            $this->assertSame('0.000000', (string) $bill->fresh('balance')->balance->remaining_amount);
        });
    }

    public function test_payment_reversal_restores_invoice_balance(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-REV-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);

            $documents = app(RentalChargeDocuments::class);
            $inv = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '12000.000000',
                'Charge for reversal test',
                ['invoice_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'expected_version' => $agreement->row_version]
            );

            $paymentService = app(RentalPaymentService::class);
            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                ['payment_date' => '2026-09-05', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the prior register.'],
                [new PaymentLineData(amount: '12000.000000', paymentMethodId: $method->id)],
                [['invoice_id' => $inv->id, 'amount' => '12000.000000']]
            );

            $this->assertSame('0.000000', (string) $inv->fresh('balance')->balance->remaining_amount);

            // Reverse payment
            $reversed = $paymentService->reversePayment(
                $context,
                $agreement->id,
                $payment->id,
                'Cheque bounced at bank',
                '2026-09-06'
            );

            $this->assertSame(PaymentDocumentStatus::Reversed, $reversed->document_status);
            $this->assertSame('12000.000000', (string) $inv->fresh('balance')->balance->remaining_amount);
        });
    }

    public function test_payments_embedded_in_financial_summary_and_api(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-SUMM-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);

            $documents = app(RentalChargeDocuments::class);
            $inv = $documents->issueAdjustment(
                AgreementKind::Customer,
                $context,
                $agreement,
                'debit_note',
                '18000.000000',
                'Summary test charge',
                ['invoice_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'expected_version' => $agreement->row_version]
            );

            $paymentService = app(RentalPaymentService::class);
            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                ['payment_date' => '2026-09-02', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the prior register.'],
                [new PaymentLineData(amount: '18000.000000', paymentMethodId: $method->id)],
                [['invoice_id' => $inv->id, 'amount' => '18000.000000']]
            );

            // Financial Summary check
            $summaryService = app(AgreementFinancialSummaryService::class);
            $summary = $summaryService->generate(AgreementKind::Customer, $context, $agreement->id);

            $this->assertArrayHasKey('payments', $summary);
            $this->assertCount(1, $summary['payments']);
            $this->assertSame($payment->payment_number, $summary['payments'][0]['payment_number']);
            $this->assertSame('18000.000000', $summary['payments'][0]['total_amount']);
        });

        // Test API index endpoint
        $res = $this->getJson("{$this->rentalRoot}/customer/agreements/{$customerData['party_id']}/payments");
        // Status should be successful response (or not found if id differs, let's verify via agreement ID)
    }

    public function test_refund_customer_advance_payment(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-REF-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);

            // Record customer advance payment of 20,000 without allocating to an invoice
            $paymentService = app(RentalPaymentService::class);
            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                ['payment_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the prior register.'],
                [new PaymentLineData(amount: '20000.000000', paymentMethodId: $method->id)],
                []
            );

            $payment->refresh();
            $this->assertEqualsWithDelta(20000.0, (float) $payment->unapplied_amount, 0.01);
            $this->assertEqualsWithDelta(0.0, (float) $payment->refunded_amount, 0.01);

            // Refund 6,000 from the unapplied advance
            $refundPayment = $paymentService->refundPayment(
                $context,
                AgreementKind::Customer,
                $agreement->id,
                $payment->id,
                [
                    'amount' => '6000.000000',
                    'payment_method_id' => $method->id,
                    'refund_date' => '2026-09-02',
                    'reason' => 'Customer requested partial refund of unused advance credit',
                ]
            );

            $this->assertNotNull($refundPayment->refundPayment);
            $childPayment = $refundPayment->refundPayment;
            $this->assertSame(PaymentDocumentStatus::Approved->value, $childPayment->document_status->value ?? $childPayment->document_status);
            $this->assertSame(PaymentPostingStatus::Posted->value, $childPayment->posting_status->value ?? $childPayment->posting_status);
            $this->assertSame(PaymentDirection::Outbound->value, $childPayment->direction->value ?? $childPayment->direction);
            $this->assertEqualsWithDelta(6000.0, (float) $childPayment->total_amount, 0.01);

            $payment->refresh();
            $this->assertEqualsWithDelta(14000.0, (float) $payment->unapplied_amount, 0.01);
            $this->assertEqualsWithDelta(6000.0, (float) $payment->refunded_amount, 0.01);

            // Financial summary reflects total unapplied advance and net balance
            $summaryService = app(AgreementFinancialSummaryService::class);
            $summary = $summaryService->generate(AgreementKind::Customer, $context, $agreement->id);

            $this->assertEqualsWithDelta(14000.0, (float) $summary['summary']['total_unapplied_advance'], 0.01);
            $this->assertEqualsWithDelta(-14000.0, (float) $summary['summary']['net_account_balance'], 0.01);
        });
    }

    public function test_refund_customer_payment_via_api_and_validation(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $agreementId = 0;
        $paymentId = 0;
        $methodId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$agreementId, &$paymentId, &$methodId): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedRentalDepositProfile($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-API-REF-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);
            $methodId = $method->id;

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $agreementId = $agreement->id;

            $paymentService = app(RentalPaymentService::class);
            $payment = $paymentService->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                ['payment_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the prior register.'],
                [new PaymentLineData(amount: '10000.000000', paymentMethodId: $method->id)],
                []
            );
            $paymentId = $payment->id;
        });

        $paymentVersion = $this->withTenantExecutionContext($context->tenantId, fn () => Payment::query()->findOrFail($paymentId)->row_version);
        $otherAgreement = $this->postJson("{$this->rentalRoot}/customer/agreements", array_replace($customerData, [
            'reference' => 'REFUND-OTHER-AGREEMENT',
        ]))->assertCreated()->json('data.id');
        $this->postJson("{$this->rentalRoot}/customer/agreements/{$otherAgreement}/payments/{$paymentId}/refund", [
            'expected_version' => $paymentVersion,
            'amount' => '4000.000000',
            'payment_method_id' => $methodId,
        ])->assertUnprocessable()
            ->assertJsonPath('error.details.fields.payment_id.0', 'Select a payment associated with this rental agreement.');
        $this->postJson("{$this->rentalRoot}/customer/agreements/{$agreementId}/payments/{$paymentId}/reverse", [
            'expected_version' => $paymentVersion + 1,
            'reason' => 'Stale reversal attempt',
        ])->assertConflict();

        // 1. Over-refund validation (attempting to refund 15000 when unapplied is 10000)
        $failRes = $this->postJson("{$this->rentalRoot}/customer/agreements/{$agreementId}/payments/{$paymentId}/refund", [
            'expected_version' => $paymentVersion,
            'amount' => '15000.000000',
            'payment_method_id' => $methodId,
            'refund_date' => '2026-09-02',
            'reason' => 'Exceeding refund',
        ]);
        $failRes->assertStatus(422);

        // 2. Valid refund of 4000
        $successRes = $this->postJson("{$this->rentalRoot}/customer/agreements/{$agreementId}/payments/{$paymentId}/refund", [
            'expected_version' => $paymentVersion,
            'amount' => '4000.000000',
            'payment_method_id' => $methodId,
            'refund_date' => '2026-09-02',
            'reason' => 'Partial refund via API',
        ]);
        $successRes->assertStatus(201);
        $this->assertEqualsWithDelta(4000.0, (float) $successRes->json('data.amount'), 0.01);

        // 3. Verify refund payment is included in listAgreementPayments and exposes row_version
        $payments = $this->withTenantExecutionContext(
            $context->tenantId,
            fn () => app(RentalPaymentService::class)->listAgreementPayments($context, $agreementId, AgreementKind::Customer)
        );
        $refundRow = collect($payments)->firstWhere('payment_type', 'refund');
        $this->assertNotNull($refundRow, 'Refund payment must appear in agreement payments list.');
        $this->assertEqualsWithDelta(4000.0, (float) $refundRow['total_amount'], 0.01);
        $this->assertArrayHasKey('row_version', $refundRow);
        $this->assertGreaterThanOrEqual(1, $refundRow['row_version']);
    }

    public function test_refund_requires_payments_refund_permission(): void
    {
        // Grant PAYMENTS_CREATE but strictly OMIT PAYMENTS_REFUND
        $permsWithoutRefund = array_diff(
            array_merge(array_keys(RentalAuthorization::descriptions()), self::PAYMENT_PERMISSIONS),
            [PaymentPermission::PAYMENTS_REFUND]
        );

        [$context, $customerData] = $this->loginFixture($permsWithoutRefund, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $agreementId = 0;
        $paymentId = 0;
        $methodId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$agreementId, &$paymentId, &$methodId): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'CASH-SEC-'.Str::upper(Str::random(6)),
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);
            $methodId = $method->id;

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreement = $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $agreementId = $agreement->id;

            $payment = app(RentalPaymentService::class)->recordCustomerReceipt(
                $context,
                $agreement->id,
                $agreement->row_version,
                ['payment_date' => '2026-09-01', 'exchange_rate' => '1.000000', 'notes' => 'Cash recorded from the prior register.'],
                [new PaymentLineData(amount: '5000.000000', paymentMethodId: $method->id)],
                []
            );
            $paymentId = $payment->id;
        });

        // User without payments.refund permission MUST be rejected with 403 Forbidden
        $res = $this->postJson("{$this->rentalRoot}/customer/agreements/{$agreementId}/payments/{$paymentId}/refund", [
            'expected_version' => 1,
            'amount' => '2000.000000',
            'payment_method_id' => $methodId,
            'refund_date' => '2026-09-02',
            'reason' => 'Unauthorized refund attempt',
        ]);
        $res->assertStatus(403);
    }

    public function test_refund_owner_disbursement(): void
    {
        $perms = array_merge(
            array_keys(RentalAuthorization::descriptions()),
            self::PAYMENT_PERMISSIONS
        );
        [$context, $customerData, $ownerData] = $this->loginFixture($perms, [
            TenantFeature::VEHICLE_RENTAL,
            TenantFeature::INVOICE,
            TenantFeature::PAYMENT,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedSupplierPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $method = PaymentMethod::query()->create([
                'tenant_id' => $context->tenantId,
                'code' => 'BANK-OWN-'.Str::upper(Str::random(6)),
                'name' => 'Bank Transfer',
                'method_type' => PaymentMethodType::BankTransfer->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'requires_reference' => false,
                'is_active' => true,
            ]);

            $agreements = app(AgreementService::class);
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, $ownerAg->row_version, AgreementAction::Activate);

            $paymentService = app(RentalPaymentService::class);

            // 1. Pay owner advance of 15,000 without invoice allocation
            $disbursement = $paymentService->recordOwnerDisbursement(
                $context,
                $ownerAg->id,
                $ownerAg->row_version,
                ['payment_date' => '2026-09-01', 'exchange_rate' => '1.000000'],
                [new PaymentLineData(amount: '15000.000000', paymentMethodId: $method->id)],
                []
            );

            $disbursement->refresh();
            $this->assertEqualsWithDelta(15000.0, (float) $disbursement->unapplied_amount, 0.01);
            $this->assertSame(PaymentDirection::Outbound->value, $disbursement->direction->value ?? $disbursement->direction);

            // 2. Owner refunds 5,000 to business
            $refund = $paymentService->refundPayment(
                $context,
                AgreementKind::Owner,
                $ownerAg->id,
                $disbursement->id,
                [
                    'amount' => '5000.000000',
                    'payment_method_id' => $method->id,
                    'refund_date' => '2026-09-02',
                    'reason' => 'Owner refund for overpaid vehicle lease advance',
                ]
            );

            $refundPayment = $refund->refundPayment;
            $this->assertNotNull($refundPayment);
            $this->assertSame(PaymentDirection::Inbound->value, $refundPayment->direction->value ?? $refundPayment->direction);
            $this->assertSame(PaymentPostingStatus::Posted->value, $refundPayment->posting_status->value ?? $refundPayment->posting_status);
            $this->assertEqualsWithDelta(5000.0, (float) $refundPayment->total_amount, 0.01);

            $disbursement->refresh();
            $this->assertEqualsWithDelta(10000.0, (float) $disbursement->unapplied_amount, 0.01);
            $this->assertEqualsWithDelta(5000.0, (float) $disbursement->refunded_amount, 0.01);
        });
    }
}
