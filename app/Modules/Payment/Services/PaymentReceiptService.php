<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Services;

use Illuminate\Container\Attributes\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Customer\Models\Customer;
use Modules\Hr\Models\HrEmployee;
use Modules\Invoice\Contracts\InvoiceBalanceProviderInterface;
use Modules\Payment\Constants\PaymentPostingMetadata;
use Modules\Payment\Contracts\PaymentReceiptAgreementReferenceInterface;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Payment\Models\PaymentLine;
use Modules\Supplier\Models\Supplier;

final class PaymentReceiptService
{
    public function __construct(
        private readonly AmountInWordsService $words,
        private readonly DecimalMath $math,
        private readonly InvoiceBalanceProviderInterface $invoiceReferences,
        #[Tag(PaymentReceiptAgreementReferenceInterface::TAG)]
        private readonly iterable $agreementReferences = [],
    ) {}

    public function getReceiptData(Payment $payment): array
    {
        $payment->loadMissing([
            'currency',
            'lines.paymentMethod',
            'allocations',
            'unappliedBalance',
            'tenant.baseCurrency',
            'organizationUnit',
            'originalPayment',
        ]);

        $direction = $payment->direction instanceof PaymentDirection
            ? $payment->direction
            : PaymentDirection::tryFrom((string) $payment->direction);
        $isInbound = $direction === PaymentDirection::Inbound;
        $isPosted = $payment->posting_status === PaymentPostingStatus::Posted;
        $isReversed = $payment->document_status === PaymentDocumentStatus::Reversed;
        $title = match (true) {
            $isReversed => $isInbound ? 'REVERSED PAYMENT RECEIPT' : 'REVERSED DISBURSEMENT VOUCHER',
            ! $isPosted => 'PAYMENT RECORD',
            default => $isInbound ? 'OFFICIAL PAYMENT RECEIPT' : 'DISBURSEMENT VOUCHER',
        };
        $partyRole = $isInbound ? 'Received From' : 'Paid To';

        $currency = $payment->currency ?? $payment->tenant?->baseCurrency;
        $curCode = $payment->currency_code_snapshot ?? $currency?->code ?? '';
        $curSymbol = $payment->currency_symbol_snapshot ?? $currency?->symbol ?? $curCode;
        $precision = $currency?->decimal_places ?? $this->words->decimalPlaces($curCode);
        $issuerSnapshot = $payment->metadata[PaymentPostingMetadata::ISSUER_SNAPSHOT] ?? null;
        $issuer = $issuerSnapshot['name'] ?? $payment->tenant?->name ?? $payment->organizationUnit?->name;
        $issuerUnit = is_array($issuerSnapshot) ? ($issuerSnapshot['organization_unit'] ?? null) : $payment->organizationUnit?->name;
        $format = fn (mixed $value): string => $this->math->format(
            (string) ($value ?? '0'),
            $this->recordedPrecision((string) ($value ?? '0'), $precision),
        );

        $applied = $payment->allocations
            ->filter(fn (PaymentAllocation $allocation): bool => $isPosted && $allocation->status === AllocationStatus::Active)
            ->sortBy([['allocation_date', 'asc'], ['id', 'asc']])
            ->values();
        $invoiceIds = $applied->pluck('invoice_id')->unique()->all();
        $references = $invoiceIds === [] ? [] : $this->invoiceReferences->getInvoiceReceiptReferences(
            $invoiceIds, $payment->organization_unit_id,
        );

        $lines = $payment->lines->map(function (PaymentLine $line) use ($format) {
            $metadata = is_array($line->metadata) ? $line->metadata : [];
            $methodType = $line->payment_method_type_snapshot ?: ($line->paymentMethod?->method_type instanceof \BackedEnum
                ? $line->paymentMethod->method_type->value
                : (string) ($line->paymentMethod?->method_type ?? 'other'));

            $details = [];
            if (! empty($line->reference_number)) {
                $details[] = 'Ref: '.$line->reference_number;
            }
            if (! empty($line->external_bank_name)) {
                $details[] = 'Bank: '.$line->external_bank_name.(! empty($line->external_bank_branch) ? ' ('.$line->external_bank_branch.')' : '');
            }
            if (! empty($line->instrument_number)) {
                $label = $methodType === PaymentMethodType::Cheque->value ? 'Cheque # ' : 'Instrument reference ';
                $details[] = $label.$line->instrument_number;
            }
            if ($line->instrument_date !== null) {
                $details[] = 'Instrument date '.$line->instrument_date->toDateString();
            }
            if ($methodType === PaymentMethodType::Cheque->value && ! empty($metadata['payee_name'])) {
                $details[] = 'Payee '.$metadata['payee_name'];
            }
            if (! empty($metadata['card_brand'])) {
                $details[] = 'Card: '.strtoupper((string) $metadata['card_brand']);
            }

            return [
                'id' => $line->id,
                'method_name' => $line->payment_method_name_snapshot ?? $line->paymentMethod?->name ?? ucfirst($methodType),
                'method_type' => $methodType,
                'amount' => (string) $line->amount,
                'display_amount' => $format($line->amount),
                'reference' => $line->reference_number,
                'details' => implode(' · ', $details),
            ];
        })->all();

        $allocations = $applied->map(function (PaymentAllocation $alloc) use ($references, $format) {
            $legacy = $references[$alloc->invoice_id] ?? [];
            $invNo = ! empty($alloc->invoice_number_snapshot)
                ? $alloc->invoice_number_snapshot
                : ($legacy['invoice_number'] ?? 'Invoice reference unavailable');
            $invDate = $alloc->invoice_date_snapshot?->toDateString()
                ?? $legacy['invoice_date'] ?? '—';

            $allocMeta = is_array($alloc->metadata) ? $alloc->metadata : [];
            $source = Arr::first($legacy['sources'] ?? [], fn (array $value): bool => str_starts_with($value['type'], 'vehicle_rental_')
                || str_starts_with($value['type'], 'rental_'));
            $allocAgrRef = $allocMeta['agreement_reference'] ?? $source['number'] ?? null;

            return [
                'id' => $alloc->id,
                'invoice_id' => $alloc->invoice_id,
                'invoice_number' => $invNo,
                'agreement_reference' => $allocAgrRef,
                'invoice_date' => $invDate,
                'allocation_date' => $alloc->allocation_date?->toDateString(),
                'invoice_total' => (string) $alloc->invoice_total,
                'balance_before' => (string) $alloc->invoice_balance_before,
                'allocated_amount' => (string) $alloc->allocated_amount,
                'balance_after' => (string) $alloc->invoice_balance_after,
                'display_invoice_total' => $format($alloc->invoice_total),
                'display_balance_before' => $format($alloc->invoice_balance_before),
                'display_allocated_amount' => $format($alloc->allocated_amount),
                'display_balance_after' => $format($alloc->invoice_balance_after),
                'status' => $alloc->status,
            ];
        })->all();

        $agreementRefs = [];
        if (! empty($payment->metadata['agreement_reference'])) {
            $agreementRefs[] = (string) $payment->metadata['agreement_reference'];
        }
        if (! empty($payment->metadata['agreement_references']) && is_array($payment->metadata['agreement_references'])) {
            $agreementRefs = [...$agreementRefs, ...$payment->metadata['agreement_references']];
        }
        foreach ($allocations as $allocItem) {
            if (! empty($allocItem['agreement_reference'])) {
                $agreementRefs[] = (string) $allocItem['agreement_reference'];
            }
        }
        if (empty($agreementRefs) && ! empty($payment->source_id)) {
            $ref = $this->agreementReference($payment);
            if ($ref) {
                $agreementRefs[] = $ref;
            }
        }
        $agreementRefs = array_values(array_unique(array_filter($agreementRefs)));
        $agreementRef = ! empty($agreementRefs) ? implode(', ', $agreementRefs) : null;

        $unapplied = (string) ($payment->unapplied_amount ?? $payment->unappliedBalance?->unapplied_amount ?? '0.000000');
        $refunded = (string) ($payment->refunded_amount ?? '0.000000');
        $wordsText = '';
        try {
            $wordsText = $this->words->convert(
                (string) $payment->total_amount,
                $curCode,
                $this->recordedPrecision((string) $payment->total_amount, $precision),
            );
        } catch (InvalidArgumentException) {
            $wordsText = '';
        }

        $partyName = $payment->party_name_snapshot;
        $partyCode = $payment->party_code_snapshot ?? '';
        $partyPhone = $payment->party_phone_snapshot ?? '';
        $partyEmail = $payment->party_email_snapshot ?? '';

        if (! $partyName && $payment->party_id && $payment->party_type) {
            $partyTypeStr = strtolower(trim((string) $payment->party_type));
            $query = match (true) {
                str_contains($partyTypeStr, 'customer') => Customer::query(),
                str_contains($partyTypeStr, 'supplier'), str_contains($partyTypeStr, 'vendor') => Supplier::query(),
                str_contains($partyTypeStr, 'employee') => HrEmployee::query(),
                default => null,
            };
            $party = $query?->where(fn (Builder $scope) => $scope->whereNull('organization_unit_id')
                ->orWhere('organization_unit_id', $payment->organization_unit_id))->find($payment->party_id);
            if ($party) {
                $partyName = $party->display_name ?? $party->name ?? null;
                $partyCode = $party->customer_number ?? $party->supplier_number ?? $party->employee_number ?? $party->code ?? '';
                $partyPhone = $party->phone ?? $party->mobile ?? '';
                $partyEmail = $party->email ?? '';
            }
        }

        return [
            'document_title' => $title,
            'issuer_name' => $issuer,
            'issuer_unit' => $issuer !== $issuerUnit ? $issuerUnit : null,
            'party_role' => $partyRole,
            'is_inbound' => $isInbound,
            'is_posted' => $isPosted,
            'payment_number' => $payment->payment_number,
            'payment_date' => $payment->payment_date->toDateString(),
            'created_at' => $payment->created_at?->toIso8601String(),
            'status' => $payment->document_status instanceof \BackedEnum ? $payment->document_status->value : (string) $payment->document_status,
            'posting_status' => $payment->posting_status instanceof \BackedEnum ? $payment->posting_status->value : (string) $payment->posting_status,
            'party' => [
                'name' => $partyName ?? 'Valued Partner',
                'code' => $partyCode,
                'phone' => $partyPhone,
                'email' => $partyEmail,
            ],
            'currency' => [
                'code' => $curCode,
                'symbol' => $curSymbol,
            ],
            'agreement_reference' => $agreementRef,
            'agreement_references' => $agreementRefs,
            'reference_number' => $payment->reference_number,
            'original_payment_number' => $payment->originalPayment?->payment_number,
            'notes' => $payment->notes,
            'total_amount' => (string) $payment->total_amount,
            'allocated_amount' => (string) $payment->allocated_amount,
            'unapplied_amount' => $unapplied,
            'display_total_amount' => $format($payment->total_amount),
            'display_allocated_amount' => $format($payment->allocated_amount),
            'display_unapplied_amount' => $format($unapplied),
            'display_refunded_amount' => $format($refunded),
            'has_unapplied_amount' => $this->math->isPositive($unapplied),
            'has_refunded_amount' => $this->math->isPositive($refunded),
            'amount_in_words' => $wordsText,
            'lines' => $lines,
            'allocations' => $allocations,
            'allocations_count' => count($allocations),
        ];
    }

    private function recordedPrecision(string $amount, int $currencyPrecision): int
    {
        $fraction = explode('.', $amount, 2)[1] ?? '';

        return max($currencyPrecision, strlen(rtrim($fraction, '0')));
    }

    private function agreementReference(Payment $payment): ?string
    {
        foreach ($this->agreementReferences as $resolver) {
            $reference = $resolver->resolve($payment);
            if ($reference !== null) {
                return $reference;
            }
        }

        return null;
    }
}
