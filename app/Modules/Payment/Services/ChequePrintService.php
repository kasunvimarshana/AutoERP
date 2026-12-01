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

use Carbon\CarbonInterface;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Payment\Enums\ChequePrintStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentInstrumentStatus;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Http\Resources\ChequeTemplateResource;
use Modules\Payment\Models\ChequePrintLog;
use Modules\Payment\Models\ChequeTemplate;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentLine;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ChequePrintService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly AmountInWordsService $amountInWords,
        private readonly ChequeLayout $layout,
    ) {}

    public function preview(Payment $payment, PaymentLine $line, ChequeTemplate $template): array
    {
        $this->assertPrintable($payment, $line, $template);
        $chequeDate = $line->instrument_date ?? $payment->cheque_date ?? $payment->payment_date;
        $dateFormat = (string) ($template->metadata['date_format'] ?? 'd/m/Y');
        $dateFormat = in_array($dateFormat, ChequeLayout::DATE_FORMATS, true) ? $dateFormat : 'd/m/Y';
        $formattedDate = $chequeDate instanceof CarbonInterface ? $chequeDate->format($dateFormat) : (string) $chequeDate;
        $amount = (string) $line->amount;
        $payeeName = $this->payee($payment, $line);

        $tMeta = is_array($template->metadata) ? $template->metadata : [];
        $prefix = (string) ($tMeta['amount_prefix'] ?? '**');
        $suffix = (string) ($tMeta['amount_suffix'] ?? '**');
        $payment->loadMissing('currency');
        $paymentCurrency = $payment->currency_code_snapshot ?? $payment->currency?->code;
        $currencyCode = strtoupper((string) ($paymentCurrency ?? $tMeta['currency_code'] ?? 'LKR'));
        $decimalPlaces = (int) ($payment->currency?->decimal_places ?? $this->amountInWords->decimalPlaces($currencyCode));

        $roundedAmount = $this->math->round($amount, $decimalPlaces);
        $formattedAmount = $prefix.$this->math->format($roundedAmount, $decimalPlaces).$suffix;

        $amountWords = $this->amountInWords->convert($amount, $currencyCode, $decimalPlaces);
        if (($tMeta['amount_words_case'] ?? 'title') === 'upper') {
            $amountWords = mb_strtoupper($amountWords);
        }

        $rawDigits = preg_replace('/\D/', '', $formattedDate) ?? '';
        $dateDigits = str_split($rawDigits);

        $crossingType = (string) ($tMeta['crossing_type'] ?? 'none');
        $crossingText = match ($crossingType) {
            'ac_payee' => 'A/C PAYEE ONLY',
            'not_negotiable' => 'NOT NEGOTIABLE',
            default => null,
        };

        $signatoryText = isset($tMeta['signatory_text']) && trim((string) $tMeta['signatory_text']) !== ''
            ? (string) $tMeta['signatory_text']
            : null;
        $signatoryX = isset($tMeta['signatory_x_mm']) ? (float) $tMeta['signatory_x_mm'] : null;
        $signatoryY = isset($tMeta['signatory_y_mm']) ? (float) $tMeta['signatory_y_mm'] : null;

        $printerOffsetX = (float) ($tMeta['printer_offset_x_mm'] ?? 0);
        $printerOffsetY = (float) ($tMeta['printer_offset_y_mm'] ?? 0);

        $logs = $payment->chequePrintLogs()
            ->where('payment_line_id', $line->getKey())
            ->where('print_status', ChequePrintStatus::Printed->value);
        $printCount = (clone $logs)->count();
        $lastPrintedLog = $printCount > 0
            ? $logs
                ->with('printedBy')
                ->latest('printed_at')->latest('id')
                ->first()
            : null;

        $preview = [
            'payment' => [
                'id' => (int) $payment->getKey(),
                'payment_number' => (string) $payment->payment_number,
                'document_status' => $this->documentStatus($payment)->value,
                'payment_type' => $payment->payment_type instanceof \BackedEnum ? $payment->payment_type->value : (string) $payment->payment_type,
            ],
            'line' => [
                'id' => (int) $line->getKey(),
                'payment_method' => [
                    'code' => $line->payment_method_code_snapshot,
                    'name' => $line->payment_method_name_snapshot,
                    'method_type' => $line->payment_method_type_snapshot,
                ],
                'payee_name' => $payeeName,
                'amount' => $amount,
                'formatted_amount' => $formattedAmount,
                'amount_prefix' => $prefix,
                'amount_suffix' => $suffix,
                'amount_in_words' => $amountWords,
                'cheque_number' => $this->chequeNumber($payment, $line),
                'cheque_date' => $chequeDate instanceof CarbonInterface ? $chequeDate->toDateString() : $chequeDate,
                'formatted_cheque_date' => $formattedDate,
                'date_digits' => $dateDigits,
                'currency_code' => $currencyCode,
                'crossing_type' => $crossingType,
                'crossing_text' => $crossingText,
                'show_bearer_strike' => (bool) ($tMeta['bearer_strike_through'] ?? false),
                'memo_text' => (string) $payment->payment_number,
                'external_bank_name' => $line->external_bank_name,
                'external_bank_branch' => $line->external_bank_branch,
                'signatory_text' => $signatoryText,
                'signatory_x_mm' => $signatoryX,
                'signatory_y_mm' => $signatoryY,
                'printer_offset_x_mm' => $printerOffsetX,
                'printer_offset_y_mm' => $printerOffsetY,
                'print_count' => $printCount,
                'last_printed_at' => $lastPrintedLog?->printed_at?->toIso8601String(),
                'last_printed_by' => $lastPrintedLog?->printed_by,
                'last_printed_by_name' => $lastPrintedLog?->relationLoaded('printedBy') && $lastPrintedLog->printedBy ? (string) ($lastPrintedLog->printedBy->name ?? $lastPrintedLog->printedBy->email ?? '') : null,
                'is_reprint' => $printCount > 0 || $line->status === PaymentInstrumentStatus::Issued->value,
            ],
            'template' => (new ChequeTemplateResource($template))->resolve(),
        ];
        $preview['layout'] = $this->layout->compose($template, $preview['line']);
        $fields = array_column($preview['layout']['fields'], 'text', 'key');
        $preview['line']['amount_words_line_1'] = $fields['words-0'] ?? '';
        $preview['line']['amount_words_line_2'] = $fields['words-1'] ?? '';
        $blockers = $preview['layout']['errors'];
        if (! ChequeLayout::calibrated($template)) {
            $blockers[] = 'Calibrate this template against the bank cheque and printer before printing.';
        }
        if ($line->instrument_date === null && $payment->cheque_date === null) {
            $blockers[] = 'The cheque requires a recorded instrument date.';
        }
        if ($payment->lines()->whereKeyNot($line->getKey())
            ->where('payment_method_type_snapshot', PaymentMethodType::Cheque->value)
            ->where('instrument_number', $preview['line']['cheque_number'])
            ->where(fn ($query) => $query->where('external_bank_name', $line->external_bank_name)->orWhereNull('external_bank_name'))
            ->exists()) {
            $blockers[] = 'Another cheque line uses the same leaf number for this bank. Review the payment before printing.';
        }
        if ($paymentCurrency === null) {
            $blockers[] = 'The payment does not record a currency for this cheque.';
        } elseif (filled($tMeta['currency_code'] ?? null) && strtoupper($tMeta['currency_code']) !== $currencyCode) {
            $blockers[] = 'The payment currency differs from the cheque template currency.';
        }
        if ($this->math->compare($amount, $roundedAmount) !== 0) {
            $blockers[] = 'The payment amount exceeds the currency precision. Print requires the exact recorded amount.';
        }
        $preview['print_blockers'] = $blockers;
        $preview['print_token'] = hash('sha256', json_encode([
            $payment->getKey(), $payment->row_version, $line->getKey(), $line->row_version, $line->status,
            $template->getKey(), $template->row_version, ChequeLayout::fingerprint($template), $lastPrintedLog?->getKey(),
            $printCount, $preview['layout']['fields'], $preview['line']['cheque_number'],
        ], JSON_THROW_ON_ERROR));

        return $preview;
    }

    public function markPrinted(
        Payment $payment,
        PaymentLine $line,
        ChequeTemplate $template,
        string $token,
        ?int $printedBy = null,
        ?string $notes = null,
    ): ChequePrintLog {
        return $payment->getConnection()->transaction(function () use ($payment, $line, $template, $token, $printedBy, $notes): ChequePrintLog {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $line = $payment->lines()->lockForUpdate()->findOrFail($line->getKey());
            $template = ChequeTemplate::query()->lockForUpdate()->findOrFail($template->getKey());
            $preview = $this->preview($payment, $line, $template);
            $this->assertOutputAllowed($preview, $token, filled($notes));

            return $payment->chequePrintLogs()->create([
                'tenant_id' => $payment->tenant_id,
                'organization_unit_id' => $payment->organization_unit_id,
                'payment_line_id' => $line->getKey(),
                'cheque_template_id' => $template->getKey(),
                'printed_by' => $printedBy,
                'printed_at' => now(),
                'print_status' => ChequePrintStatus::Printed->value,
                'notes' => $notes,
            ]);
        }, 3);
    }

    public function assertOutputAllowed(array $preview, string $token, bool $acknowledged): void
    {
        if (! hash_equals($preview['print_token'], $token)) {
            throw new ConflictHttpException('The cheque, template or print history changed. Reload the preview before continuing.');
        }
        if ($preview['print_blockers'] !== []) {
            throw new InvalidArgumentException(implode(' ', $preview['print_blockers']));
        }
        if ($preview['line']['is_reprint'] && ! $acknowledged) {
            throw new InvalidArgumentException('Confirm the reprint and record a reason before continuing.');
        }
    }

    public static function eligible(Payment $payment, PaymentLine $line): bool
    {
        return $payment->document_status === PaymentDocumentStatus::Approved
            && $payment->direction === PaymentDirection::Outbound
            && $line->payment_method_type_snapshot === PaymentMethodType::Cheque->value
            && in_array($line->instrument_direction, [null, 'issued'], true)
            && in_array($line->status, [PaymentInstrumentStatus::Pending->value, PaymentInstrumentStatus::Issued->value], true);
    }

    private function assertPrintable(Payment $payment, PaymentLine $line, ChequeTemplate $template): void
    {
        if ((int) $line->payment_id !== (int) $payment->getKey()
            || $line->tenant_id !== $payment->tenant_id
            || $line->organization_unit_id !== $payment->organization_unit_id) {
            throw new InvalidArgumentException('Cheque line must belong to the selected payment.');
        }
        if ((int) $payment->tenant_id !== (int) $template->tenant_id
            || ($template->organization_unit_id !== null
                && $payment->organization_unit_id !== $template->organization_unit_id)) {
            throw new InvalidArgumentException('Cheque template scope must match the payment scope.');
        }
        if (! (bool) $template->is_active) {
            throw new InvalidArgumentException('Cheque template must be active.');
        }
        if (! self::eligible($payment, $line)) {
            throw new InvalidArgumentException('Only pending or issued cheque lines on approved outgoing payments can be printed.');
        }

        if ($this->payee($payment, $line) === '') {
            throw new InvalidArgumentException('Cheque line requires a payee name.');
        }
        if ($this->chequeNumber($payment, $line) === '') {
            throw new InvalidArgumentException('Cheque line requires an instrument number.');
        }
        if ($this->math->compare((string) $line->amount, '0.000000') <= 0) {
            throw new InvalidArgumentException('Cheque line amount must be greater than zero.');
        }
    }

    private function payee(Payment $payment, PaymentLine $line): string
    {
        foreach ([$line->metadata['payee_name'] ?? null, $payment->payee_name, $payment->party_name_snapshot] as $name) {
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        return '';
    }

    private function chequeNumber(Payment $payment, PaymentLine $line): string
    {
        if (filled($line->instrument_number)) {
            return trim($line->instrument_number);
        }

        if (filled($payment->cheque_number) && $payment->lines()->where('payment_method_type_snapshot', PaymentMethodType::Cheque->value)->count() === 1) {
            return trim($payment->cheque_number);
        }

        return '';
    }

    private function documentStatus(Payment $payment): PaymentDocumentStatus
    {
        return $payment->document_status instanceof PaymentDocumentStatus
            ? $payment->document_status
            : PaymentDocumentStatus::from((string) $payment->document_status);
    }
}
