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

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingLine;
use Modules\Finance\DTOs\PostingSourceData;
use Modules\Payment\Constants\PaymentPostingMetadata;
use Modules\Payment\Constants\PaymentRefundFinanceMetadata;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentLifecycleDimension;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingRole;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentLine;
use Modules\Payment\Validators\PaymentValidationService;

final class PaymentPostingService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly FinancePostingInterface $postings,
        private readonly PaymentValidationService $validator,
        private readonly PaymentLifecycleEventRecorder $events,
        private readonly PaymentAllocationService $allocations,
        private readonly PaymentAllocationFinanceService $allocationFinance,
        private readonly PaymentPostingPolicyService $postingPolicy,
        private readonly PaymentRefundFinanceService $refundFinance,
        private readonly PaymentBalanceSynchronizer $balances,
        private readonly PaymentCashReceiptDatePolicy $cashReceiptDates,
    ) {}

    public function post(Payment $payment, int $expectedVersion, ?int $postedBy = null): Payment
    {
        return DB::transaction(function () use ($payment, $expectedVersion, $postedBy): Payment {
            $locked = Payment::query()
                ->with(['lines', 'allocations'])
                ->lockForUpdate()
                ->findOrFail($payment->getKey());
            $this->assertVersion($locked, $expectedVersion);

            $postingStatus = $this->postingStatus($locked);
            if ($postingStatus === PaymentPostingStatus::Posted && $locked->finance_posting_reference !== null) {
                return $locked->refresh()->load(['lines', 'allocations', 'unappliedBalance', 'lifecycleEvents']);
            }
            if ($this->documentStatus($locked) !== PaymentDocumentStatus::Approved) {
                throw new InvalidArgumentException('Only approved payment documents can be posted.');
            }
            if ($postingStatus !== PaymentPostingStatus::NotPosted && $postingStatus !== PaymentPostingStatus::Failed) {
                throw new InvalidArgumentException('Payment posting is already in progress or complete.');
            }
            if ($locked->lines->isEmpty()) {
                throw new InvalidArgumentException('Payment posting requires at least one payment line.');
            }
            $this->cashReceiptDates->assertCanPost($locked, $postedBy);
            $this->validator->assertPositive((string) $locked->total_amount, 'Payment total');
            foreach ($locked->lines as $line) {
                if (! $line instanceof PaymentLine) {
                    throw new InvalidArgumentException('Payment line data is invalid.');
                }
                $this->validator->assertPositive((string) $line->amount, 'Payment line amount');
            }

            $locked = $this->allocations->realizePending($locked, $postedBy);

            $locked->forceFill([
                'posting_status' => PaymentPostingStatus::Posting->value,
                'row_version' => (int) $locked->row_version + 1,
            ])->save();
            $locked = $locked->refresh()->load('lines');
            $this->events->record(
                $locked,
                PaymentLifecycleDimension::Posting,
                $postingStatus,
                PaymentPostingStatus::Posting,
                $postedBy,
                'Payment posting started.',
            );

            $result = $this->postings->post($this->postingContext($locked), $postedBy);
            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            $locked->loadMissing(['tenant', 'organizationUnit']);
            $metadata[PaymentPostingMetadata::ISSUER_SNAPSHOT] = [
                'name' => $locked->tenant?->name ?? $locked->organizationUnit?->name,
                'organization_unit' => $locked->organizationUnit?->name,
            ];
            $refundFxReference = $this->refundFinance->post($locked, $postedBy);
            if ($refundFxReference !== null) {
                $metadata[PaymentRefundFinanceMetadata::FX_POSTING_REFERENCE] = $refundFxReference;
            }

            $locked->forceFill([
                'finance_posting_reference' => $result->journalNumber,
                'metadata' => $metadata,
                'posting_correlation_key' => 'payment:'.$locked->getKey().':post',
                'posting_status' => PaymentPostingStatus::Posted->value,
                'posted_by' => $postedBy,
                'posted_at' => now(),
                'row_version' => (int) $locked->row_version + 1,
            ])->save();
            $locked = $locked->refresh()->load('allocations');
            foreach ($locked->allocations as $allocation) {
                if ((string) ($allocation->status instanceof \BackedEnum ? $allocation->status->value : $allocation->status) !== 'active') {
                    continue;
                }

                $this->allocationFinance->post($locked, $allocation, $postedBy);
            }
            $locked = $locked->refresh();
            $this->events->record(
                $locked,
                PaymentLifecycleDimension::Posting,
                PaymentPostingStatus::Posting,
                PaymentPostingStatus::Posted,
                $postedBy,
                'Payment posted to Finance as '.$result->journalNumber.'.',
            );
            $this->synchronizeOriginalAfterRefundPosting($locked, $postedBy);

            return $locked->refresh()->load(['lines', 'allocations', 'unappliedBalance', 'lifecycleEvents']);
        });
    }

    private function postingContext(Payment $payment): PostingContext
    {
        $policy = $this->postingPolicy->resolve($payment);

        return new PostingContext(
            source: new PostingSourceData(
                sourceType: 'payment',
                sourceId: (int) $payment->getKey(),
                tenantId: (int) $payment->tenant_id,
                organizationUnitId: $payment->organization_unit_id,
                sourceModule: 'payment',
                sourceNumber: (string) $payment->payment_number,
                sourceDate: $payment->payment_date?->toDateString(),
            ),
            postingDate: $payment->payment_date?->toDateString() ?? now()->toDateString(),
            currencyId: $payment->currency_id,
            exchangeRate: (string) $payment->exchange_rate,
            lines: $this->postingLines($payment, $policy->unappliedRole),
            description: 'Payment '.$payment->payment_number,
            postingProfileCode: $policy->postingProfileCode,
        );
    }

    /** @return list<PostingLine> */
    private function postingLines(
        Payment $payment,
        PaymentPostingRole $unappliedRole,
    ): array {
        $direction = $payment->direction instanceof PaymentDirection
            ? $payment->direction
            : PaymentDirection::from((string) $payment->direction);
        $allocatedAmount = $this->math->normalize((string) $payment->allocated_amount);
        $unappliedAmount = $this->math->normalize((string) $payment->unapplied_amount);
        $totalAmount = $this->math->normalize((string) $payment->total_amount);
        if ($this->math->compare($this->math->add($allocatedAmount, $unappliedAmount), $totalAmount) !== 0) {
            throw new InvalidArgumentException('Payment allocated and unapplied amounts must equal the payment total before posting.');
        }

        $lines = [];
        if ($direction === PaymentDirection::Inbound) {
            foreach ($payment->lines as $line) {
                $lines[] = $this->cashPostingLine($payment, $line, (string) $line->amount, '0.000000');
            }
            $this->appendCounterpartyLine($lines, $payment, $totalAmount, '0.000000', $unappliedRole);

            return $this->creditCounterpartyLines($lines);
        }

        $this->appendCounterpartyLine($lines, $payment, $totalAmount, '0.000000', $unappliedRole);
        foreach ($payment->lines as $line) {
            $lines[] = $this->cashPostingLine($payment, $line, '0.000000', (string) $line->amount);
        }

        return $lines;
    }

    /**
     * Inbound counterparty amounts are credits. They are assembled as debits first so
     * the same helper can be used for outbound payments, then converted explicitly.
     *
     * @param  list<PostingLine>  $lines
     * @return list<PostingLine>
     */
    private function creditCounterpartyLines(array $lines): array
    {
        return array_map(static function (PostingLine $line): PostingLine {
            if ($line->sourceLineType !== 'payment_counterparty') {
                return $line;
            }

            return new PostingLine(
                debit: '0.000000',
                credit: $line->debit,
                description: $line->description,
                profileKey: $line->profileKey,
                sourceLineType: $line->sourceLineType,
                sourceLineId: $line->sourceLineId,
                dimensionCode: $line->dimensionCode,
                dimensions: $line->dimensions,
            );
        }, $lines);
    }

    /** @param list<PostingLine> $lines */
    private function appendCounterpartyLine(
        array &$lines,
        Payment $payment,
        string $debit,
        string $credit,
        PaymentPostingRole $role,
    ): void {
        $amount = $this->math->isZero($debit) ? $credit : $debit;
        if ($this->math->isZero($amount)) {
            return;
        }

        $lines[] = new PostingLine(
            debit: $debit,
            credit: $credit,
            description: 'Payment counterparty '.$payment->payment_number,
            profileKey: $role->value,
            sourceLineType: 'payment_counterparty',
            sourceLineId: (int) $payment->getKey(),
        );
    }

    private function cashPostingLine(Payment $payment, PaymentLine $line, string $debit, string $credit): PostingLine
    {
        return new PostingLine(
            debit: $debit,
            credit: $credit,
            description: 'Payment '.$payment->payment_number,
            profileKey: $this->cashProfileKey($line),
            sourceLineType: 'payment_line',
            sourceLineId: (int) $line->getKey(),
            dimensions: [
                'payment_method_id' => (string) $line->payment_method_id,
                'payment_method_code' => (string) $line->payment_method_code_snapshot,
            ],
        );
    }

    private function cashProfileKey(PaymentLine $line): string
    {
        return (string) $line->payment_method_type_snapshot === PaymentMethodType::Cash->value
            ? PaymentPostingRole::Cash->value
            : PaymentPostingRole::Bank->value;
    }

    private function synchronizeOriginalAfterRefundPosting(Payment $payment, ?int $actorId): void
    {
        $type = $payment->payment_type instanceof PaymentType
            ? $payment->payment_type
            : PaymentType::from((string) $payment->payment_type);
        if ($type !== PaymentType::Refund || $payment->original_payment_id === null) {
            return;
        }

        $query = Payment::query()
            ->where('tenant_id', $payment->tenant_id)
            ->whereKey((int) $payment->original_payment_id)
            ->lockForUpdate();
        $payment->organization_unit_id === null
            ? $query->whereNull('organization_unit_id')
            : $query->where('organization_unit_id', $payment->organization_unit_id);
        $original = $query->firstOrFail();

        $original = $this->balances->sync($original, 'Refund payment posted.', $actorId);
        $original->forceFill([
            'row_version' => (int) $original->row_version + 1,
        ])->save();
    }

    private function assertVersion(Payment $payment, int $expectedVersion): void
    {
        if ($expectedVersion < 1 || (int) $payment->row_version !== $expectedVersion) {
            throw new InvalidArgumentException('Payment was changed by another request. Reload it before posting.');
        }
    }

    private function documentStatus(Payment $payment): PaymentDocumentStatus
    {
        return $payment->document_status instanceof PaymentDocumentStatus
            ? $payment->document_status
            : PaymentDocumentStatus::from((string) $payment->document_status);
    }

    private function postingStatus(Payment $payment): PaymentPostingStatus
    {
        return $payment->posting_status instanceof PaymentPostingStatus
            ? $payment->posting_status
            : PaymentPostingStatus::from((string) $payment->posting_status);
    }
}
