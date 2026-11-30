<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleService\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Contracts\InvoiceBalanceProviderInterface;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Payment\Services\PaymentDocumentLifecycleService;
use Modules\Payment\Services\PaymentMethodService;
use Modules\Payment\Services\PaymentPostingService;
use Modules\VehicleService\DTOs\VehicleServicePaymentData;
use Modules\VehicleService\DTOs\VehicleServicePaymentLineData;
use Modules\VehicleService\Enums\VehicleServiceInvoiceSettlementMode;
use Modules\VehicleService\Enums\VehicleServiceJobStatus;
use Modules\VehicleService\Models\VehicleServiceJob;
use Modules\VehicleService\Models\VehicleServicePaymentLink;
use Modules\VehicleService\Services\Concerns\AssertsVehicleServiceExpectedVersion;

final class VehicleServicePaymentIntegrationService
{
    use AssertsVehicleServiceExpectedVersion;

    public function __construct(
        private readonly DecimalMath $math,
        private readonly InvoiceBalanceProviderInterface $invoiceBalances,
        private readonly PaymentCreationService $payments,
        private readonly PaymentDocumentLifecycleService $paymentLifecycle,
        private readonly PaymentMethodService $paymentMethods,
        private readonly PaymentPostingService $paymentPosting,
        private readonly VehicleServiceStatusService $statuses,
        private readonly VehicleServicePaymentOptionService $paymentOptions,
    ) {}

    public function prepare(VehicleServiceJob $job, VehicleServicePaymentData $data): CreatePaymentData
    {
        $this->assertExpectedVersion($job, $data->expectedVersion);
        $billToCustomerId = $this->billToCustomerId($job);
        if ($data->lines === []) {
            throw new InvalidArgumentException('At least one payment method is required.');
        }

        $cardBrandLines = array_filter($data->lines, static fn (VehicleServicePaymentLineData $line): bool => $line->cardBrand !== null);
        if ($cardBrandLines !== []) {
            $methodsById = $this->paymentMethods
                ->effectiveActiveForDirection((int) $job->tenant_id, $job->organization_unit_id, PaymentDirection::Inbound)
                ->keyBy(fn (PaymentMethod $method): int => (int) $method->getKey());

            foreach ($cardBrandLines as $line) {
                $method = $methodsById->get($line->paymentMethodId);
                $methodType = $method?->method_type instanceof \BackedEnum
                    ? $method->method_type->value
                    : (string) $method?->method_type;

                if ($method === null || $methodType !== PaymentMethodType::Card->value) {
                    throw new InvalidArgumentException('Card brand can only be used with an active inbound card payment method.');
                }
            }
        }

        $amount = $this->math->sum(array_map(
            fn (VehicleServicePaymentLineData $line): string => $line->amount,
            $data->lines,
        ));
        if ($this->math->compare($amount, '0.000000') <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }
        if ($this->math->compare($data->exchangeRate, '0.000000') <= 0) {
            throw new InvalidArgumentException('Payment exchange rate must be greater than zero.');
        }
        if (! $job->invoiceLinks()
            ->where('invoice_id', $data->invoiceId)
            ->where('status', 'active')
            ->exists()) {
            throw new InvalidArgumentException('Payment invoice is not linked to this service job.');
        }

        $balance = $this->invoiceBalances->validatePayableState(
            invoiceId: $data->invoiceId,
            tenantId: (int) $job->tenant_id,
            organizationUnitId: $job->organization_unit_id,
            partyType: 'customer',
            partyId: $billToCustomerId,
            currencyId: $data->currencyId,
            inferCurrency: true,
        );
        if ($balance->tenantId !== (int) $job->tenant_id
            || $balance->organizationUnitId !== $job->organization_unit_id
            || $balance->partyType !== 'customer'
            || $balance->partyId !== $billToCustomerId) {
            throw new InvalidArgumentException('Payment invoice does not match the service job bill-to customer and scope.');
        }
        if ($data->currencyId !== null && $balance->currencyId !== null && $data->currencyId !== $balance->currencyId) {
            throw new InvalidArgumentException('Payment currency must match the invoice currency.');
        }
        if ($this->math->compare($balance->remainingAmount, '0.000000') <= 0) {
            throw new InvalidArgumentException('Payment invoice has no outstanding balance.');
        }
        if ($this->math->compare($amount, $balance->remainingAmount) > 0) {
            throw new InvalidArgumentException('Payment amount cannot exceed invoice remaining balance.');
        }

        return new CreatePaymentData(
            tenantId: (int) $job->tenant_id,
            paymentType: PaymentType::ServiceReceipt,
            direction: PaymentDirection::Inbound,
            paymentDate: $data->paymentDate,
            organizationUnitId: $job->organization_unit_id,
            partyType: 'customer',
            partyId: $billToCustomerId,
            sourceType: 'vehicle_service_job',
            sourceId: (int) $job->getKey(),
            currencyId: $data->currencyId ?? $balance->currencyId,
            exchangeRate: $data->exchangeRate,
            notes: 'Received from vehicle service job '.$job->job_number,
            createdBy: $data->createdBy,
            lines: array_map(
                fn (VehicleServicePaymentLineData $line): PaymentLineData => new PaymentLineData(
                    amount: $line->amount,
                    paymentMethodId: $line->paymentMethodId,
                    referenceNumber: $line->referenceNumber,
                    instrumentDirection: 'received',
                    externalBankName: $line->externalBankName,
                    externalBankBranch: $line->externalBankBranch,
                    instrumentNumber: $line->instrumentNumber,
                    instrumentDate: $line->instrumentDate,
                    metadata: array_filter([
                        'vehicle_service_job_id' => (int) $job->getKey(),
                        'invoice_id' => $data->invoiceId,
                        'card_brand' => $line->cardBrand,
                    ], static fn (mixed $value): bool => $value !== null),
                ),
                $data->lines,
            ),
            allocations: [new PaymentAllocationData(
                invoiceId: $data->invoiceId,
                allocatedAmount: $amount,
                allocationDate: $data->paymentDate,
                metadata: [
                    'vehicle_service_job_id' => (int) $job->getKey(),
                    'vehicle_service_job_number' => (string) $job->job_number,
                ],
            )],
            metadata: [
                'vehicle_service_job_id' => (int) $job->getKey(),
                'vehicle_service_job_number' => (string) $job->job_number,
                'invoice_id' => $data->invoiceId,
                'backdate_reason' => $data->backdateReason,
            ],
        );
    }

    public function create(VehicleServiceJob $job, VehicleServicePaymentData $data): Payment
    {
        return DB::transaction(function () use ($job, $data): Payment {
            $job = VehicleServiceJob::query()->lockForUpdate()->findOrFail($job->getKey());
            $this->assertExpectedVersion($job, $data->expectedVersion);

            $payment = $this->payments->create($this->prepare($job, $data));
            $invoiceLink = $job->invoiceLinks()
                ->where('invoice_id', $data->invoiceId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if ($invoiceLink === null) {
                throw new LogicException('The validated service invoice link disappeared before payment posting.');
            }
            if ($invoiceLink->settlement_mode === null) {
                $invoiceLink->forceFill([
                    'settlement_mode' => VehicleServiceInvoiceSettlementMode::Direct->value,
                ])->save();
            }
            $payment = $this->paymentLifecycle->submit($payment, (int) $payment->row_version, $data->createdBy);
            $payment = $this->paymentLifecycle->approve($payment, (int) $payment->row_version, $data->createdBy);
            $payment = $this->paymentPosting->post($payment, (int) $payment->row_version, $data->createdBy);

            $allocation = $payment->allocations
                ->first(fn ($row): bool => (int) $row->invoice_id === $data->invoiceId
                    && (string) ($row->status instanceof \BackedEnum ? $row->status->value : $row->status) === AllocationStatus::Active->value);
            if ($allocation === null) {
                throw new LogicException('Posted vehicle service payment did not realize its invoice allocation.');
            }

            VehicleServicePaymentLink::query()->create([
                'tenant_id' => $job->tenant_id,
                'organization_unit_id' => $job->organization_unit_id,
                'vehicle_service_job_id' => $job->getKey(),
                'payment_id' => $payment->getKey(),
                'invoice_id' => $data->invoiceId,
                'allocated_amount' => $this->math->normalize((string) $allocation->allocated_amount),
                'status' => 'active',
            ]);
            $job->forceFill(['row_version' => (int) $job->row_version + 1])->save();
            $this->syncJobStatus($job->refresh(), $data->createdBy);

            return $payment->refresh()->load([
                'lines',
                'allocations',
                'unappliedBalance',
                'lifecycleEvents',
            ]);
        });
    }

    public function syncJobStatus(VehicleServiceJob $job, ?int $changedBy = null): VehicleServiceJob
    {
        if (! in_array($job->status, [
            VehicleServiceJobStatus::Invoiced,
            VehicleServiceJobStatus::PartiallyPaid,
            VehicleServiceJobStatus::Paid,
        ], true)) {
            return $job;
        }

        $links = $job->invoiceLinks()
            ->where('status', 'active')
            ->with('invoice.balance')
            ->get()
            ->filter(fn ($link): bool => $link->invoice !== null && ! in_array($link->invoice->status, [
                InvoiceStatus::Cancelled,
                InvoiceStatus::Void,
            ], true));
        if ($links->isEmpty()) {
            return $job;
        }

        $allSettled = $links->every(fn ($link): bool => $this->math->compare(
            (string) $link->invoice->balance?->remaining_amount,
            '0.000000',
        ) <= 0);
        $anySettled = $links->contains(fn ($link): bool => $this->math->compare(
            (string) $link->invoice->balance?->paid_amount,
            '0.000000',
        ) > 0 || $this->math->compare(
            (string) $link->invoice->balance?->credit_allocated_amount,
            '0.000000',
        ) > 0);

        if ($allSettled && $job->status !== VehicleServiceJobStatus::Paid) {
            return $this->statuses->change($job, VehicleServiceJobStatus::Paid, $changedBy);
        }
        if ($anySettled && $job->status === VehicleServiceJobStatus::Invoiced) {
            return $this->statuses->change($job, VehicleServiceJobStatus::PartiallyPaid, $changedBy);
        }

        return $job;
    }

    public function keepInvoiceOnCredit(VehicleServiceJob $job, int $invoiceId, ?int $expectedVersion): void
    {
        DB::transaction(function () use ($job, $invoiceId, $expectedVersion): void {
            $job = VehicleServiceJob::query()->lockForUpdate()->findOrFail($job->getKey());
            $this->assertExpectedVersion($job, $expectedVersion);

            $link = $job->invoiceLinks()
                ->where('invoice_id', $invoiceId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->with('invoice.balance')
                ->first();
            if ($link === null || $link->invoice === null
                || in_array($link->invoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void], true)
                || $this->math->compare((string) $link->invoice->balance?->remaining_amount, '0.000000') <= 0) {
                throw ValidationException::withMessages([
                    'invoice_id' => ['Choose an active service invoice with an outstanding balance.'],
                ]);
            }

            $assessment = $this->paymentOptions->creditAssessmentForConfirmation($job);
            if (! $assessment['can_keep_on_credit']) {
                throw ValidationException::withMessages([
                    'credit' => [$assessment['warning'] ?? 'Credit is not available for this customer.'],
                ]);
            }

            $link->forceFill(['settlement_mode' => VehicleServiceInvoiceSettlementMode::Credit->value])->save();
            $this->bumpJobVersion($job);
        }, 3);
    }

    private function billToCustomerId(VehicleServiceJob $job): int
    {
        return (int) ($job->bill_to_customer_id ?? $job->customer_id);
    }
}
