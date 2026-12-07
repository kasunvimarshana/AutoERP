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

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\VehicleRental\Enums\RentalDocumentBalanceStatus as BalanceStatus;

final class RentalDocumentSettlement
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly InvoiceStatusService $statuses,
    ) {}

    public function remaining(Invoice $invoice): string
    {
        return (string) ($invoice->balance?->remaining_amount ?? $invoice->balance_due ?? '0.000000');
    }

    public function isOpenCharge(Invoice $invoice): bool
    {
        return $invoice->invoice_type !== InvoiceType::Credit
            && in_array($invoice->status->value, $this->statuses->settlementStatuses(), true)
            && $invoice->balance !== null
            && $this->math->isPositive($invoice->balance->remaining_amount);
    }

    /** @param Builder<Invoice> $query */
    public function whereOpenCharge(Builder $query, bool $includeUnposted = false): Builder
    {
        $statuses = $this->statuses->settlementStatuses();
        if ($includeUnposted) {
            $statuses = [...$statuses, InvoiceStatus::Draft, InvoiceStatus::Approved];
        }

        return $query->where('invoices.invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('invoices.status', $statuses)
            ->whereRelation('balance', 'remaining_amount', '>', 0);
    }

    public function label(Invoice $invoice, BalanceStatus $status): string
    {
        return match ($status) {
            BalanceStatus::Unposted, BalanceStatus::Cancelled => ucfirst($invoice->status->value),
            BalanceStatus::Overdue => $this->isPartial($invoice, $this->remaining($invoice))
                ? 'Overdue · partially settled' : $status->label(),
            default => $status->label(),
        };
    }

    public function status(Invoice $invoice, string $today): BalanceStatus
    {
        if (in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true)) {
            return BalanceStatus::Unposted;
        }
        if (! in_array($invoice->status->value, $this->statuses->settlementStatuses(), true)) {
            return BalanceStatus::Cancelled;
        }

        $remaining = $this->remaining($invoice);
        $partial = $this->isPartial($invoice, $remaining);
        if ($invoice->invoice_type === InvoiceType::Credit) {
            return match (true) {
                ! $this->math->isPositive($remaining) => BalanceStatus::CreditApplied,
                $partial => BalanceStatus::CreditPartiallyApplied,
                default => BalanceStatus::CreditAvailable,
            };
        }

        return match (true) {
            $this->math->isNegative($remaining) => BalanceStatus::Overpaid,
            $this->math->isZero($remaining) => BalanceStatus::Paid,
            $invoice->due_date !== null && $invoice->due_date->toDateString() < $today => BalanceStatus::Overdue,
            $partial => BalanceStatus::PartiallyPaid,
            default => BalanceStatus::Unpaid,
        };
    }

    /** @param Builder<Invoice> $query */
    public function filter(Builder $query, BalanceStatus $status, string $today): void
    {
        if ($status === BalanceStatus::Unposted) {
            $query->whereIn('invoices.status', [InvoiceStatus::Draft, InvoiceStatus::Approved]);

            return;
        }
        if ($status === BalanceStatus::Cancelled) {
            $query->whereIn('invoices.status', [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed]);

            return;
        }

        $isCredit = in_array($status, [BalanceStatus::CreditApplied, BalanceStatus::CreditAvailable, BalanceStatus::CreditPartiallyApplied], true);
        $query->whereIn('invoices.status', $this->statuses->settlementStatuses())
            ->where('invoices.invoice_type', $isCredit ? '=' : '!=', InvoiceType::Credit);

        if ($status === BalanceStatus::Overdue) {
            $query->where('invoices.due_date', '<', $today);
        } elseif (in_array($status, [BalanceStatus::Unpaid, BalanceStatus::PartiallyPaid], true)) {
            $query->where(fn (Builder $due) => $due->whereNull('invoices.due_date')->orWhere('invoices.due_date', '>=', $today));
        }

        $sign = match ($status) {
            BalanceStatus::Paid => '=',
            BalanceStatus::Overpaid => '<',
            BalanceStatus::CreditApplied => '<=',
            default => '>',
        };
        $portion = match ($status) {
            BalanceStatus::PartiallyPaid, BalanceStatus::CreditPartiallyApplied => '<',
            BalanceStatus::Unpaid, BalanceStatus::CreditAvailable => '>=',
            default => null,
        };

        $query->where(fn (Builder $amount) => $amount
            ->whereHas('balance', fn (Builder $balance) => $balance->where('remaining_amount', $sign, 0)
                ->when($portion !== null, fn (Builder $partial) => $partial->whereColumn('remaining_amount', $portion, 'invoice_total')))
            ->orWhere(fn (Builder $header) => $header->whereDoesntHave('balance')
                ->where('invoices.balance_due', $sign, 0)
                ->when($portion !== null, fn (Builder $partial) => $partial->whereColumn('invoices.balance_due', $portion, 'invoices.grand_total'))));
    }

    private function isPartial(Invoice $invoice, string $remaining): bool
    {
        return $this->math->compare($remaining, (string) ($invoice->balance?->invoice_total ?? $invoice->grand_total)) < 0;
    }
}
