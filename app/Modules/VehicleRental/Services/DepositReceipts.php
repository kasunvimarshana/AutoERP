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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Services\PaymentAllocationService;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Payment\Services\PaymentDocumentLifecycleService;
use Modules\Payment\Services\PaymentPostingService;
use Modules\Payment\Services\PaymentSourceService;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Models\CustomerAgreement;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DepositReceipts
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly UserAccessResolver $access,
        private readonly PaymentCreationService $payments,
        private readonly PaymentSourceService $sources,
        private readonly PaymentAllocationService $allocationService,
        private readonly PaymentDocumentLifecycleService $documentLifecycleService,
        private readonly PaymentPostingService $postingService,
        private readonly DecimalMath $math,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly RentalCalendar $calendar,
    ) {}

    public function summary(AgreementContext $context, int $agreementId): array
    {
        $this->authorize($context, PaymentPermission::PAYMENTS_VIEW);
        $agreement = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($agreementId);
        $documents = $this->sources->documents($context->tenantId, $context->organizationUnitId, PaymentSourceType::RentalAgreementDeposit, $agreementId);
        $net = $this->sources->netReceipts($documents);
        $required = $agreement->terms['deposit_requirement'] ?? null;

        return ['requirement' => $required, 'net_receipts' => $net,
            'remaining_to_receive' => $required === null ? null : $this->math->sub($required, $net), 'payments' => $documents];
    }

    public function receive(AgreementContext $context, int $agreementId, int $expectedVersion, string $key, array $input, array $lines): Payment
    {
        $this->authorize($context, PaymentPermission::PAYMENTS_CREATE);

        return DB::transaction(function () use ($context, $agreementId, $expectedVersion, $key, $input, $lines): Payment {
            $agreement = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->findOrFail($agreementId);
            if ($agreement->row_version !== $expectedVersion) {
                throw new ConflictHttpException('The agreement changed. Reload it before receiving a deposit.');
            }
            $required = $agreement->terms['deposit_requirement'] ?? null;
            if ($agreement->status !== AgreementStatus::Active || $required === null || $this->math->compare($required, AgreementFields::ZERO) <= 0) {
                throw ValidationException::withMessages(['agreement' => ['An active agreement with an explicit positive deposit requirement is needed.']]);
            }
            if (trim($key) === '') {
                throw ValidationException::withMessages(['idempotency_key' => ['Provide a stable receipt request key.']]);
            }
            $payment = $this->payments->create(new CreatePaymentData(
                tenantId: $context->tenantId, organizationUnitId: $context->organizationUnitId,
                paymentType: PaymentType::Advance, direction: PaymentDirection::Inbound, paymentDate: $input['payment_date'],
                partyType: AgreementKind::Customer->value, partyId: (int) $agreement->customer_id, currencyId: $agreement->currency_id,
                sourceType: PaymentSourceType::RentalAgreementDeposit->value, sourceId: $agreement->id,
                exchangeRate: $input['exchange_rate'], referenceNumber: $input['reference_number'] ?? null,
                notes: $input['notes'] ?? null, createdBy: $context->actorId, lines: $lines, idempotencyKey: $key,
                metadata: ['agreement_reference' => $agreement->reference, 'agreement_version' => $agreement->row_version, 'deposit_requirement' => $required],
            ));
            // Check after idempotent creation so an exact retry at the limit still succeeds.
            $documents = $this->sources->documents($context->tenantId, $context->organizationUnitId, PaymentSourceType::RentalAgreementDeposit, $agreementId);
            if ($this->math->compare($this->sources->netReceipts($documents), $required) > 0) {
                throw new ConflictHttpException('This receipt exceeds the remaining agreed deposit. Review existing payments, including drafts.');
            }

            return $payment;
        });
    }

    public function allocateDeposit(
        AgreementContext $context,
        int $agreementId,
        int $paymentId,
        int $invoiceId,
        string $amount,
        ?string $allocationDate,
        int $expectedVersion,
    ): Payment {
        $this->authorize($context, PaymentPermission::PAYMENTS_ALLOCATE);

        return DB::transaction(function () use ($context, $agreementId, $paymentId, $invoiceId, $amount, $allocationDate, $expectedVersion): Payment {
            $agreement = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($agreementId);

            $payment = Payment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('source_type', PaymentSourceType::RentalAgreementDeposit->value)
                ->where('source_id', $agreement->id)
                ->lockForUpdate()
                ->findOrFail($paymentId);

            if ((int) $payment->row_version !== $expectedVersion) {
                throw new ConflictHttpException('The deposit changed. Reload it before applying the receipt.');
            }
            $invoice = $this->rentalInvoices->forAgreement($context, $agreement)
                ->where('invoice_type', '!=', InvoiceType::Credit)
                ->where('currency_id', $payment->currency_id)
                ->whereIn('status', [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid])
                ->with('balance')
                ->lockForUpdate()
                ->find($invoiceId);
            if ($invoice === null) {
                throw ValidationException::withMessages(['invoice_id' => ['Select an open posted invoice for this agreement in the deposit currency.']]);
            }

            if ($payment->document_status !== PaymentDocumentStatus::Approved || $payment->posting_status !== PaymentPostingStatus::Posted) {
                if ($payment->document_status === PaymentDocumentStatus::Draft) {
                    $this->authorize($context, PaymentPermission::PAYMENTS_SUBMIT);
                    $payment = $this->documentLifecycleService->submit($payment, (int) $payment->row_version, $context->actorId);
                }
                if ($payment->document_status === PaymentDocumentStatus::Submitted) {
                    $this->authorize($context, PaymentPermission::PAYMENTS_APPROVE);
                    $payment = $this->documentLifecycleService->approve($payment, (int) $payment->row_version, $context->actorId);
                }
                if ($payment->posting_status !== PaymentPostingStatus::Posted) {
                    $this->authorize($context, PaymentPermission::PAYMENTS_POST);
                    $payment = $this->postingService->post($payment, (int) $payment->row_version, $context->actorId);
                }
                $payment = $payment->refresh()->load('unappliedBalance');
            }

            $unappliedPayment = (string) ($payment->unapplied_amount ?? $payment->unappliedBalance?->unapplied_amount ?? '0.000000');
            if ($this->math->compare($amount, $unappliedPayment) > 0) {
                throw ValidationException::withMessages(['amount' => ['Allocation amount cannot exceed the unapplied security deposit balance ('.$unappliedPayment.').']]);
            }

            $invoiceRemaining = (string) ($invoice->balance?->remaining_amount ?? $invoice->balance_due ?? '0.000000');
            if ($this->math->compare($amount, $invoiceRemaining) > 0) {
                throw ValidationException::withMessages(['amount' => ['Allocation amount cannot exceed the open invoice balance ('.$invoiceRemaining.').']]);
            }

            $payment = $this->allocationService->allocate(
                $payment,
                [
                    new PaymentAllocationData(
                        invoiceId: $invoice->id,
                        allocatedAmount: $amount,
                        allocationDate: $allocationDate ?? $this->calendar->today($context)->toDateString(),
                        metadata: [
                            'source' => 'security_deposit_allocation',
                            'agreement_reference' => $agreement->reference,
                        ],
                    ),
                ],
                (int) $payment->row_version,
                $context->actorId,
            );

            return $payment;
        });
    }

    private function authorize(AgreementContext $context, string $permission): void
    {
        $this->authorization->assert($context, AgreementKind::Customer, false);
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This deposit action requires permission: '.$permission);
        }
    }
}
