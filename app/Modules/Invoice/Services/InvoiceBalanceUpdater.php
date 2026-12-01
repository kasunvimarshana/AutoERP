<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceBalanceStatus;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceBalance;
use Modules\Invoice\Models\InvoiceCreditAllocation;

final class InvoiceBalanceUpdater
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly InvoiceBalanceCalculator $calculator,
        private readonly InvoiceStatusService $statuses,
    ) {}

    public function applyPayment(
        Invoice $invoice,
        string $amount,
        bool $allowOverpayment = false,
    ): InvoiceBalance {
        $amount = $this->assertPositive($amount, 'Payment amount');

        return $this->mutateBalance(
            $invoice,
            function (Invoice $lockedInvoice, InvoiceBalance $balance) use (
                $amount,
                $allowOverpayment,
            ): void {
                if ($lockedInvoice->invoice_type === InvoiceType::Credit) {
                    throw new InvalidArgumentException('Credit notes cannot receive payment allocations.');
                }
                if (! $allowOverpayment
                    && $this->math->compare($amount, (string) $balance->remaining_amount) > 0
                ) {
                    throw new InvalidArgumentException('Paid amount cannot exceed invoice balance.');
                }

                $balance->paid_amount = $this->math->add(
                    (string) $balance->paid_amount,
                    $amount,
                );
            },
        );
    }

    public function reversePayment(Invoice $invoice, string $amount): InvoiceBalance
    {
        $amount = $this->assertPositive($amount, 'Payment reversal amount');

        return $this->mutateBalance(
            $invoice,
            function (Invoice $lockedInvoice, InvoiceBalance $balance) use ($amount): void {
                if ($this->math->compare($amount, (string) $balance->paid_amount) > 0) {
                    throw new InvalidArgumentException(
                        'Payment reversal amount cannot exceed paid invoice amount.',
                    );
                }

                $balance->paid_amount = $this->math->sub(
                    (string) $balance->paid_amount,
                    $amount,
                );
            },
        );
    }

    public function allocateCredit(
        Invoice $invoice,
        string $creditSourceType,
        int $creditSourceId,
        string $amount,
        bool $allowOverAllocation = false,
    ): InvoiceBalance {
        $amount = $this->assertPositive($amount, 'Credit allocation amount');

        return $this->mutateBalance(
            $invoice,
            function (Invoice $lockedInvoice, InvoiceBalance $balance) use (
                $creditSourceType,
                $creditSourceId,
                $amount,
                $allowOverAllocation,
            ): void {
                if (! $allowOverAllocation
                    && $this->math->compare($amount, (string) $balance->remaining_amount) > 0
                ) {
                    throw new InvalidArgumentException(
                        'Credit allocation cannot exceed invoice balance.',
                    );
                }

                if (in_array($creditSourceType, ['credit_note', 'invoice'], true) || $creditSourceType === '') {
                    $creditNote = Invoice::query()
                        ->where('tenant_id', $lockedInvoice->tenant_id)
                        ->where('organization_unit_id', $lockedInvoice->organization_unit_id)
                        ->where('direction', $lockedInvoice->direction)
                        ->where('party_type', $lockedInvoice->party_type)
                        ->where('party_id', $lockedInvoice->party_id)
                        ->where('currency_id', $lockedInvoice->currency_id)
                        ->where('invoice_type', InvoiceType::Credit)
                        ->lockForUpdate()
                        ->find($creditSourceId);

                    if ($creditNote === null || $lockedInvoice->invoice_type === InvoiceType::Credit) {
                        throw new InvalidArgumentException('Select a credit note in the same organization, direction, party and currency as the charge document.');
                    }
                    $this->statuses->assertCanSettle($creditNote);

                    $creditBalance = $creditNote->balance()->lockForUpdate()->first();
                    if ($creditBalance === null) {
                        throw new InvalidArgumentException('Credit note does not have an active balance.');
                    }

                    if ($this->math->compare($amount, (string) $creditBalance->remaining_amount) > 0) {
                        throw new InvalidArgumentException(
                            'Credit allocation cannot exceed credit note remaining balance.',
                        );
                    }

                    $creditBalance->credit_allocated_amount = $this->math->add(
                        (string) $creditBalance->credit_allocated_amount,
                        $amount,
                    );
                    $this->syncBalance($creditNote, $creditBalance);
                }

                $this->recordCreditAllocation(
                    $lockedInvoice,
                    $balance,
                    $creditSourceType,
                    $creditSourceId,
                    $amount,
                );

                $balance->credit_allocated_amount = $this->math->add(
                    (string) $balance->credit_allocated_amount,
                    $amount,
                );
            },
        );
    }

    public function cancel(Invoice $invoice): InvoiceBalance
    {
        return DB::transaction(function () use ($invoice): InvoiceBalance {
            $lockedInvoice = $this->lockInvoice($invoice);
            $status = $lockedInvoice->status instanceof InvoiceStatus
                ? $lockedInvoice->status
                : InvoiceStatus::from((string) $lockedInvoice->status);
            if (! in_array($status, [InvoiceStatus::Cancelled, InvoiceStatus::Void], true)) {
                throw new InvalidArgumentException(
                    'Invoice balance can only be cancelled after the invoice is cancelled or void.',
                );
            }

            $balance = $lockedInvoice->balance()->lockForUpdate()->firstOrFail();
            $balance->remaining_amount = '0.000000';
            $balance->status = $status === InvoiceStatus::Void
                ? InvoiceBalanceStatus::Void->value
                : InvoiceBalanceStatus::Cancelled->value;
            $balance->save();

            $lockedInvoice->forceFill([
                'balance_due' => '0.000000',
            ])->save();

            return $balance->refresh();
        });
    }

    public function reverse(Invoice $invoice): InvoiceBalance
    {
        return DB::transaction(function () use ($invoice): InvoiceBalance {
            $lockedInvoice = $this->lockInvoice($invoice);
            $status = $lockedInvoice->status instanceof InvoiceStatus
                ? $lockedInvoice->status
                : InvoiceStatus::from((string) $lockedInvoice->status);
            if ($status !== InvoiceStatus::Reversed) {
                throw new InvalidArgumentException(
                    'Invoice balance can only be reversed after the invoice is reversed.',
                );
            }

            $balance = $lockedInvoice->balance()->lockForUpdate()->firstOrFail();
            $balance->remaining_amount = '0.000000';
            $balance->status = InvoiceBalanceStatus::Reversed->value;
            $balance->save();

            $lockedInvoice->forceFill([
                'balance_due' => '0.000000',
            ])->save();

            return $balance->refresh();
        });
    }

    /**
     * @param  Closure(Invoice, InvoiceBalance): void  $mutation
     */
    private function mutateBalance(Invoice $invoice, Closure $mutation): InvoiceBalance
    {
        return DB::transaction(function () use ($invoice, $mutation): InvoiceBalance {
            $lockedInvoice = $this->lockInvoice($invoice);
            $this->statuses->assertCanSettle($lockedInvoice);
            $balance = $lockedInvoice->balance()->lockForUpdate()->firstOrFail();
            $this->assertBalanceConservation($balance);

            $previousRemaining = (string) $balance->remaining_amount;

            $mutation($lockedInvoice, $balance);

            $synced = $this->syncBalance($lockedInvoice, $balance);
            $synced->setAttribute('previous_remaining_amount', $previousRemaining);

            return $synced;
        });
    }

    private function assertBalanceConservation(InvoiceBalance $balance): void
    {
        $expected = $this->calculator->remainingAmount(
            (string) $balance->invoice_total,
            (string) $balance->paid_amount,
            (string) $balance->credit_allocated_amount,
        );
        if ($this->math->compare($expected, (string) $balance->remaining_amount) !== 0) {
            throw new InvalidArgumentException(
                'Invoice balance is inconsistent with its persisted settlements.',
            );
        }
    }

    private function syncBalance(Invoice $invoice, InvoiceBalance $balance): InvoiceBalance
    {
        $remaining = $this->calculator->remainingAmount(
            (string) $balance->invoice_total,
            (string) $balance->paid_amount,
            (string) $balance->credit_allocated_amount,
        );

        $balance->remaining_amount = $remaining;
        $balance->status = $this->calculator
            ->status((string) $balance->invoice_total, $remaining)
            ->value;
        $balance->save();

        $invoiceStatus = $invoice->status instanceof InvoiceStatus
            ? $invoice->status
            : InvoiceStatus::from((string) $invoice->status);
        $nextInvoiceStatus = $invoiceStatus;
        $balanceStatus = $balance->status instanceof InvoiceBalanceStatus
            ? $balance->status
            : InvoiceBalanceStatus::from((string) $balance->status);

        if (in_array($balanceStatus, [InvoiceBalanceStatus::Paid, InvoiceBalanceStatus::Overpaid], true)) {
            $nextInvoiceStatus = InvoiceStatus::Paid;
        } elseif ($balanceStatus === InvoiceBalanceStatus::Partial) {
            $nextInvoiceStatus = InvoiceStatus::PartiallyPaid;
        } elseif ($balanceStatus === InvoiceBalanceStatus::Unpaid
            && in_array($invoiceStatus, [InvoiceStatus::Paid, InvoiceStatus::PartiallyPaid], true)
        ) {
            $nextInvoiceStatus = InvoiceStatus::Posted;
        }

        $invoice->forceFill([
            'paid_total' => $balance->paid_amount,
            'credit_total' => $balance->credit_allocated_amount,
            'balance_due' => $remaining,
            'status' => $nextInvoiceStatus->value,
        ])->save();

        return $balance->refresh();
    }

    private function recordCreditAllocation(
        Invoice $invoice,
        InvoiceBalance $balance,
        string $creditSourceType,
        int $creditSourceId,
        string $amount,
    ): void {
        // Preserve the exact persisted decimal values. Database SUM aggregates
        // can be coerced to a PHP float before returning to the application.
        $previouslyAllocated = $this->math->sum(InvoiceCreditAllocation::query()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('credit_source_type', $creditSourceType)
            ->where('credit_source_id', $creditSourceId)
            ->select('allocated_amount')
            ->cursor()
            ->map(static fn (InvoiceCreditAllocation $row): string => (string) $row->allocated_amount));

        InvoiceCreditAllocation::query()->create([
            'tenant_id' => $invoice->tenant_id,
            'organization_unit_id' => $invoice->organization_unit_id,
            'credit_source_type' => $creditSourceType,
            'credit_source_id' => $creditSourceId,
            'invoice_id' => $invoice->getKey(),
            'invoice_total' => $balance->invoice_total,
            'previously_allocated_amount' => $previouslyAllocated,
            'allocated_amount' => $amount,
            'remaining_invoice_balance' => $this->math->sub(
                (string) $balance->remaining_amount,
                $amount,
            ),
        ]);
    }

    private function lockInvoice(Invoice $invoice): Invoice
    {
        return Invoice::query()->lockForUpdate()->findOrFail($invoice->getKey());
    }

    private function assertPositive(string $amount, string $label): string
    {
        $amount = $this->math->normalize($amount);
        if ($this->math->isNegative($amount) || $this->math->isZero($amount)) {
            throw new InvalidArgumentException($label.' must be greater than zero.');
        }

        return $amount;
    }
}
