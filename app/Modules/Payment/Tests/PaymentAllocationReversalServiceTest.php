<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoicePostingPlanFactory;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentMethodDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Payment\Services\PaymentAllocationReversalService;
use Modules\Payment\Services\PaymentAllocationService;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Payment\Services\PaymentDocumentLifecycleService;
use Modules\Payment\Services\PaymentPostingService;
use Modules\Payment\Services\PaymentReceiptService;
use Modules\Tenant\Constants\TenantStatus;
use Tests\Support\FinancePostingFixture;
use Tests\TestCase;

final class PaymentAllocationReversalServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PAYMENT_DATE = '2026-07-11';

    private const PAYMENT_METHOD_CODE = 'TEST-CASH';

    private const PAYMENT_METHOD_NAME = 'Test Cash';

    private const ALLOCATION_METHOD = 'specific_invoice';

    public function test_it_reverses_one_invoice_allocation_and_allows_a_corrected_allocation_with_history(): void
    {
        $tenantId = $this->createTenant();
        FinancePostingFixture::seedCustomerPaymentProfiles($tenantId);
        $customerId = (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => 'CUS-ALLOC-REVERSAL',
            'code' => 'CUS-ALLOC-REVERSAL',
            'name' => 'Allocation Reversal Customer',
            'customer_type' => 'company',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $postingPlan = app(InvoicePostingPlanFactory::class)->outbound(
            FinancePostingProfileCode::SalesInvoice,
            self::PAYMENT_DATE,
            FinanceAccountRoleCode::Revenue,
            '1000.000000',
            description: 'Deposit allocation reversal invoice',
        );
        $invoice = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $postingPlan) {
            $invoice = app(InvoiceCreationService::class)->create(new CreateInvoiceData(
                tenantId: $tenantId,
                invoiceType: InvoiceType::Manual,
                direction: InvoiceDirection::Outbound,
                invoiceDate: self::PAYMENT_DATE,
                invoiceNumber: 'INV-ALLOC-REVERSAL',
                partyType: 'customer',
                partyId: $customerId,
                lines: [new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Deposit allocation reversal invoice',
                    quantity: '1.000000',
                    unitPrice: '1000.000000',
                )],
                postingPlan: $postingPlan,
            ));
            $statuses = app(InvoiceStatusService::class);
            $invoice = $statuses->transition($invoice, InvoiceStatus::Approved);

            return $statuses->transition($invoice, InvoiceStatus::Posted);
        });

        $paymentMethodId = (int) DB::table('payment_methods')->insertGetId([
            'tenant_id' => $tenantId,
            'scope_key' => 'tenant:'.$tenantId,
            'code' => self::PAYMENT_METHOD_CODE,
            'name' => self::PAYMENT_METHOD_NAME,
            'method_type' => PaymentMethodType::Cash->value,
            'direction_allowed' => PaymentMethodDirection::Both->value,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payment = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $paymentMethodId): Payment {
            $payment = app(PaymentCreationService::class)->create(new CreatePaymentData(
                tenantId: $tenantId,
                paymentType: PaymentType::Advance,
                direction: PaymentDirection::Inbound,
                paymentDate: self::PAYMENT_DATE,
                partyType: 'customer',
                partyId: $customerId,
                lines: [new PaymentLineData(
                    amount: '400.000000',
                    paymentMethodId: $paymentMethodId,
                )],
            ));
            $lifecycle = app(PaymentDocumentLifecycleService::class);
            $payment = $lifecycle->submit($payment, (int) $payment->row_version);
            $payment = $lifecycle->approve($payment, (int) $payment->row_version);

            return app(PaymentPostingService::class)->post($payment, (int) $payment->row_version);
        });

        $payment = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '400.000000',
                    allocationDate: self::PAYMENT_DATE,
                    allocationMethod: self::ALLOCATION_METHOD,
                )],
                (int) $payment->row_version,
            ),
        );
        $allocation = $this->withTenantExecutionContext(
            $tenantId,
            fn (): PaymentAllocation => PaymentAllocation::query()
                ->where('payment_id', $payment->getKey())
                ->where('invoice_id', $invoice->getKey())
                ->where('status', AllocationStatus::Active->value)
                ->sole(),
        );

        $reversed = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationReversalService::class)->reverse(
                $payment,
                (int) $allocation->getKey(),
                (int) $payment->row_version,
                (int) $allocation->row_version,
                self::PAYMENT_DATE,
                'Deposit application corrected',
            ),
        );

        $this->assertSame('0.000000', (string) $reversed->allocated_amount);
        $this->assertSame('400.000000', (string) $reversed->unapplied_amount);
        $this->assertSame('1000.000000', $this->invoiceBalance($tenantId, $invoice));

        $corrected = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationService::class)->allocate(
                $reversed,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '250.000000',
                    allocationDate: self::PAYMENT_DATE,
                    allocationMethod: self::ALLOCATION_METHOD,
                )],
                (int) $reversed->row_version,
            ),
        );

        $this->assertSame('250.000000', (string) $corrected->allocated_amount);
        $this->assertSame('150.000000', (string) $corrected->unapplied_amount);
        $this->assertSame('750.000000', $this->invoiceBalance($tenantId, $invoice));
        $allocations = $this->withTenantExecutionContext(
            $tenantId,
            fn () => PaymentAllocation::query()
                ->where('payment_id', $payment->getKey())
                ->where('invoice_id', $invoice->getKey())
                ->orderBy('id')
                ->get(),
        );
        $this->assertCount(2, $allocations);
        $this->assertSame(AllocationStatus::Reversed, $allocations[0]->status);
        $this->assertNull($allocations[0]->active_identity_slot);
        $this->assertSame(AllocationStatus::Active, $allocations[1]->status);
        $this->assertSame(PaymentAllocation::ACTIVE_IDENTITY_SLOT, $allocations[1]->active_identity_slot);
    }

    public function test_incremental_top_up_allocation_on_existing_active_allocation(): void
    {
        $tenantId = $this->createTenant();
        FinancePostingFixture::seedCustomerPaymentProfiles($tenantId);
        $customerId = (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => 'CUS-TOPUP-'.Str::upper(Str::random(4)),
            'code' => 'CUS-TOPUP-'.Str::upper(Str::random(4)),
            'name' => 'Top Up Customer',
            'customer_type' => 'company',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $postingPlan = app(InvoicePostingPlanFactory::class)->outbound(
            FinancePostingProfileCode::SalesInvoice,
            self::PAYMENT_DATE,
            FinanceAccountRoleCode::Revenue,
            '1000.000000',
            description: 'Top up allocation invoice',
        );
        $invoice = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $postingPlan) {
            $invoice = app(InvoiceCreationService::class)->create(new CreateInvoiceData(
                tenantId: $tenantId,
                invoiceType: InvoiceType::Manual,
                direction: InvoiceDirection::Outbound,
                invoiceDate: self::PAYMENT_DATE,
                invoiceNumber: 'INV-TOPUP-'.Str::upper(Str::random(4)),
                partyType: 'customer',
                partyId: $customerId,
                lines: [new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Top up invoice line',
                    quantity: '1.000000',
                    unitPrice: '1000.000000',
                )],
                postingPlan: $postingPlan,
            ));
            $statuses = app(InvoiceStatusService::class);
            $invoice = $statuses->transition($invoice, InvoiceStatus::Approved);

            return $statuses->transition($invoice, InvoiceStatus::Posted);
        });

        $paymentMethodId = (int) DB::table('payment_methods')->insertGetId([
            'tenant_id' => $tenantId,
            'scope_key' => 'tenant:'.$tenantId,
            'code' => 'METH-TOPUP-'.Str::upper(Str::random(4)),
            'name' => 'Cash Topup',
            'method_type' => PaymentMethodType::Cash->value,
            'direction_allowed' => PaymentMethodDirection::Both->value,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payment = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $paymentMethodId): Payment {
            $payment = app(PaymentCreationService::class)->create(new CreatePaymentData(
                tenantId: $tenantId,
                paymentType: PaymentType::CustomerReceipt,
                direction: PaymentDirection::Inbound,
                paymentDate: self::PAYMENT_DATE,
                partyType: 'customer',
                partyId: $customerId,
                lines: [new PaymentLineData(
                    amount: '500.000000',
                    paymentMethodId: $paymentMethodId,
                )],
            ));
            $lifecycle = app(PaymentDocumentLifecycleService::class);
            $payment = $lifecycle->submit($payment, (int) $payment->row_version);
            $payment = $lifecycle->approve($payment, (int) $payment->row_version);

            return app(PaymentPostingService::class)->post($payment, (int) $payment->row_version);
        });

        // 1. Initial allocation of 200
        $settlementDate = '2026-07-12';
        $payment = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '200.000000',
                    allocationDate: $settlementDate,
                    allocationMethod: self::ALLOCATION_METHOD,
                    metadata: ['agreement_reference' => 'RENTAL-001'],
                )],
                (int) $payment->row_version,
            ),
        );

        $this->assertEqualsWithDelta(200.0, (float) $payment->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(300.0, (float) $payment->unapplied_amount, 0.01);
        $this->assertEqualsWithDelta(800.0, (float) $this->invoiceBalance($tenantId, $invoice), 0.01);

        try {
            $this->withTenantExecutionContext($tenantId, fn () => app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '150.000000',
                    allocationDate: self::PAYMENT_DATE,
                    allocationMethod: self::ALLOCATION_METHOD,
                )],
                (int) $payment->row_version,
            ));
            $this->fail('A top-up before the current allocation date must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('A top-up date cannot be before the current allocation date.', $exception->getMessage());
        }
        $this->assertSame('800.000000', (string) $this->invoiceBalance($tenantId, $invoice));

        // 2. Incremental top-up allocation of 150 on the same invoice!
        $payment = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '150.000000',
                    allocationDate: $settlementDate,
                    allocationMethod: self::ALLOCATION_METHOD,
                    metadata: ['agreement_reference' => null],
                )],
                (int) $payment->row_version,
            ),
        );

        $this->assertEqualsWithDelta(350.0, (float) $payment->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(150.0, (float) $payment->unapplied_amount, 0.01);
        $this->assertEqualsWithDelta(650.0, (float) $this->invoiceBalance($tenantId, $invoice), 0.01);

        // Verify there is still only 1 active allocation with accumulated 350
        $activeAllocations = $this->withTenantExecutionContext(
            $tenantId,
            fn () => PaymentAllocation::query()
                ->where('payment_id', $payment->getKey())
                ->where('invoice_id', $invoice->getKey())
                ->where('status', AllocationStatus::Active->value)
                ->get(),
        );
        $this->assertCount(1, $activeAllocations);
        $this->assertSame('RENTAL-001', $activeAllocations[0]->metadata['agreement_reference']);
        $this->assertEqualsWithDelta(350.0, (float) $activeAllocations[0]->allocated_amount, 0.01);

        // 3. Second incremental top-up allocation of 150
        $payment = $this->withTenantExecutionContext(
            $tenantId,
            fn (): Payment => app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '150.000000',
                    allocationDate: $settlementDate,
                    allocationMethod: self::ALLOCATION_METHOD,
                )],
                (int) $payment->row_version,
            ),
        );

        $this->assertEqualsWithDelta(500.0, (float) $payment->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $payment->unapplied_amount, 0.01);
        $this->assertEqualsWithDelta(500.0, (float) $this->invoiceBalance($tenantId, $invoice), 0.01);
        $receipt = $this->withTenantExecutionContext($tenantId, fn () => app(PaymentReceiptService::class)->getReceiptData($payment));
        $this->assertCount(1, $receipt['allocations']);
        $this->assertSame('500.000000', $receipt['allocations'][0]['allocated_amount']);
        $this->assertSame($settlementDate, $receipt['allocations'][0]['allocation_date']);
        $this->assertSame('RENTAL-001', $receipt['allocations'][0]['agreement_reference']);

        // 4. Reverse the allocation with top-ups and verify complete Finance GL reversal!
        $reversalPayment = $this->withTenantExecutionContext($tenantId, function () use ($payment, $invoice, $settlementDate): Payment {
            $allocationToReverse = PaymentAllocation::query()
                ->where('payment_id', $payment->getKey())
                ->where('invoice_id', $invoice->getKey())
                ->where('status', AllocationStatus::Active->value)
                ->firstOrFail();

            return app(PaymentAllocationReversalService::class)->reverse(
                $payment,
                (int) $allocationToReverse->getKey(),
                (int) $payment->row_version,
                (int) $allocationToReverse->row_version,
                $settlementDate,
                'Reversing full allocation including all topups',
            );
        });

        $this->assertEqualsWithDelta(0.0, (float) $reversalPayment->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(500.0, (float) $reversalPayment->unapplied_amount, 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $this->invoiceBalance($tenantId, $invoice), 0.01);
        $receipt = $this->withTenantExecutionContext($tenantId, fn () => app(PaymentReceiptService::class)->getReceiptData($reversalPayment));
        $this->assertSame([], $receipt['allocations']);
        $this->assertSame('500.000000', $receipt['unapplied_amount']);

        $allAllocations = $this->withTenantExecutionContext($tenantId, fn () => PaymentAllocation::query()
            ->where('payment_id', $payment->getKey())
            ->where('invoice_id', $invoice->getKey())
            ->orderBy('id')
            ->get());
        $this->assertCount(3, $allAllocations);
        foreach ($allAllocations as $alloc) {
            $this->assertSame(AllocationStatus::Reversed, $alloc->status instanceof AllocationStatus ? $alloc->status : AllocationStatus::from((string) $alloc->status));
            $this->assertNull($alloc->active_identity_slot);
            $this->assertNotEmpty($alloc->metadata['reversal'] ?? []);
        }
        $this->assertSame((int) $allAllocations[0]->getKey(), $allAllocations[1]->metadata['supersedes_allocation_id'] ?? null);
        $this->assertSame((int) $allAllocations[1]->getKey(), $allAllocations[2]->metadata['supersedes_allocation_id'] ?? null);
    }

    public function test_it_rejects_allocation_reversal_before_payment_date(): void
    {
        $tenantId = $this->createTenant();
        FinancePostingFixture::seedCustomerPaymentProfiles($tenantId);
        $customerId = (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => 'CUS-ALLOC-REV-EARLY',
            'code' => 'CUS-ALLOC-REV-EARLY',
            'name' => 'Allocation Early Customer',
            'customer_type' => 'company',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $postingPlan = app(InvoicePostingPlanFactory::class)->outbound(
            FinancePostingProfileCode::SalesInvoice,
            self::PAYMENT_DATE,
            FinanceAccountRoleCode::Revenue,
            '500.000000',
            description: 'Early allocation reversal invoice',
        );
        $invoice = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $postingPlan) {
            $invoice = app(InvoiceCreationService::class)->create(new CreateInvoiceData(
                tenantId: $tenantId,
                invoiceType: InvoiceType::Manual,
                direction: InvoiceDirection::Outbound,
                invoiceDate: self::PAYMENT_DATE,
                invoiceNumber: 'INV-ALLOC-EARLY',
                partyType: 'customer',
                partyId: $customerId,
                lines: [new InvoiceLineData(
                    lineNumber: 1,
                    description: 'Early allocation reversal invoice',
                    quantity: '1.000000',
                    unitPrice: '500.000000',
                )],
                postingPlan: $postingPlan,
            ));
            $statuses = app(InvoiceStatusService::class);
            $invoice = $statuses->transition($invoice, InvoiceStatus::Approved);

            return $statuses->transition($invoice, InvoiceStatus::Posted);
        });

        $paymentMethodId = (int) DB::table('payment_methods')->insertGetId([
            'tenant_id' => $tenantId,
            'scope_key' => 'tenant:'.$tenantId,
            'code' => self::PAYMENT_METHOD_CODE.'-EARLY',
            'name' => self::PAYMENT_METHOD_NAME,
            'method_type' => PaymentMethodType::Cash->value,
            'direction_allowed' => PaymentMethodDirection::Both->value,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payment = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $customerId, $paymentMethodId, $invoice): Payment {
            $payment = app(PaymentCreationService::class)->create(new CreatePaymentData(
                tenantId: $tenantId,
                organizationUnitId: null,
                paymentType: PaymentType::CustomerReceipt,
                direction: PaymentDirection::Inbound,
                paymentDate: '2026-07-15',
                partyType: 'customer',
                partyId: $customerId,
                lines: [
                    new PaymentLineData(
                        paymentMethodId: $paymentMethodId,
                        amount: '500.000000',
                    ),
                ],
            ));
            $lifecycle = app(PaymentDocumentLifecycleService::class);
            $payment = $lifecycle->submit($payment, (int) $payment->row_version);
            $payment = $lifecycle->approve($payment, (int) $payment->row_version);
            $payment = app(PaymentPostingService::class)->post($payment, (int) $payment->row_version);

            return app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(
                    invoiceId: (int) $invoice->getKey(),
                    allocatedAmount: '500.000000',
                    allocationDate: '2026-07-15',
                    allocationMethod: self::ALLOCATION_METHOD,
                )],
                (int) $payment->row_version,
            );
        });

        $allocation = $this->withTenantExecutionContext($tenantId, fn () => $payment->allocations()->firstOrFail());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Payment allocation reversal date cannot be before the payment date.');

        $this->withTenantExecutionContext($tenantId, function () use ($payment, $allocation): void {
            app(PaymentAllocationReversalService::class)->reverse(
                $payment,
                $allocation->getKey(),
                (int) $payment->row_version,
                (int) $allocation->row_version,
                '2026-07-10',
                'Reverse before payment date',
            );
        });
    }

    private function invoiceBalance(int $tenantId, object $invoice): string
    {
        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): string => (string) $invoice->refresh()->balance_due,
        );
    }

    private function createTenant(): int
    {
        $suffix = Str::upper(Str::random(5));

        return (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-PAR-'.$suffix,
            'name' => 'Payment Allocation Reversal '.$suffix,
            'slug' => 'payment-allocation-reversal-'.Str::lower($suffix),
            'status' => TenantStatus::ACTIVE,
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
