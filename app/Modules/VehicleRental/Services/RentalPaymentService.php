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

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Customer\Models\Customer;
use Modules\Idempotency\Enums\IdempotencyStatus;
use Modules\Idempotency\Services\IdempotencyService;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\Constants\PaymentIdempotency;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\DTOs\PaymentRefundData;
use Modules\Payment\DTOs\PaymentReversalData;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Payment\Models\PaymentRefund;
use Modules\Payment\Services\PaymentAllocationService;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Payment\Services\PaymentDocumentLifecycleService;
use Modules\Payment\Services\PaymentPostingService;
use Modules\Payment\Services\PaymentRefundWorkflowService;
use Modules\Payment\Services\PaymentReversalService;
use Modules\Supplier\Models\Supplier;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Models\Agreement;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalPaymentService
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly UserAccessResolver $access,
        private readonly PaymentCreationService $payments,
        private readonly PaymentAllocationService $allocationService,
        private readonly PaymentDocumentLifecycleService $documentLifecycleService,
        private readonly PaymentPostingService $postingService,
        private readonly PaymentReversalService $reversalService,
        private readonly InvoiceStatusService $invoiceStatusService,
        private readonly PaymentRefundWorkflowService $refundWorkflowService,
        private readonly RentalBillingDocumentService $billingDocumentService,
        private readonly DecimalMath $math,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly IdempotencyService $idempotency,
        private readonly RentalCalendar $calendar,
    ) {}

    public function recordCustomerReceipt(
        AgreementContext $context,
        int $agreementId,
        int $expectedVersion,
        array $input,
        array $lines,
        array $allocations = [],
    ): Payment {
        return $this->recordAgreementPayment($context, AgreementKind::Customer, $agreementId, $expectedVersion, $input, $lines, $allocations);
    }

    public function recordOwnerDisbursement(
        AgreementContext $context,
        int $agreementId,
        int $expectedVersion,
        array $input,
        array $lines,
        array $allocations = [],
    ): Payment {
        return $this->recordAgreementPayment($context, AgreementKind::Owner, $agreementId, $expectedVersion, $input, $lines, $allocations);
    }

    private function recordAgreementPayment(
        AgreementContext $context,
        AgreementKind $kind,
        int $agreementId,
        int $expectedVersion,
        array $input,
        array $lines,
        array $allocations,
    ): Payment {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_CREATE);
        $allocations = $this->orderedAllocations($allocations);

        return $this->recordOnce($context, $kind, 'agreement', $agreementId, $input, $lines, $allocations, function () use ($context, $kind, $agreementId, $expectedVersion, $input, $lines, $allocations): Payment {
            $agreement = $this->agreementQuery($context, $kind)->lockForUpdate()->findOrFail($agreementId);
            if ($agreement->row_version !== $expectedVersion) {
                throw new ConflictHttpException('The agreement has been modified. Please reload before recording payment.');
            }
            $this->assertAgreementAcceptsPayment($agreement, $allocations);
            $this->assertDateNotFuture($context, $input['payment_date'], 'payment_date');
            if (isset($input['currency_id']) && (int) $input['currency_id'] !== $agreement->currency_id) {
                throw ValidationException::withMessages(['currency_id' => ['The payment currency must match the agreement currency.']]);
            }

            $this->assertPaymentTotal($lines, $allocations);
            $customer = $kind === AgreementKind::Customer;
            $partyId = $customer ? (int) $agreement->customer_id : (int) $agreement->supplier_id;
            $paymentType = $customer ? ($allocations === [] ? PaymentType::Advance : PaymentType::CustomerReceipt) : PaymentType::SupplierPayment;
            $sourceType = $customer
                ? ($allocations === [] ? PaymentSourceType::RentalAgreementAdvance : PaymentSourceType::RentalCustomerPayment)
                : PaymentSourceType::RentalOwnerPayment;

            $allocationData = [];
            foreach ($allocations as $allocation) {
                $invoice = $this->rentalInvoices->forAgreement($context, $agreement)->lockForUpdate()->find($allocation['invoice_id']);
                if ($invoice === null) {
                    throw ValidationException::withMessages(['allocations' => ['Select a document for this rental agreement and party.']]);
                }
                $invoice = $this->prepareInvoiceForPayment($invoice, $context, $agreement->currency_id);
                $this->assertOpenAmount($invoice, $allocation['amount']);
                $allocationData[] = new PaymentAllocationData(
                    invoiceId: $invoice->id,
                    allocatedAmount: $allocation['amount'],
                    allocationDate: $input['payment_date'],
                    metadata: [
                        'source' => $customer ? 'rental_agreement_payment' : 'rental_owner_disbursement',
                        'agreement_reference' => $agreement->reference,
                    ],
                );
            }

            return $this->createPostedPayment($context, new CreatePaymentData(
                tenantId: $context->tenantId,
                paymentType: $paymentType,
                direction: $customer ? PaymentDirection::Inbound : PaymentDirection::Outbound,
                paymentDate: $input['payment_date'],
                organizationUnitId: $context->organizationUnitId,
                partyType: $customer ? InvoicePartyType::Customer->value : InvoicePartyType::Supplier->value,
                partyId: $partyId,
                sourceType: $sourceType->value,
                sourceId: $agreement->id,
                currencyId: $agreement->currency_id,
                exchangeRate: (string) ($input['exchange_rate'] ?? '1.000000'),
                referenceNumber: $input['reference_number'] ?? null,
                notes: $input['notes'] ?? null,
                createdBy: $context->actorId,
                lines: $lines,
                metadata: [
                    'agreement_reference' => $agreement->reference,
                    'agreement_id' => $agreement->id,
                    $customer ? 'customer_id' : 'supplier_id' => $partyId,
                ],
                idempotencyKey: $input['idempotency_key'] ?? null,
            ), $allocationData);
        });
    }

    public function allocateUnappliedFunds(
        AgreementContext $context,
        AgreementKind|int $kindOrAgreementId,
        int $agreementIdOrPaymentId,
        int|array $paymentIdOrAllocations,
        array|string $allocationsOrAllocationDate = [],
        ?string $allocationDate = null,
        ?int $expectedVersion = null,
    ): Payment {
        if ($kindOrAgreementId instanceof AgreementKind) {
            $kind = $kindOrAgreementId;
            $agreementId = $agreementIdOrPaymentId;
            $paymentId = (int) $paymentIdOrAllocations;
            $allocations = (array) $allocationsOrAllocationDate;
            $effectiveDate = ! empty($allocationDate) ? $allocationDate : $this->calendar->today($context)->toDateString();
        } else {
            $kind = AgreementKind::Customer;
            $agreementId = (int) $kindOrAgreementId;
            $paymentId = (int) $agreementIdOrPaymentId;
            $allocations = (array) $paymentIdOrAllocations;
            $effectiveDate = ! empty($allocationsOrAllocationDate) && is_string($allocationsOrAllocationDate) ? $allocationsOrAllocationDate : $this->calendar->today($context)->toDateString();
        }

        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_ALLOCATE);
        $allocations = $this->orderedAllocations($allocations);
        $this->assertDateNotFuture($context, $effectiveDate, 'allocation_date');

        return DB::transaction(function () use ($context, $kind, $agreementId, $paymentId, $allocations, $effectiveDate, $expectedVersion): Payment {
            $agreement = $this->paymentAgreement($context, $kind, $agreementId);
            $payment = $this->lockAgreementPayment($context, $kind, $agreement, $paymentId);
            $this->assertPaymentVersion($payment, $expectedVersion);

            $unapplied = (string) ($payment->unapplied_amount ?? $payment->unappliedBalance?->unapplied_amount ?? '0.000000');
            if ($this->math->compare($unapplied, '0.000000') <= 0) {
                throw ValidationException::withMessages(['payment_id' => ['This payment has no unapplied balance available for allocation.']]);
            }

            $totalRequested = '0.000000';
            $allocationDataList = [];
            foreach ($allocations as $item) {
                $invoice = $this->rentalInvoices->forAgreement($context, $agreement)->lockForUpdate()->find($item['invoice_id']);
                if ($invoice === null) {
                    throw ValidationException::withMessages(['allocations' => ['Select an invoice for this rental agreement.']]);
                }
                $invoice = $this->prepareInvoiceForPayment($invoice, $context, $payment->currency_id);
                $this->assertOpenAmount($invoice, $item['amount']);

                $totalRequested = $this->math->add($totalRequested, $item['amount']);
                $allocationDataList[] = new PaymentAllocationData(
                    invoiceId: $invoice->id,
                    allocatedAmount: $item['amount'],
                    allocationDate: $effectiveDate,
                    metadata: [
                        'source' => 'unapplied_advance_allocation',
                        'agreement_reference' => $agreement->reference,
                    ],
                );
            }

            if ($this->math->compare($totalRequested, $unapplied) > 0) {
                throw ValidationException::withMessages(['amount' => ["Total allocation ({$totalRequested}) exceeds available unapplied balance ({$unapplied})."]]);
            }

            return $this->allocationService->allocate(
                $payment,
                $allocationDataList,
                $expectedVersion ?? (int) $payment->row_version,
                $context->actorId
            );
        });
    }

    public function reversePayment(
        AgreementContext $context,
        AgreementKind|int $kindOrAgreementId,
        int|string $agreementIdOrPaymentId,
        int|string $paymentIdOrReason,
        string $reasonOrReversalDate = '',
        ?string $reversalDate = null,
        ?int $expectedVersion = null,
    ): Payment {
        if ($kindOrAgreementId instanceof AgreementKind) {
            $kind = $kindOrAgreementId;
            $agreementId = (int) $agreementIdOrPaymentId;
            $paymentId = (int) $paymentIdOrReason;
            $reason = (string) $reasonOrReversalDate;
            $effectiveDate = ! empty($reversalDate) ? (string) $reversalDate : $this->calendar->today($context)->toDateString();
        } else {
            $kind = AgreementKind::Customer;
            $agreementId = (int) $kindOrAgreementId;
            $paymentId = (int) $agreementIdOrPaymentId;
            $reason = (string) $paymentIdOrReason;
            $effectiveDate = ! empty($reasonOrReversalDate) ? (string) $reasonOrReversalDate : $this->calendar->today($context)->toDateString();
        }

        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_REVERSE);
        $this->assertDateNotFuture($context, $effectiveDate, 'reversal_date');

        return DB::transaction(function () use ($context, $kind, $agreementId, $paymentId, $reason, $effectiveDate, $expectedVersion): Payment {
            $payment = $this->lockAgreementPayment($context, $kind, $this->paymentAgreement($context, $kind, $agreementId), $paymentId, allowRefund: true);
            $this->assertPaymentVersion($payment, $expectedVersion);

            $this->reversalService->reverse(new PaymentReversalData(
                paymentId: $payment->id,
                expectedVersion: $expectedVersion ?? (int) $payment->row_version,
                reversalDate: $effectiveDate,
                reason: $reason,
                reversedBy: $context->actorId,
            ));

            return $payment->fresh(['allocations', 'unappliedBalance']);
        });
    }

    public function getPartyOpenDocuments(
        AgreementContext $context,
        AgreementKind $kind,
        int $partyId,
        bool $rentalOnly = true,
        bool $settlementOnly = false,
    ): array {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_VIEW);
        if (! $rentalOnly) {
            $this->assertPermission($context, InvoicePermission::VIEW);
        }

        $isCustomer = $kind === AgreementKind::Customer;

        if ($isCustomer) {
            $party = $this->partyQuery($context, $kind)->findOrFail($partyId);
            $agreements = CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('customer_id', $partyId)
                ->get();
            $partyType = 'customer';
            $invoiceDirection = 'outbound';
        } else {
            $party = $this->partyQuery($context, $kind)->findOrFail($partyId);
            $agreements = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('supplier_id', $partyId)
                ->get();
            $partyType = 'supplier';
            $invoiceDirection = 'inbound';
        }

        $query = $rentalOnly
            ? $this->rentalInvoices->forContext($context)
            : Invoice::query()->forTenant($context->tenantId)->where('organization_unit_id', $context->organizationUnitId);

        $statuses = [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid];
        if (! $settlementOnly) {
            $statuses = [...$statuses, InvoiceStatus::Draft, InvoiceStatus::Approved];
        }
        $openInvoices = $query->where('party_type', $partyType)
            ->where('party_id', $partyId)
            ->where('direction', $invoiceDirection)
            ->where('invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('status', $statuses)
            ->whereHas('balance', fn (Builder $q) => $q->where('remaining_amount', '>', 0))
            ->with(['balance', 'currency', 'sources'])
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $rentalContexts = $this->billingDocumentService->bulkLoadRentalContexts($context, $openInvoices);

        $documents = [];
        $openByCurrency = [];
        foreach ($openInvoices as $inv) {
            $ctx = $rentalContexts[$inv->id] ?? null;
            $rem = (string) $inv->balance->remaining_amount;
            $key = $inv->currency_id ?? '';
            $openByCurrency[$key] = $this->math->add($openByCurrency[$key] ?? '0', $rem);

            $documents[] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'invoice_type' => $inv->invoice_type instanceof \BackedEnum ? $inv->invoice_type->value : (string) $inv->invoice_type,
                'direction' => $inv->direction instanceof \BackedEnum ? $inv->direction->value : (string) $inv->direction,
                'status' => $inv->status instanceof \BackedEnum ? $inv->status->value : (string) $inv->status,
                'invoice_date' => $inv->invoice_date?->toDateString(),
                'due_date' => $inv->due_date?->toDateString(),
                'currency_id' => $inv->currency_id,
                'currency_code' => $inv->currency_code_snapshot ?? $inv->currency?->code,
                'exchange_rate' => (string) $inv->exchange_rate,
                'total_amount' => (string) $inv->grand_total,
                'remaining_amount' => $rem,
                'balance_due' => $rem,
                'agreement_reference' => $ctx['agreement']['reference'] ?? null,
                'agreement_id' => $ctx['agreement']['id'] ?? null,
                'vehicle_registration' => $ctx['vehicle']['registration_number'] ?? null,
                'vehicle_name' => $ctx['vehicle']['make_model'] ?? null,
                'driver_name' => $ctx['driver_name'] ?? null,
            ];
        }

        $unappliedByCurrency = Payment::query()
            ->forTenant($context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('party_type', $partyType)
            ->where('party_id', $partyId)
            ->where('direction', $isCustomer ? PaymentDirection::Inbound : PaymentDirection::Outbound)
            ->where('payment_type', '!=', PaymentType::Refund)
            ->where(fn (Builder $q) => $q->whereNull('source_type')->orWhere('source_type', '!=', PaymentSourceType::RentalAgreementDeposit))
            ->where('posting_status', PaymentPostingStatus::Posted)
            ->where('unapplied_amount', '>', 0)
            ->get(['currency_id', 'unapplied_amount'])
            ->groupBy(fn (Payment $payment) => $payment->currency_id ?? '')
            ->map(fn ($payments) => $this->math->sum($payments->pluck('unapplied_amount')))
            ->all();
        $currencyIds = array_unique([...array_keys($openByCurrency), ...array_keys($unappliedByCurrency)]);
        $totals = array_map(static fn ($key) => [
            'currency_id' => $key === '' ? null : (int) $key,
            'total_open_balance' => $openByCurrency[$key] ?? '0.000000',
            'party_unapplied_advance' => $unappliedByCurrency[$key] ?? '0.000000',
        ], $currencyIds);

        return [
            'party' => [
                'id' => $party->id,
                'row_version' => (int) $party->row_version,
                'name' => $party->name ?? $party->display_name ?? '',
                'code' => $party->code ?? $party->customer_number ?? $party->supplier_number ?? '',
                'kind' => $kind->value,
            ],
            'agreements' => $agreements->map(fn ($agr) => [
                'id' => $agr->id,
                'reference' => $agr->reference,
                'row_version' => (int) $agr->row_version,
                'status' => $agr->status instanceof \BackedEnum ? $agr->status->value : (string) $agr->status,
                'starts_on' => $agr->starts_on?->format('Y-m-d'),
                'ends_on' => $agr->ends_on?->format('Y-m-d'),
            ])->values()->all(),
            'summary' => [
                'total_open_balance' => count($totals) > 1 ? null : ($totals[0]['total_open_balance'] ?? '0.000000'),
                'total_documents_count' => count($documents),
                'active_agreements_count' => $agreements->where('status', AgreementStatus::Active)->count(),
                'party_unapplied_advance' => count($totals) > 1 ? null : ($totals[0]['party_unapplied_advance'] ?? '0.000000'),
                'by_currency' => array_values($totals),
            ],
            'documents' => $documents,
        ];
    }

    public function recordMultiAgreementPayment(
        AgreementContext $context,
        AgreementKind $kind,
        int $partyId,
        int $expectedVersion,
        array $input,
        array $lines,
        array $allocations = []
    ): Payment {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_CREATE);
        $allocations = $this->orderedAllocations($allocations);

        return $this->recordOnce($context, $kind, 'party', $partyId, $input, $lines, $allocations, function () use ($context, $kind, $partyId, $expectedVersion, $input, $lines, $allocations): Payment {
            $isCustomer = $kind === AgreementKind::Customer;
            $party = $this->partyQuery($context, $kind)->lockForUpdate()->findOrFail($partyId);

            if ($isCustomer) {
                $partyType = 'customer';
                $paymentType = $allocations === [] ? PaymentType::Advance : PaymentType::CustomerReceipt;
                $direction = PaymentDirection::Inbound;
                $sourceType = $allocations === [] ? PaymentSourceType::RentalAgreementAdvance->value : PaymentSourceType::RentalCustomerPayment->value;
            } else {
                $partyType = 'supplier';
                $paymentType = PaymentType::SupplierPayment;
                $direction = PaymentDirection::Outbound;
                $sourceType = PaymentSourceType::RentalOwnerPayment->value;
            }

            $requestedAgreement = null;
            if (! empty($input['agreement_id'])) {
                $requestedAgreement = $this->agreementQuery($context, $kind)
                    ->where($isCustomer ? 'customer_id' : 'supplier_id', $partyId)
                    ->lockForUpdate()->findOrFail($input['agreement_id']);
            }
            if ($expectedVersion !== (int) ($requestedAgreement?->row_version ?? $party->row_version)) {
                throw new ConflictHttpException('The party or agreement record has been modified. Please reload before recording payment.');
            }
            if ($requestedAgreement !== null) {
                $this->assertAgreementAcceptsPayment($requestedAgreement, $allocations);
            }
            $this->assertDateNotFuture($context, $input['payment_date'], 'payment_date');

            $this->assertPaymentTotal($lines, $allocations);

            $validatedInvoices = [];
            $invoiceCurrencies = [];
            foreach ($allocations as $alloc) {
                $invoice = $this->rentalInvoices->forContext($context)
                    ->where('party_type', $partyType)
                    ->where('party_id', $partyId)
                    ->where('direction', $isCustomer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound)
                    ->lockForUpdate()
                    ->findOrFail($alloc['invoice_id']);
                $invoiceCurrencies[] = $invoice->currency_id;
                $validatedInvoices[] = $invoice;
            }

            if (count(array_unique($invoiceCurrencies, SORT_REGULAR)) > 1) {
                throw ValidationException::withMessages([
                    'allocations' => ['All allocated invoices must have the same currency.'],
                ]);
            }
            if ($requestedAgreement?->status === AgreementStatus::Closed
                && ! $this->rentalInvoices->forAgreement($context, $requestedAgreement)->whereKey(array_column($allocations, 'invoice_id'))->exists()) {
                throw ValidationException::withMessages(['allocations' => ['Select an outstanding document on the closed agreement.']]);
            }

            $invoices = new Collection($validatedInvoices);
            $documents = $this->billingDocumentService->bulkLoadRentalContexts($context, $invoices->load('sources'));
            $agreementIds = [];
            $agreementRefs = [];
            foreach ($documents as $document) {
                if (isset($document['agreement']['id'])) {
                    $agreementIds[] = (int) $document['agreement']['id'];
                    $agreementRefs[] = $document['agreement']['reference'];
                }
            }
            $agreementIds = array_values(array_unique($agreementIds));
            $agreementRefs = array_values(array_unique($agreementRefs));
            $primaryAgrRef = $requestedAgreement?->reference ?? $agreementRefs[0] ?? null;
            $primaryAgrId = $requestedAgreement?->id ?? $agreementIds[0] ?? null;

            $firstInvoiceCurrencyId = $invoiceCurrencies[0] ?? null;
            $resolvedCurrencyId = isset($input['currency_id'])
                ? (int) $input['currency_id']
                : ($allocations === [] ? $requestedAgreement?->currency_id : $firstInvoiceCurrencyId);
            if ($requestedAgreement !== null && $resolvedCurrencyId !== $requestedAgreement->currency_id) {
                throw ValidationException::withMessages(['currency_id' => ['The payment currency must match the selected agreement currency.']]);
            }
            if ($resolvedCurrencyId === null && $allocations === [] && $requestedAgreement === null) {
                $resolvedCurrencyId = $party->default_currency_id
                    ?? TenantModel::query()->find($context->tenantId)?->base_currency_id;
            }
            if ($allocations !== [] && $firstInvoiceCurrencyId !== $resolvedCurrencyId) {
                throw ValidationException::withMessages(['currency_id' => ['The payment currency must match the allocated documents.']]);
            }

            $allocationData = [];
            foreach ($validatedInvoices as $index => $invoice) {
                $invoice = $this->prepareInvoiceForPayment($invoice, $context, $resolvedCurrencyId);
                $amount = $allocations[$index]['amount'];
                $this->assertOpenAmount($invoice, $amount);
                $allocationData[] = new PaymentAllocationData(
                    invoiceId: $invoice->id,
                    allocatedAmount: $amount,
                    allocationDate: $input['payment_date'],
                    metadata: [
                        'source' => 'multi_agreement_rental_payment',
                        'agreement_reference' => $documents[$invoice->id]['agreement']['reference'] ?? null,
                    ],
                );
            }

            return $this->createPostedPayment($context, new CreatePaymentData(
                tenantId: $context->tenantId,
                paymentType: $paymentType,
                direction: $direction,
                paymentDate: (string) $input['payment_date'],
                organizationUnitId: $context->organizationUnitId,
                partyType: $partyType,
                partyId: $partyId,
                sourceType: $sourceType,
                sourceId: $primaryAgrId,
                currencyId: $resolvedCurrencyId,
                exchangeRate: (string) ($input['exchange_rate'] ?? '1.000000'),
                referenceNumber: ! empty($input['reference_number']) ? trim((string) $input['reference_number']) : null,
                chequeNumber: ! empty($input['cheque_number']) ? trim((string) $input['cheque_number']) : null,
                chequeDate: ! empty($input['cheque_date']) ? (string) $input['cheque_date'] : null,
                payeeName: ! empty($input['payee_name']) ? trim((string) $input['payee_name']) : null,
                notes: $input['notes'] ?? null,
                createdBy: $context->actorId,
                lines: $lines,
                metadata: [
                    'multi_agreement' => true,
                    'agreement_ids' => $agreementIds,
                    'agreement_references' => $agreementRefs,
                    'primary_agreement_reference' => $primaryAgrRef,
                    'agreement_reference' => $primaryAgrRef,
                ],
                idempotencyKey: ! empty($input['idempotency_key']) ? trim((string) $input['idempotency_key']) : null,
            ), $allocationData);
        });
    }

    public function allocatePartyUnappliedFunds(
        AgreementContext $context,
        AgreementKind $kind,
        int $partyId,
        int $paymentId,
        array $allocations,
        ?string $allocationDate,
        ?int $expectedVersion = null,
    ): Payment {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_ALLOCATE);

        $allocations = $this->orderedAllocations($allocations);
        $effectiveDate = ! empty($allocationDate) ? $allocationDate : $this->calendar->today($context)->toDateString();
        $this->assertDateNotFuture($context, $effectiveDate, 'allocation_date');

        return DB::transaction(function () use ($context, $kind, $partyId, $paymentId, $allocations, $effectiveDate, $expectedVersion): Payment {
            $customer = $kind === AgreementKind::Customer;
            $expectedPartyType = $customer ? InvoicePartyType::Customer->value : InvoicePartyType::Supplier->value;
            $payment = Payment::query()
                ->forTenant($context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('party_type', $expectedPartyType)
                ->where('party_id', $partyId)
                ->where('direction', $customer ? PaymentDirection::Inbound : PaymentDirection::Outbound)
                ->lockForUpdate()
                ->findOrFail($paymentId);
            $this->assertPaymentVersion($payment, $expectedVersion);

            $unapplied = (string) $payment->unapplied_amount;
            if ($this->math->compare($unapplied, '0.000000') <= 0) {
                throw ValidationException::withMessages(['payment_id' => ['This payment has no unapplied balance available for allocation.']]);
            }

            $depositAgreement = $payment->source_type === PaymentSourceType::RentalAgreementDeposit->value
                ? $this->paymentAgreement($context, $kind, (int) $payment->source_id)
                : null;
            $totalRequested = '0.000000';
            $invoices = new Collection;
            foreach ($allocations as $item) {
                $query = $depositAgreement === null
                    ? $this->rentalInvoices->forContext($context)
                    : $this->rentalInvoices->forAgreement($context, $depositAgreement);
                $invoice = $query->where('party_type', $expectedPartyType)
                    ->where('party_id', $partyId)
                    ->where('direction', $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound)
                    ->lockForUpdate()
                    ->find($item['invoice_id']);
                if ($invoice === null) {
                    throw ValidationException::withMessages(['allocations' => ['Select a rental document for this party. Security deposits apply to their own agreement.']]);
                }
                $invoice = $this->prepareInvoiceForPayment($invoice, $context, $payment->currency_id);
                $this->assertOpenAmount($invoice, $item['amount']);
                $invoices->push($invoice);
                $totalRequested = $this->math->add($totalRequested, $item['amount']);
            }

            if ($this->math->compare($totalRequested, $unapplied) > 0) {
                throw ValidationException::withMessages(['amount' => ["Total allocation ({$totalRequested}) exceeds available unapplied balance ({$unapplied})."]]);
            }

            $documents = $this->billingDocumentService->bulkLoadRentalContexts($context, $invoices->load('sources'));
            $allocationDataList = array_map(static fn (array $item): PaymentAllocationData => new PaymentAllocationData(
                invoiceId: $item['invoice_id'],
                allocatedAmount: $item['amount'],
                allocationDate: $effectiveDate,
                metadata: [
                    'source' => 'party_unapplied_advance_allocation',
                    'agreement_reference' => $documents[$item['invoice_id']]['agreement']['reference'] ?? null,
                ],
            ), $allocations);

            return $this->allocationService->allocate(
                $payment,
                $allocationDataList,
                $expectedVersion ?? (int) $payment->row_version,
                $context->actorId
            );
        });
    }

    public function refundPayment(
        AgreementContext $context,
        AgreementKind $kind,
        int $agreementId,
        int $paymentId,
        array $input
    ): PaymentRefund {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_REFUND);

        return DB::transaction(function () use ($context, $kind, $agreementId, $paymentId, $input): PaymentRefund {
            $agreement = $this->paymentAgreement($context, $kind, $agreementId);
            $payment = $this->lockAgreementPayment($context, $kind, $agreement, $paymentId);
            $expectedVersion = (int) ($input['expected_version'] ?? $payment->row_version);
            $this->assertPaymentVersion($payment, $expectedVersion);

            $amount = $this->math->normalize((string) ($input['amount'] ?? '0.000000'));
            if ($this->math->isNegative($amount) || $this->math->isZero($amount)) {
                throw ValidationException::withMessages(['amount' => ['Refund amount must be greater than zero.']]);
            }

            $unapplied = (string) ($payment->unapplied_amount ?? $payment->unappliedBalance?->unapplied_amount ?? '0.000000');
            if ($this->math->compare($amount, $unapplied) > 0) {
                throw ValidationException::withMessages(['amount' => ["Refund amount ({$amount}) cannot exceed available unapplied amount ({$unapplied})."]]);
            }

            $paymentMethodId = (int) ($input['payment_method_id'] ?? 0);
            if ($paymentMethodId < 1) {
                throw ValidationException::withMessages(['payment_method_id' => ['A valid refund payment method is required.']]);
            }

            $refundDate = (string) ($input['refund_date'] ?? $this->calendar->today($context)->toDateString());
            $this->assertDateNotFuture($context, $refundDate, 'refund_date');

            $refundData = new PaymentRefundData(
                paymentId: $payment->id,
                expectedVersion: $expectedVersion,
                refundDate: $refundDate,
                amount: $amount,
                paymentMethodId: $paymentMethodId,
                exchangeRate: (string) ($input['exchange_rate'] ?? $payment->exchange_rate ?? '1.000000'),
                referenceNumber: ! empty($input['reference_number']) ? trim((string) $input['reference_number']) : null,
                externalBankName: ! empty($input['external_bank_name']) ? trim((string) $input['external_bank_name']) : null,
                externalBankBranch: ! empty($input['external_bank_branch']) ? trim((string) $input['external_bank_branch']) : null,
                instrumentNumber: ! empty($input['instrument_number']) ? trim((string) $input['instrument_number']) : null,
                instrumentDate: ! empty($input['instrument_date']) ? (string) $input['instrument_date'] : null,
                reason: ! empty($input['reason']) ? trim((string) $input['reason']) : "Refund for payment {$payment->payment_number} on {$agreement->reference}",
                refundedBy: $context->actorId,
            );

            $refund = $this->refundWorkflowService->refund($refundData);

            if ($refund->refundPayment !== null) {
                $this->postPayment($context, $refund->refundPayment);
            }

            return $refund->fresh(['refundPayment.lines', 'payment']);
        });
    }

    public function listAgreementPayments(
        AgreementContext $context,
        int $agreementId,
        AgreementKind $kind
    ): array {
        $this->authorize($context, $kind, PaymentPermission::PAYMENTS_VIEW);

        $agreement = $this->paymentAgreement($context, $kind, $agreementId);
        $partyType = $kind === AgreementKind::Customer ? InvoicePartyType::Customer : InvoicePartyType::Supplier;
        $partyId = $kind === AgreementKind::Customer ? $agreement->customer_id : $agreement->supplier_id;
        $direction = $kind === AgreementKind::Customer ? PaymentDirection::Inbound : PaymentDirection::Outbound;

        // 1. Direct payments with source_id = agreementId
        $directPayments = Payment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('party_type', $partyType->value)
            ->where('party_id', $partyId)
            ->where('direction', $direction)
            ->whereIn('source_type', $this->agreementPaymentSources($kind))
            ->where('source_id', $agreement->id)
            ->with(['currency', 'lines', 'allocations', 'unappliedBalance'])
            ->get();

        $allocatedPaymentIds = PaymentAllocation::query()
            ->forTenant($context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->whereIn('invoice_id', $this->rentalInvoices->forAgreement($context, $agreement)->select('invoices.id'))
            ->select('payment_id');

        $allocatedPayments = Payment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('party_type', $partyType->value)
            ->where('party_id', $partyId)
            ->where('direction', $direction)
            ->whereIn('id', $allocatedPaymentIds)
            ->with(['currency', 'lines', 'allocations', 'unappliedBalance'])
            ->get();

        $manageablePayments = $directPayments->modelKeys();
        $manageablePayments = array_fill_keys(array_merge(
            $manageablePayments,
            (clone $allocatedPaymentIds)->where('status', AllocationStatus::Active)->pluck('payment_id')->all(),
        ), true);

        // 4. Linked refunds originating from these agreement payments
        $originalPaymentIds = $directPayments->pluck('id')->merge($allocatedPayments->pluck('id'))->unique()->filter()->all();
        $refundPayments = ! empty($originalPaymentIds)
            ? Payment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('payment_type', PaymentType::Refund->value)
                ->whereIn('original_payment_id', $originalPaymentIds)
                ->with(['currency', 'lines', 'allocations', 'unappliedBalance'])
                ->get()
            : collect();

        $merged = $directPayments->concat($allocatedPayments)->concat($refundPayments)->unique('id')
            ->sortBy([['payment_date', 'desc'], ['id', 'desc']]);

        return $merged->map(function (Payment $p) use ($manageablePayments) {
            $methods = $p->lines->map(fn ($l) => [
                'id' => $l->id,
                'method_name' => $l->payment_method_name_snapshot ?? 'Payment method',
                'method_type' => $l->payment_method_type_snapshot ?? 'other',
                'amount' => (string) $l->amount,
                'reference' => $l->reference_number,
            ])->all();

            $allocs = $p->allocations->map(fn ($a) => [
                'id' => $a->id,
                'invoice_id' => $a->invoice_id,
                'invoice_number' => $a->invoice_number_snapshot ?? 'Invoice reference unavailable',
                'allocated_amount' => (string) $a->allocated_amount,
                'status' => $a->status,
            ])->all();

            return [
                'id' => $p->id,
                'payment_number' => $p->payment_number,
                'payment_date' => $p->payment_date->toDateString(),
                'payment_type' => $p->payment_type instanceof \BackedEnum ? $p->payment_type->value : (string) $p->payment_type,
                'direction' => $p->direction instanceof \BackedEnum ? $p->direction->value : (string) $p->direction,
                'document_status' => $p->document_status instanceof \BackedEnum ? $p->document_status->value : (string) $p->document_status,
                'posting_status' => $p->posting_status instanceof \BackedEnum ? $p->posting_status->value : (string) $p->posting_status,
                'total_amount' => (string) $p->total_amount,
                'currency_id' => $p->currency_id,
                'currency_code' => $p->currency_code_snapshot ?? $p->currency?->code,
                'exchange_rate' => (string) $p->exchange_rate,
                'allocated_amount' => (string) $p->allocated_amount,
                'unapplied_amount' => (string) ($p->unapplied_amount ?? $p->unappliedBalance?->unapplied_amount ?? '0.000000'),
                'reference_number' => $p->reference_number,
                'notes' => $p->notes,
                'row_version' => (int) $p->row_version,
                'source_type' => $p->source_type,
                'source_id' => $p->source_id ? (int) $p->source_id : null,
                'original_payment_id' => $p->original_payment_id,
                'can_manage_from_agreement' => isset($manageablePayments[$p->original_payment_id ?? $p->id]),
                'methods' => $methods,
                'allocations' => $allocs,
            ];
        })->values()->all();
    }

    private function paymentAgreement(AgreementContext $context, AgreementKind $kind, int $agreementId): Agreement
    {
        return $this->agreementQuery($context, $kind)->findOrFail($agreementId);
    }

    private function agreementQuery(AgreementContext $context, AgreementKind $kind): Builder
    {
        $model = $kind === AgreementKind::Customer ? CustomerAgreement::class : OwnerAgreement::class;

        return $model::query()->forContext($context->tenantId, $context->organizationUnitId);
    }

    private function partyQuery(AgreementContext $context, AgreementKind $kind): Builder
    {
        $model = $kind === AgreementKind::Customer ? Customer::class : Supplier::class;

        return $model::query()->forTenant($context->tenantId, $context->organizationUnitId);
    }

    private function assertAgreementAcceptsPayment(Agreement $agreement, array $allocations): void
    {
        if ($agreement->status === AgreementStatus::Draft || ($agreement->status === AgreementStatus::Closed && $allocations === [])) {
            throw ValidationException::withMessages(['agreement' => ['Activate the agreement to record an advance, or select an outstanding document on a closed agreement.']]);
        }
    }

    private function assertDateNotFuture(AgreementContext $context, string $date, string $field): void
    {
        if ($date > $this->calendar->today($context)->toDateString()) {
            throw ValidationException::withMessages([$field => ['The transaction date cannot be in the future.']]);
        }
    }

    private function assertPaymentVersion(Payment $payment, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $payment->row_version !== $expectedVersion) {
            throw new ConflictHttpException('The payment changed after it was loaded. Reload it before trying again.');
        }
    }

    private function prepareInvoiceForPayment(Invoice $invoice, AgreementContext $context, ?int $currencyId): Invoice
    {
        if ($invoice->invoice_type === InvoiceType::Credit) {
            throw ValidationException::withMessages(['allocations' => ['Credit notes are applied as credits and cannot receive a payment.']]);
        }
        if ($invoice->currency_id !== $currencyId) {
            throw ValidationException::withMessages(['currency_id' => ['The payment and rental document must use the same currency.']]);
        }
        if ($invoice->status === InvoiceStatus::Draft) {
            $this->assertPermission($context, InvoicePermission::APPROVE);
            $invoice = $this->invoiceStatusService->transition($invoice, InvoiceStatus::Approved, $context->actorId, 'Approved for rental payment');
        }
        if ($invoice->status === InvoiceStatus::Approved) {
            $this->assertPermission($context, InvoicePermission::POST);
            $invoice = $this->invoiceStatusService->transition($invoice, InvoiceStatus::Posted, $context->actorId, 'Posted for rental payment');
        }
        if (! in_array($invoice->status->value, $this->invoiceStatusService->settlementStatuses(), true)) {
            throw ValidationException::withMessages(['allocations' => ["Invoice {$invoice->invoice_number} is unavailable for settlement."]]);
        }

        return $invoice->load('balance');
    }

    private function orderedAllocations(array $allocations): array
    {
        $ordered = [];
        foreach ($allocations as $allocation) {
            $invoiceId = (int) $allocation['invoice_id'];
            $amount = (string) $allocation['amount'];
            if (! $this->math->isPositive($amount) || isset($ordered[$invoiceId])) {
                throw ValidationException::withMessages(['allocations' => ['Use one positive allocation amount per invoice or bill.']]);
            }
            $ordered[$invoiceId] = ['invoice_id' => $invoiceId, 'amount' => $this->math->normalize($amount)];
        }
        ksort($ordered, SORT_NUMERIC);

        return array_values($ordered);
    }

    private function assertOpenAmount(Invoice $invoice, string $amount): void
    {
        if ($invoice->balance === null) {
            throw ValidationException::withMessages(['allocations' => ["Invoice {$invoice->invoice_number} is missing a settlement balance."]]);
        }
        $remaining = (string) $invoice->balance->remaining_amount;
        if ($this->math->compare($amount, $remaining) > 0) {
            throw ValidationException::withMessages(['allocations' => ["Allocation amount ({$amount}) exceeds the open balance ({$remaining}) on {$invoice->invoice_number}."]]);
        }
    }

    private function assertPaymentTotal(array $lines, array $allocations): void
    {
        $total = $this->math->sum(array_map(static fn (PaymentLineData $line) => $line->amount, $lines));
        if (! $this->math->isPositive($total) || ! preg_match(AgreementFields::DECIMAL_PATTERN, $total)) {
            throw ValidationException::withMessages(['lines' => ['Enter a positive payment total within the supported monetary precision.']]);
        }
        if ($this->math->compare($this->math->sum(array_column($allocations, 'amount')), $total) > 0) {
            throw ValidationException::withMessages(['allocations' => ['The allocation total cannot exceed the payment amount.']]);
        }
    }

    private function recordOnce(
        AgreementContext $context,
        AgreementKind $kind,
        string $scope,
        int $targetId,
        array $input,
        array $lines,
        array $allocations,
        callable $record,
    ): Payment {
        $key = trim((string) ($input['idempotency_key'] ?? ''));

        return DB::transaction(function () use ($context, $kind, $scope, $targetId, $input, $lines, $allocations, $record, $key): Payment {
            if ($key === '') {
                return $record();
            }

            $fields = array_intersect_key($input, array_flip([
                'payment_date', 'currency_id', 'agreement_id', 'exchange_rate', 'reference_number', 'notes',
                'cheque_number', 'cheque_date', 'payee_name',
            ]));
            ksort($fields);
            $hash = hash('sha256', json_encode([$context->actorId, $kind->value, $scope, $targetId, $fields, $lines, $allocations], JSON_THROW_ON_ERROR));
            $request = $this->idempotency->acquire($context->tenantId, $context->organizationUnitId, 'vehicle-rental.payment.record', hash('sha256', $key), $hash, createdBy: $context->actorId);

            if (! $request->wasRecentlyCreated) {
                if ($request->status !== IdempotencyStatus::Completed) {
                    throw new ConflictHttpException('This payment request is still being processed.');
                }

                return Payment::query()->forTenant($context->tenantId)
                    ->where('organization_unit_id', $context->organizationUnitId)
                    ->with(['currency', 'lines.paymentMethod', 'allocations', 'unappliedBalance'])
                    ->findOrFail($request->document_ids[PaymentIdempotency::PAYMENT_ID_KEY]);
            }

            $payment = $record();
            $result = [PaymentIdempotency::PAYMENT_ID_KEY => $payment->id];
            $this->idempotency->complete($request, $result, $result);

            return $payment;
        }, 3);
    }

    private function createPostedPayment(AgreementContext $context, CreatePaymentData $data, array $allocations): Payment
    {
        if ($allocations !== []) {
            $this->assertPermission($context, PaymentPermission::PAYMENTS_ALLOCATE);
        }
        $payment = $this->payments->create($data);
        if (! $payment->wasRecentlyCreated) {
            throw new ConflictHttpException('This request key belongs to an existing payment. Review the payment register before trying again.');
        }
        $payment = $this->postPayment($context, $payment);
        if ($allocations !== []) {
            $payment = $this->allocationService->allocate($payment, $allocations, (int) $payment->row_version, $context->actorId);
        }

        return $payment->fresh(['currency', 'lines.paymentMethod', 'allocations', 'unappliedBalance']);
    }

    private function postPayment(AgreementContext $context, Payment $payment): Payment
    {
        if ($payment->document_status === PaymentDocumentStatus::Draft) {
            $this->assertPermission($context, PaymentPermission::PAYMENTS_SUBMIT);
            $payment = $this->documentLifecycleService->submit($payment, (int) $payment->row_version, $context->actorId);
        }
        if ($payment->document_status === PaymentDocumentStatus::Submitted) {
            $this->assertPermission($context, PaymentPermission::PAYMENTS_APPROVE);
            $payment = $this->documentLifecycleService->approve($payment, (int) $payment->row_version, $context->actorId);
        }
        if ($payment->posting_status !== PaymentPostingStatus::Posted) {
            $this->assertPermission($context, PaymentPermission::PAYMENTS_POST);
            $payment = $this->postingService->post($payment, (int) $payment->row_version, $context->actorId);
        }

        return $payment;
    }

    private function agreementPaymentSources(AgreementKind $kind): array
    {
        return $kind === AgreementKind::Customer
            ? [PaymentSourceType::RentalCustomerPayment->value, PaymentSourceType::RentalAgreementAdvance->value, PaymentSourceType::RentalAgreementDeposit->value]
            : [PaymentSourceType::RentalOwnerPayment->value];
    }

    private function lockAgreementPayment(AgreementContext $context, AgreementKind $kind, Agreement $agreement, int $paymentId, bool $allowRefund = false): Payment
    {
        $customer = $kind === AgreementKind::Customer;
        $type = $customer ? InvoicePartyType::Customer : InvoicePartyType::Supplier;
        $partyId = $customer ? $agreement->customer_id : $agreement->supplier_id;
        $payment = Payment::query()->forTenant($context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('party_type', $type->value)
            ->where('party_id', $partyId)
            ->lockForUpdate()->findOrFail($paymentId);

        if ($allowRefund && $payment->payment_type === PaymentType::Refund && $payment->original_payment_id !== null) {
            $this->lockAgreementPayment($context, $kind, $agreement, (int) $payment->original_payment_id);

            return $payment;
        }
        if ($payment->direction !== ($customer ? PaymentDirection::Inbound : PaymentDirection::Outbound)) {
            throw ValidationException::withMessages(['payment_id' => ['The payment direction does not match the agreement.']]);
        }

        if ((int) $payment->source_id === $agreement->id && in_array($payment->source_type, $this->agreementPaymentSources($kind), true)) {
            return $payment;
        }

        $associated = $this->rentalInvoices->forAgreement($context, $agreement)
            ->whereIn('invoices.id', $payment->allocations()->where('status', AllocationStatus::Active)->select('invoice_id'))
            ->exists();
        if (! $associated) {
            throw ValidationException::withMessages(['payment_id' => ['Select a payment associated with this rental agreement.']]);
        }

        return $payment;
    }

    private function authorize(AgreementContext $context, AgreementKind $kind, string $permission): void
    {
        $this->authorization->assert($context, $kind, false);
        $this->assertPermission($context, $permission);
    }

    private function assertPermission(AgreementContext $context, string $permission): void
    {
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException("This action requires permission: {$permission}");
        }
    }
}
