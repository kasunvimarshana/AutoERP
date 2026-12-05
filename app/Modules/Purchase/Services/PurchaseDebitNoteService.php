<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceBalanceService;
use Modules\Purchase\DTOs\CreatePurchaseDebitNoteData;
use Modules\Purchase\Enums\PurchaseDebitNoteStatus;
use Modules\Purchase\Models\GoodsReceiptNote;
use Modules\Purchase\Models\PurchaseDebitNote;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseReturn;
use Modules\Purchase\Services\Concerns\AssertsPurchaseExpectedVersion;
use Modules\Purchase\Validators\PurchaseValidationService;

final class PurchaseDebitNoteService
{
    use AssertsPurchaseExpectedVersion;

    public const SOURCE_PURCHASE_RETURN = 'purchase_return';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly PurchaseNumberService $numbers,
        private readonly PurchaseValidationService $validator,
        private readonly InvoiceBalanceService $invoiceBalances,
    ) {}

    public function create(CreatePurchaseDebitNoteData $data): PurchaseDebitNote
    {
        $amount = $this->math->normalize($data->amount);
        if ($this->math->isZero($amount) || $this->math->isNegative($amount)) {
            throw new InvalidArgumentException('Purchase debit note amount must be greater than zero.');
        }
        if ($data->supplierId === null) {
            throw new InvalidArgumentException('Purchase debit note supplier is required.');
        }
        if ($data->supplierType !== null && $data->supplierType !== InvoicePartyType::Supplier->value) {
            throw new InvalidArgumentException('Purchase debit notes must reference a supplier party.');
        }
        if (trim((string) $data->reason) === '') {
            throw new InvalidArgumentException('Purchase debit note reason is required.');
        }

        $this->validator->supplier($data->tenantId, $data->organizationUnitId, $data->supplierId, 'supplier_id');
        $sourceReturn = $this->assertSourceContract($data);
        $currencyId = $this->resolveCurrencyId($data, $sourceReturn);

        return DB::transaction(fn (): PurchaseDebitNote => PurchaseDebitNote::query()->create([
            'tenant_id' => $data->tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'supplier_type' => InvoicePartyType::Supplier->value,
            'supplier_id' => $data->supplierId,
            'currency_id' => $currencyId,
            'purchase_return_id' => $data->purchaseReturnId,
            'source_type' => $data->sourceType,
            'source_id' => $data->sourceId,
            'debit_note_number' => $data->debitNoteNumber ?? $this->numbers->next($data->tenantId, 'PDN', 'purchase_debit_notes', 'debit_note_number'),
            'debit_note_date' => $data->debitNoteDate,
            'status' => PurchaseDebitNoteStatus::Draft,
            'amount' => $amount,
            'allocated_amount' => '0.000000',
            'remaining_amount' => $amount,
            'reason' => $data->reason,
        ]));
    }

    private function assertSourceContract(CreatePurchaseDebitNoteData $data): ?PurchaseReturn
    {
        if ($data->purchaseReturnId === null) {
            if ($data->sourceType !== null || $data->sourceId !== null) {
                throw new InvalidArgumentException('Manual purchase debit notes cannot carry arbitrary source references.');
            }

            return null;
        }

        if ($data->sourceType !== self::SOURCE_PURCHASE_RETURN || $data->sourceId !== $data->purchaseReturnId) {
            throw new InvalidArgumentException('Purchase return debit notes must reference their owning purchase return.');
        }

        $purchaseReturn = PurchaseReturn::query()->findOrFail($data->purchaseReturnId);
        $returnOrganizationUnitId = $purchaseReturn->organization_unit_id === null
            ? null
            : (int) $purchaseReturn->organization_unit_id;

        if ((int) $purchaseReturn->tenant_id !== $data->tenantId
            || $returnOrganizationUnitId !== $data->organizationUnitId
            || (int) $purchaseReturn->supplier_id !== $data->supplierId
            || (string) $purchaseReturn->supplier_type !== InvoicePartyType::Supplier->value
        ) {
            throw new InvalidArgumentException('Purchase debit note source return is outside the debit note scope.');
        }

        // A purchase return owns a single debit note, including one retained as
        // historical evidence after soft deletion. The database unique constraint
        // is authoritative for concurrent creators.
        if (PurchaseDebitNote::withTrashed()
            ->where('tenant_id', $data->tenantId)
            ->where('purchase_return_id', $data->purchaseReturnId)
            ->exists()
        ) {
            throw new InvalidArgumentException('Purchase return already has a debit note.');
        }

        if ($purchaseReturn->return_date !== null && $data->debitNoteDate < $purchaseReturn->return_date->toDateString()) {
            throw new InvalidArgumentException('Purchase debit note date cannot be before the purchase return date.');
        }

        return $purchaseReturn;
    }

    /**
     * Manual notes require explicit currency. A referenced return can only inherit
     * currency from a provable purchase order, never a tenant default or invoice.
     * Returns without monetary provenance remain reviewable but unallocatable.
     */
    private function resolveCurrencyId(CreatePurchaseDebitNoteData $data, ?PurchaseReturn $purchaseReturn): ?int
    {
        if ($purchaseReturn === null) {
            if ($data->currencyId === null) {
                throw new InvalidArgumentException('Currency is required for manual purchase debit notes.');
            }

            $this->validator->currency($data->tenantId, $data->organizationUnitId, $data->currencyId);

            return $data->currencyId;
        }

        if ($data->currencyId !== null) {
            throw new InvalidArgumentException('Purchase return debit note currency is determined by the source.');
        }
        $returnCurrencyId = $purchaseReturn->currency_id === null
            ? null
            : (int) $purchaseReturn->currency_id;
        if ((string) $purchaseReturn->source_type !== 'goods_receipt_note') {
            return $returnCurrencyId;
        }
        if ($purchaseReturn->source_id === null) {
            throw new InvalidArgumentException('Referenced purchase return has no source receipt.');
        }

        // Validate the entire referenced source chain even when the return
        // already has a currency. A stored currency must not conceal a foreign
        // supplier/organization receipt or a conflicting purchase order.
        $receipt = GoodsReceiptNote::query()->findOrFail((int) $purchaseReturn->source_id);
        if ((int) $receipt->tenant_id !== $data->tenantId
            || $receipt->organization_unit_id !== $data->organizationUnitId
            || (int) $receipt->supplier_id !== $data->supplierId
        ) {
            throw new InvalidArgumentException('Purchase debit note source receipt is outside the return scope.');
        }
        if ($receipt->purchase_order_id === null) {
            return $returnCurrencyId;
        }

        $order = PurchaseOrder::query()->findOrFail((int) $receipt->purchase_order_id);
        if ((int) $order->tenant_id !== $data->tenantId
            || $order->organization_unit_id !== $data->organizationUnitId
            || (int) $order->supplier_id !== $data->supplierId
        ) {
            throw new InvalidArgumentException('Purchase debit note source order is outside the return scope.');
        }

        $orderCurrencyId = $order->currency_id === null ? null : (int) $order->currency_id;
        if ($returnCurrencyId !== null && $orderCurrencyId !== null
            && $returnCurrencyId !== $orderCurrencyId
        ) {
            throw new InvalidArgumentException('Purchase return currency conflicts with its source purchase order.');
        }

        return $returnCurrencyId ?? $orderCurrencyId;
    }

    public function approve(PurchaseDebitNote $note, ?int $approvedBy = null, ?int $expectedVersion = null): PurchaseDebitNote
    {
        return DB::transaction(function () use ($note, $approvedBy, $expectedVersion): PurchaseDebitNote {
            $lockedNote = PurchaseDebitNote::query()
                ->lockForUpdate()
                ->findOrFail($note->getKey());
            $this->assertExpectedVersion($lockedNote, $expectedVersion);

            if ($lockedNote->status !== PurchaseDebitNoteStatus::Draft) {
                throw new InvalidArgumentException('Only draft purchase debit notes can be approved.');
            }

            $lockedNote->status = PurchaseDebitNoteStatus::Approved;
            $lockedNote->approved_by = $approvedBy;
            $lockedNote->approved_at = now();
            $lockedNote->save();

            return $lockedNote->refresh();
        });
    }

    public function post(PurchaseDebitNote $note, ?int $expectedVersion = null): PurchaseDebitNote
    {
        return DB::transaction(function () use ($note, $expectedVersion): PurchaseDebitNote {
            $lockedNote = PurchaseDebitNote::query()
                ->lockForUpdate()
                ->findOrFail($note->getKey());
            $this->assertExpectedVersion($lockedNote, $expectedVersion);

            if ($lockedNote->status !== PurchaseDebitNoteStatus::Approved) {
                throw new InvalidArgumentException('Only approved purchase debit notes can be posted.');
            }

            $lockedNote->status = PurchaseDebitNoteStatus::Posted;
            $lockedNote->save();

            return $lockedNote->refresh();
        });
    }

    public function allocate(
        PurchaseDebitNote $note,
        Invoice $invoice,
        string $amount,
        ?int $expectedVersion = null,
    ): PurchaseDebitNote {
        $amount = $this->math->normalize($amount);

        return DB::transaction(function () use ($note, $invoice, $amount, $expectedVersion): PurchaseDebitNote {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());
            $lockedNote = PurchaseDebitNote::query()
                ->lockForUpdate()
                ->findOrFail($note->getKey());
            $this->assertExpectedVersion($lockedNote, $expectedVersion);
            $this->assertAllocationScope($lockedNote, $lockedInvoice);
            if (! in_array($lockedNote->status, [
                PurchaseDebitNoteStatus::Posted,
            ], true)) {
                throw new InvalidArgumentException(
                    'Only posted purchase debit notes can be allocated.',
                );
            }
            if ($this->math->compare($amount, '0.000000') <= 0) {
                throw new InvalidArgumentException('Debit allocation amount must be greater than zero.');
            }
            $this->assertAllocationBalanceIntegrity($lockedNote);
            if ($this->math->compare($amount, (string) $lockedNote->remaining_amount) > 0) {
                throw new InvalidArgumentException(
                    'Debit allocation cannot exceed purchase debit note remaining amount.',
                );
            }

            $this->invoiceBalances->allocateCredit(
                $lockedInvoice,
                'purchase_debit_note',
                (int) $lockedNote->getKey(),
                $amount,
            );
            $lockedNote->allocated_amount = $this->math->add(
                (string) $lockedNote->allocated_amount,
                $amount,
            );
            $lockedNote->remaining_amount = $this->math->sub(
                (string) $lockedNote->amount,
                (string) $lockedNote->allocated_amount,
            );
            $lockedNote->status = PurchaseDebitNoteStatus::Posted;
            $lockedNote->save();

            return $lockedNote->refresh();
        });
    }

    private function assertAllocationBalanceIntegrity(PurchaseDebitNote $note): void
    {
        $faceValue = $this->math->normalize((string) $note->amount);
        $allocated = $this->math->normalize((string) $note->allocated_amount);
        $remaining = $this->math->normalize((string) $note->remaining_amount);

        if ($this->math->isNegative($faceValue) || $this->math->isZero($faceValue)
            || $this->math->isNegative($allocated)
            || $this->math->isNegative($remaining)
            || $this->math->compare($this->math->add($allocated, $remaining), $faceValue) !== 0
        ) {
            throw new InvalidArgumentException('Purchase debit note allocation balances are inconsistent.');
        }
    }

    private function assertAllocationScope(PurchaseDebitNote $note, Invoice $invoice): void
    {
        $invoiceStatus = $invoice->status instanceof InvoiceStatus
            ? $invoice->status
            : InvoiceStatus::from((string) $invoice->status);
        $noteOrganizationUnitId = $note->organization_unit_id === null
            ? null
            : (int) $note->organization_unit_id;
        $invoiceOrganizationUnitId = $invoice->organization_unit_id === null
            ? null
            : (int) $invoice->organization_unit_id;

        if ((int) $note->tenant_id !== (int) $invoice->tenant_id
            || $noteOrganizationUnitId !== $invoiceOrganizationUnitId
        ) {
            throw new InvalidArgumentException('Purchase debit note and invoice scope does not match.');
        }

        if ((int) $note->supplier_id !== (int) $invoice->party_id
            || (string) $invoice->party_type !== InvoicePartyType::Supplier->value
        ) {
            throw new InvalidArgumentException('Purchase debit note and invoice supplier does not match.');
        }

        if ($invoice->direction !== InvoiceDirection::Inbound) {
            throw new InvalidArgumentException('Purchase debit notes can only be allocated to inbound supplier invoices.');
        }
        if ($note->supplier_type !== InvoicePartyType::Supplier->value) {
            throw new InvalidArgumentException('Purchase debit note supplier type does not match the invoice party.');
        }

        if (! in_array($invoiceStatus, [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid], true)) {
            throw new InvalidArgumentException('Purchase debit notes can only be allocated to posted supplier invoices.');
        }

        if ($note->currency_id === null || $invoice->currency_id === null) {
            throw new InvalidArgumentException('Purchase debit note and supplier invoice must have verified currencies before allocation.');
        }
        if ((int) $note->currency_id !== (int) $invoice->currency_id) {
            throw new InvalidArgumentException('Purchase debit note currency must match supplier invoice currency.');
        }
    }
}
