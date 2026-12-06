<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Modules\Core\Services\DecimalMath;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Services\InvoiceFinancialPresentation;
use Modules\Invoice\Services\InvoiceSourceService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Services\PaymentSourceService;
use Modules\Tenant\Services\TenantEntitlementService;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;

final class AgreementFinancialSummaryService
{
    public function __construct(
        private readonly AgreementService $agreements,
        private readonly RentalAuthorization $authorization,
        private readonly DecimalMath $math,
        private readonly InvoiceSourceService $invoiceSources,
        private readonly PaymentSourceService $paymentSources,
        private readonly RentalPaymentService $rentalPaymentService,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly UserAccessResolver $access,
        private readonly InvoiceStatusService $invoiceStatuses,
        private readonly InvoiceFinancialPresentation $financialPresentation,
        private readonly RentalCalendar $calendar,
        private readonly RentalDocumentSettlement $settlement,
        private readonly TenantEntitlementService $entitlements,
    ) {}

    public function generate(AgreementKind $kind, AgreementContext $context, int $agreementId): array
    {
        $this->authorization->assert($context, $kind, false);
        $agreement = $this->agreements->find($kind, $context, $agreementId);
        $today = $this->calendar->today($context)->toDateString();

        $isCustomer = $kind === AgreementKind::Customer;
        $permits = fn (string $permission): bool => $this->access->can($context->actorId, $context->tenantId, $permission);
        $paymentsEnabled = $this->entitlements->featureEnabled($context->tenantId, TenantFeature::PAYMENT);
        $canViewPayments = $paymentsEnabled && $permits(PaymentPermission::PAYMENTS_VIEW);
        $canPostPayments = $paymentsEnabled && $permits(PaymentPermission::PAYMENTS_SUBMIT)
            && $permits(PaymentPermission::PAYMENTS_APPROVE) && $permits(PaymentPermission::PAYMENTS_POST);
        $canSelectMethod = $permits(PaymentPermission::METHODS_VIEW);

        // 1. Base Charges
        $baseClass = $isCustomer ? CustomerBaseCharge::class : OwnerBaseCharge::class;
        $baseCharges = $baseClass::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->orderByDesc('id')
            ->get();
        $totalBaseCharges = $this->math->sum($baseCharges->whereNull('voided_at')->pluck('amount')->all());
        $baseSourceType = BaseChargeSource::forKind($kind)->value;
        $baseDocMap = $this->invoiceSources->documents($context->tenantId, $context->organizationUnitId, $baseSourceType, $baseCharges->pluck('id')->all());

        // 2. Usage Charges
        $usageClass = $isCustomer ? CustomerUsageCharge::class : OwnerUsageCharge::class;
        $usageCharges = $usageClass::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->orderByDesc('id')
            ->get();
        $totalUsageCharges = $this->math->sum($usageCharges->whereNull('voided_at')->pluck('amount')->all());
        $usageSourceType = UsageChargeSource::forKind($kind)->value;
        $usageDocMap = $this->invoiceSources->documents($context->tenantId, $context->organizationUnitId, $usageSourceType, $usageCharges->pluck('id')->all());

        // 3. Expense Allocations (Customer Recoveries or Owner Deductions)
        $allocationsQuery = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->withWhereHas('expense', fn ($expense) => $expense
                ->where('organization_unit_id', $context->organizationUnitId)
                ->with('currency'));
        if ($isCustomer) {
            $allocationsQuery->where('target_customer_agreement_id', $agreement->id)
                ->where('allocation_type', RentalExpenseAllocationType::CustomerRecovery->value);
        } else {
            $allocationsQuery->where('target_owner_agreement_id', $agreement->id)
                ->where('allocation_type', RentalExpenseAllocationType::OwnerDeduction->value);
        }
        $allocations = $allocationsQuery->orderByDesc('id')->get();
        $totalAllocations = $this->math->sum($allocations
            ->where('status', RentalExpenseAllocationStatus::Confirmed)
            ->where('expense.currency_id', $agreement->currency_id)
            ->pluck('total_amount')->all());

        // 4. Linked Financial Invoices, Credit Notes, and Debit Notes
        $invoices = $this->rentalInvoices->forAgreement($context, $agreement)
            ->with(['balance', 'currency', 'documentSnapshot'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->get();
        $invoices->filter(fn ($invoice) => $invoice->documentSnapshot === null
            && $invoice->direction === InvoiceDirection::Outbound
            && ! in_array($invoice->invoice_type, [InvoiceType::Credit, InvoiceType::Debit], true))
            ->loadMissing('lines');

        $totalInvoiced = '0.000000';
        $totalCreditNotes = '0.000000';
        $totalDebitNotes = '0.000000';
        $totalPaid = '0.000000';
        $totalCreditAllocated = '0.000000';
        $totalRemainingBalance = '0.000000';
        $totalOverpayments = '0.000000';
        $totalUnallocatedCredit = '0.000000';
        $totalUnpostedCharges = '0.000000';
        $totalUnpostedCredits = '0.000000';
        $postedStatuses = $this->invoiceStatuses->settlementStatuses();

        $documents = [];
        foreach ($invoices as $inv) {
            $type = $inv->invoice_type;
            $grand = (string) $inv->grand_total;
            $paid = (string) ($inv->balance?->paid_amount ?? $inv->paid_total ?? '0.000000');
            $credit = (string) ($inv->balance?->credit_allocated_amount ?? $inv->credit_total ?? '0.000000');
            $rem = $this->settlement->remaining($inv);
            $status = $inv->status;
            $isPosted = in_array($status->value, $postedStatuses, true);
            $isUnposted = in_array($status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);

            if ($inv->currency_id === $agreement->currency_id && $isUnposted) {
                if ($type === InvoiceType::Credit) {
                    $totalUnpostedCredits = $this->math->add($totalUnpostedCredits, $grand);
                } else {
                    $totalUnpostedCharges = $this->math->add($totalUnpostedCharges, $grand);
                }
            }
            if ($inv->currency_id === $agreement->currency_id && $isPosted) {
                if ($type === InvoiceType::Credit) {
                    $totalCreditNotes = $this->math->add($totalCreditNotes, $grand);
                    $totalUnallocatedCredit = $this->math->add($totalUnallocatedCredit, $rem);
                } else {
                    if ($type === InvoiceType::Debit) {
                        $totalDebitNotes = $this->math->add($totalDebitNotes, $grand);
                    }
                    $totalInvoiced = $this->math->add($totalInvoiced, $grand);
                    $totalPaid = $this->math->add($totalPaid, $paid);
                    $totalCreditAllocated = $this->math->add($totalCreditAllocated, $credit);
                    if ($this->math->isNegative($rem)) {
                        $totalOverpayments = $this->math->sub($totalOverpayments, $rem);
                    } else {
                        $totalRemainingBalance = $this->math->add($totalRemainingBalance, $rem);
                    }
                }
            }

            $docKind = $this->financialPresentation->rentalDocumentKind($inv);

            $documents[$inv->id] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'invoice_date' => $inv->invoice_date->toDateString(),
                'due_date' => $inv->due_date?->toDateString(),
                'invoice_type' => $type->value,
                'document_kind' => $docKind->value,
                'document_title' => $docKind->title(),
                'status' => $status->value,
                'balance_status' => $this->settlement->status($inv, $today)->value,
                'can_settle' => $this->settlement->isOpenCharge($inv),
                'grand_total' => $grand,
                'paid_total' => $paid,
                'credit_total' => $credit,
                'balance_due' => $rem,
                'currency_id' => $inv->currency_id,
                'currency_code' => $inv->currency_code_snapshot ?? $inv->currency?->code,
                'exchange_rate' => (string) $inv->exchange_rate,
                'notes' => $inv->notes,
            ];
        }

        // 5. Deposit Summary (for customer agreements)
        $depositSummary = null;
        if ($isCustomer && $canViewPayments) {
            $paymentDocs = $this->paymentSources->documents($context->tenantId, $context->organizationUnitId, PaymentSourceType::RentalAgreementDeposit, $agreement->id)
                ->where('currency_id', $agreement->currency_id)
                ->values();
            $postedReceipts = $paymentDocs->where('posting_status', PaymentPostingStatus::Posted);
            $netDeposit = $this->paymentSources->netReceipts($postedReceipts);
            $requiredDeposit = $agreement->terms['deposit_requirement'] ?? null;
            $depositSummary = [
                'requirement' => $requiredDeposit,
                'net_receipts' => $netDeposit,
                'remaining' => $requiredDeposit !== null ? $this->math->sub((string) $requiredDeposit, $netDeposit) : null,
                'pending_receipts' => $this->math->sub($this->paymentSources->netReceipts($paymentDocs), $netDeposit),
                'receipts_count' => $postedReceipts->count(),
                'payments' => $paymentDocs->map(fn ($p) => [
                    'id' => $p->id,
                    'row_version' => (int) $p->row_version,
                    'posting_status' => $p->posting_status->value,
                    'document_status' => $p->document_status->value,
                    'payment_number' => $p->payment_number,
                    'unapplied_amount' => (string) ($p->unapplied_amount ?? $p->unappliedBalance?->unapplied_amount ?? '0.000000'),
                    'total_amount' => (string) $p->total_amount,
                ])->all(),
            ];
        }

        // 6. Payments & Disbursements
        $payments = $canViewPayments ? $this->rentalPaymentService->listAgreementPayments($context, $agreement->id, $kind) : [];

        $totalUnappliedAdvance = '0.000000';
        foreach ($payments as $p) {
            $pPostingStatus = (string) ($p['posting_status'] ?? '');
            $pType = (string) ($p['payment_type'] ?? '');
            if ($pType !== PaymentType::Refund->value
                && $pPostingStatus === PaymentPostingStatus::Posted->value
                && ($p['currency_id'] ?? null) === $agreement->currency_id
                && in_array($p['source_type'], $isCustomer ? [
                    PaymentSourceType::RentalCustomerPayment->value,
                    PaymentSourceType::RentalAgreementAdvance->value,
                ] : [PaymentSourceType::RentalOwnerPayment->value], true)
                && ! empty($p['unapplied_amount'])
                && (int) ($p['source_id'] ?? 0) === $agreement->id
            ) {
                $totalUnappliedAdvance = $this->math->add($totalUnappliedAdvance, (string) $p['unapplied_amount']);
            }
        }

        $partyUnappliedAdvance = $canViewPayments ? $this->math->sum(Payment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('party_type', $isCustomer ? 'customer' : 'supplier')
            ->where('party_id', $agreement->party->getKey())
            ->where('currency_id', $agreement->currency_id)
            ->where('direction', $isCustomer ? 'inbound' : 'outbound')
            ->where('payment_type', '!=', PaymentType::Refund)
            ->where(fn ($query) => $query->whereNull('source_type')->orWhere('source_type', '!=', PaymentSourceType::RentalAgreementDeposit))
            ->where('posting_status', PaymentPostingStatus::Posted)
            ->where('unapplied_amount', '>', 0)
            ->pluck('unapplied_amount')->all()) : null;

        $netAccountBalance = $this->math->sub(
            $totalRemainingBalance,
            $this->math->sum([$totalUnallocatedCredit, $totalOverpayments, $totalUnappliedAdvance]),
        );

        return [
            'payment_capabilities' => [
                'record' => $canPostPayments && $canSelectMethod && $permits(PaymentPermission::PAYMENTS_CREATE),
                'allocate' => $paymentsEnabled && $permits(PaymentPermission::PAYMENTS_ALLOCATE),
                'post_deposit' => $canPostPayments,
                'refund' => $canPostPayments && $canSelectMethod && $permits(PaymentPermission::PAYMENTS_REFUND),
                'reverse' => $paymentsEnabled && $permits(PaymentPermission::PAYMENTS_REVERSE),
                'view' => $canViewPayments,
            ],
            'can_apply_credit' => $permits(InvoicePermission::APPROVE) && $permits(InvoicePermission::POST),
            'agreement' => [
                'id' => $agreement->id,
                'reference' => $agreement->reference,
                'kind' => $kind->value,
                'status' => $agreement->status->value,
                'currency' => [
                    'id' => $agreement->currency_id,
                    'code' => $agreement->currency_code_snapshot,
                ],
                'party' => [
                    'id' => $agreement->party->getKey(),
                    'name' => $agreement->party_name_snapshot,
                    'code' => $agreement->party_code_snapshot,
                ],
            ],
            'summary' => [
                'total_base_charges' => $totalBaseCharges,
                'total_usage_charges' => $totalUsageCharges,
                'total_allocations' => $totalAllocations,
                'total_invoiced' => $totalInvoiced,
                'total_credit_notes' => $totalCreditNotes,
                'total_debit_notes' => $totalDebitNotes,
                'total_paid' => $totalPaid,
                'total_credit_allocated' => $totalCreditAllocated,
                'total_remaining_balance' => $totalRemainingBalance,
                'total_overpayments' => $totalOverpayments,
                'total_unallocated_credit' => $totalUnallocatedCredit,
                'total_unposted_charges' => $totalUnpostedCharges,
                'total_unposted_credits' => $totalUnpostedCredits,
                'total_unapplied_advance' => $totalUnappliedAdvance,
                'party_unapplied_advance' => $partyUnappliedAdvance,
                'net_account_balance' => $netAccountBalance,
            ],
            'base_charges' => $baseCharges->map(fn (RentalCharge $c) => [
                'id' => $c->id,
                'from' => $c->period_from,
                'until' => $c->period_until,
                'amount' => (string) $c->amount,
                'voided_at' => $c->voided_at,
                'invoices' => $baseDocMap[$c->id] ?? [],
            ]),
            'usage_charges' => $usageCharges->map(fn (RentalCharge $c) => [
                'id' => $c->id,
                'component' => $c->component,
                'from' => $c->period_from,
                'until' => $c->period_until,
                'amount' => (string) $c->amount,
                'voided_at' => $c->voided_at,
                'invoices' => $usageDocMap[$c->id] ?? [],
            ]),
            'allocations' => $allocations->map(fn (RentalExpenseAllocation $a) => [
                'id' => $a->id,
                'row_version' => $a->row_version,
                'sequence' => $a->sequence,
                'allocation_type' => $a->allocation_type->value,
                'allocation_type_label' => $a->allocation_type->label(),
                'net_amount' => (string) $a->net_amount,
                'total_amount' => (string) $a->total_amount,
                'status' => $a->status->value,
                'expense' => [
                    'id' => $a->expense->id,
                    'expense_number' => $a->expense->expense_number,
                    'expense_type' => $a->expense->expense_type->label(),
                    'expense_date' => $a->expense->expense_date->toDateString(),
                    'currency_code' => $a->expense->currency_code_snapshot ?? $a->expense->currency?->code,
                ],
                'invoice' => isset($documents[$a->invoice_id])
                    ? array_intersect_key($documents[$a->invoice_id], array_flip(['id', 'invoice_number', 'status', 'balance_status']))
                    : null,
            ]),
            'documents' => array_values($documents),
            'deposit' => $depositSummary,
            'payments' => $payments,
        ];
    }
}
