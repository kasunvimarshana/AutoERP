<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Http\Requests\Concerns;

use Illuminate\Validation\Rule;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentCardBrand;

trait BuildsPaymentLines
{
    public function paymentLineRules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.payment_method_id' => ['required', 'integer', 'min:1'],
            'lines.*.reference_number' => ['nullable', 'string', 'max:150'],
            'lines.*.amount' => ['required', 'decimal:0,6', 'gt:0'],
            'lines.*.cash_received_amount' => ['nullable', 'decimal:0,6', 'gt:0'],
            'lines.*.cash_change_amount' => ['prohibited'],
            'lines.*.card_brand' => ['nullable', Rule::enum(PaymentCardBrand::class)],
            'lines.*.instrument_direction' => ['nullable', Rule::in(['received', 'issued'])],
            'lines.*.external_bank_name' => ['nullable', 'string', 'max:150'],
            'lines.*.external_bank_branch' => ['nullable', 'string', 'max:150'],
            'lines.*.instrument_number' => ['nullable', 'string', 'max:150'],
            'lines.*.instrument_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.payee_name' => ['nullable', 'string', 'max:255'],
            'lines.*.notes' => ['nullable', 'string'],
            'lines.*.cleared_amount' => ['prohibited'],
            'lines.*.status' => ['prohibited'],
            'lines.*.deposit_date' => ['prohibited'],
            'lines.*.realized_date' => ['prohibited'],
            'lines.*.clearing_date' => ['prohibited'],
            'lines.*.bounced_date' => ['prohibited'],
            'lines.*.returned_date' => ['prohibited'],
            'lines.*.cancellation_reason' => ['prohibited'],
            'lines.*.metadata' => ['prohibited'],
        ];
    }

    public function paymentLineData(): array
    {
        return array_map(static fn (array $row): PaymentLineData => new PaymentLineData(
            amount: (string) $row['amount'],
            paymentMethodId: isset($row['payment_method_id']) ? (int) $row['payment_method_id'] : null,
            referenceNumber: $row['reference_number'] ?? null,
            notes: $row['notes'] ?? null,
            instrumentDirection: $row['instrument_direction'] ?? null,
            externalBankName: $row['external_bank_name'] ?? null,
            externalBankBranch: $row['external_bank_branch'] ?? null,
            instrumentNumber: $row['instrument_number'] ?? null,
            instrumentDate: $row['instrument_date'] ?? null,
            metadata: array_filter([
                'cash_received_amount' => $row['cash_received_amount'] ?? null,
                'card_brand' => $row['card_brand'] ?? null,
                'payee_name' => $row['payee_name'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
        ), $this->input('lines'));
    }
}
