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

use InvalidArgumentException;
use Modules\Purchase\Models\GoodsReceiptNote;
use Modules\Purchase\Models\PurchaseDebitNote;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseReturn;
use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use RuntimeException;

final class PurchaseNumberService
{
    public function __construct(private readonly GenerateSequenceNumberService $sequences) {}

    public function next(int $tenantId, string $prefix, string $table, string $column): string
    {
        $model = match ([$table, $column]) {
            ['purchase_orders', 'purchase_order_number'] => PurchaseOrder::class,
            ['goods_receipt_notes', 'grn_number'] => GoodsReceiptNote::class,
            ['purchase_returns', 'return_number'] => PurchaseReturn::class,
            ['purchase_debit_notes', 'debit_note_number'] => PurchaseDebitNote::class,
            default => throw new InvalidArgumentException('Unsupported purchase numbering scope.'),
        };

        $result = $this->sequences->execute([
            'tenant_id' => $tenantId,
            'document_type' => $table.'.'.$column,
            'prefix' => $prefix.'-',
            'padding' => 6,
            'period_type' => 'infinite',
        ],
            numberExists: static fn (string $number): bool => $model::query()
                ->withTrashed()
                ->forTenant($tenantId)
                ->where($column, $number)
                ->exists(),
            maxLength: 255,
        );

        if ($result->isFailure()) {
            throw new RuntimeException($result->errorOrFail()->message);
        }

        $payload = $result->valueOrFail();

        return (string) $payload['generated_number'];
    }
}
