<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Payment\Enums\PaymentAllocationState;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentInstrumentStatus;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Models\ChequeTemplate;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentLine;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\ChequePrintService;
use Modules\Payment\Services\ChequeTemplateService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class ChequePrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_uses_immutable_payment_method_snapshot(): void
    {
        [$payment, $line, $template] = $this->fixture(PaymentDocumentStatus::Approved);

        $preview = $this->withTenantExecutionContext((int) $payment->tenant_id, fn () => app(ChequePrintService::class)->preview($payment, $line, $template));

        self::assertSame('PAY-TEST-001', $preview['payment']['payment_number']);
        self::assertSame('cheque', $preview['line']['payment_method']['method_type']);
        self::assertSame('ABC Supplier', $preview['line']['payee_name']);
        self::assertSame('12500.000000', $preview['line']['amount']);
        self::assertSame('Twelve Thousand Five Hundred Only', $preview['line']['amount_in_words']);
        self::assertSame('11/06/2026', $preview['line']['formatted_cheque_date']);
    }

    public function test_preview_formats_cheque_according_to_currency_precision(): void
    {
        // 1. JPY (0 decimals)
        [$paymentJpy, $lineJpy, $templateJpy] = $this->fixture(
            PaymentDocumentStatus::Approved,
            amount: '500.600000',
            templateMetadata: ['date_format' => 'd/m/Y', 'currency_code' => 'JPY', 'amount_prefix' => '¥', 'amount_suffix' => '***'],
        );

        $service = app(ChequePrintService::class);
        $previewJpy = $this->withTenantExecutionContext((int) $paymentJpy->tenant_id, fn () => $service->preview($paymentJpy, $lineJpy, $templateJpy));

        self::assertSame('¥501***', $previewJpy['line']['formatted_amount']);
        self::assertSame('Five Hundred One Only', $previewJpy['line']['amount_in_words']);
        self::assertSame('JPY', $previewJpy['line']['currency_code']);

        // 2. KWD (3 decimals)
        [$paymentKwd, $lineKwd, $templateKwd] = $this->fixture(
            PaymentDocumentStatus::Approved,
            amount: '1.250000',
            templateMetadata: ['date_format' => 'd/m/Y', 'currency_code' => 'KWD', 'amount_prefix' => 'KD ', 'amount_suffix' => ' /-'],
        );

        $previewKwd = $this->withTenantExecutionContext((int) $paymentKwd->tenant_id, fn () => $service->preview($paymentKwd, $lineKwd, $templateKwd));
        self::assertSame('KD 1.250 /-', $previewKwd['line']['formatted_amount']);
        self::assertSame('One and Two Hundred Fifty Fils Only', $previewKwd['line']['amount_in_words']);
        self::assertSame('KWD', $previewKwd['line']['currency_code']);
    }

    public function test_preview_wraps_long_amount_words_cleanly_into_two_lines_without_newlines(): void
    {
        [$payment, $line, $template] = $this->fixture(
            PaymentDocumentStatus::Approved,
            amount: '789654321.750000',
        );

        $preview = $this->withTenantExecutionContext((int) $payment->tenant_id, fn () => app(ChequePrintService::class)->preview($payment, $line, $template));

        self::assertStringNotContainsString("\n", $preview['line']['amount_words_line_1']);
        self::assertStringNotContainsString("\n", $preview['line']['amount_words_line_2']);
        self::assertNotEmpty($preview['line']['amount_words_line_2']);
    }

    public function test_non_approved_payment_cannot_be_printed(): void
    {
        [$payment, $line, $template] = $this->fixture(PaymentDocumentStatus::Voided);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only pending or issued cheque lines on approved outgoing payments can be printed.');

        $this->withTenantExecutionContext((int) $payment->tenant_id, fn () => app(ChequePrintService::class)->preview($payment, $line, $template));
    }

    public function test_mark_printed_creates_an_immutable_print_log(): void
    {
        [$payment, $line, $template] = $this->fixture(
            PaymentDocumentStatus::Approved,
            PaymentPostingStatus::Posted,
        );

        $this->withTenantExecutionContext((int) $payment->tenant_id, function () use ($payment, $line, $template): void {
            $template = app(ChequeTemplateService::class)->update($template, ['confirm_calibration' => true], 1);
            $service = app(ChequePrintService::class);
            $preview = $service->preview($payment, $line, $template);
            self::assertSame([], $preview['print_blockers']);
            $log = $service->markPrinted($payment, $line, $template, $preview['print_token'], printedBy: 10, notes: 'Test print confirmed');

            self::assertSame((int) $payment->getKey(), (int) $log->payment_id);
            self::assertSame((int) $line->getKey(), (int) $log->payment_line_id);
            self::assertSame('printed', (string) $log->print_status->value);
            self::assertSame('Test print confirmed', $log->notes);
            $reprint = $service->preview($payment, $line, $template);
            self::assertTrue($reprint['line']['is_reprint']);

            $this->expectException(ConflictHttpException::class);
            $service->markPrinted($payment, $line, $template, $preview['print_token'], printedBy: 10);
        });
    }

    public function test_inbound_and_terminal_cheque_lines_are_ineligible(): void
    {
        [$payment, $line] = $this->fixture(PaymentDocumentStatus::Approved);
        self::assertTrue(ChequePrintService::eligible($payment, $line));
        $payment->direction = 'inbound';
        self::assertFalse(ChequePrintService::eligible($payment, $line));
        $payment->direction = 'outbound';
        $line->status = 'cleared';
        self::assertFalse(ChequePrintService::eligible($payment, $line));
    }

    public function test_box_pitch_and_offsets_use_millimeters_and_protect_clearing_band(): void
    {
        [$payment, $line, $template] = $this->fixture(
            PaymentDocumentStatus::Approved,
            templateMetadata: ['date_letter_spacing' => 4.5, 'printer_offset_x_mm' => -1, 'clearing_band_mm' => 50],
        );
        $preview = $this->withTenantExecutionContext((int) $payment->tenant_id, fn () => app(ChequePrintService::class)->preview($payment, $line, $template));

        $fields = array_column($preview['layout']['fields'], null, 'key');
        self::assertSame(154.0, $fields['date-0']['x']);
        self::assertSame(158.5, $fields['date-1']['x']);
        self::assertContains('Amount in words does not fit above the reserved clearing band and within the page.', $preview['print_blockers']);
        self::assertArrayNotHasKey('cheque_number', $fields);
    }

    /**
     * @param  array<string, mixed>  $templateMetadata
     * @return array{0: Payment, 1: PaymentLine, 2: ChequeTemplate}
     */
    private function fixture(
        PaymentDocumentStatus $documentStatus,
        PaymentPostingStatus $postingStatus = PaymentPostingStatus::NotPosted,
        string $amount = '12500.000000',
        array $templateMetadata = ['date_format' => 'd/m/Y', 'currency_code' => 'LKR'],
    ): array {
        $tenantId = $this->tenantId();

        return $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $documentStatus, $postingStatus, $amount, $templateMetadata): array {
            $method = PaymentMethod::query()->create([
                'tenant_id' => $tenantId,
                'code' => 'CHQ-'.Str::upper(Str::random(6)),
                'name' => 'Cheque',
                'method_type' => PaymentMethodType::Cheque->value,
                'direction_allowed' => 'outbound',
                'requires_reference' => true,
                'requires_instrument_details' => true,
                'is_active' => true,
            ]);
            $payment = new Payment;
            $payment->forceFill([
                'tenant_id' => $tenantId,
                'payment_number' => 'PAY-TEST-001',
                'payment_type' => 'supplier_payment',
                'direction' => 'outbound',
                'document_status' => $documentStatus->value,
                'allocation_status' => PaymentAllocationState::Unallocated->value,
                'posting_status' => $postingStatus->value,
                'instrument_status' => PaymentInstrumentStatus::Pending->value,
                'payment_date' => '2026-06-11',
                'reference_number' => 'CHQ-1001',
                'cheque_number' => '1001',
                'cheque_date' => '2026-06-11',
                'currency_code_snapshot' => $templateMetadata['currency_code'] ?? 'LKR',
                'payee_name' => 'ABC Supplier',
                'total_amount' => $amount,
                'allocated_amount' => '0.000000',
                'unapplied_amount' => $amount,
                'refunded_amount' => '0.000000',
            ]);
            $payment->save();
            $line = new PaymentLine;
            $line->forceFill([
                'tenant_id' => $tenantId,
                'payment_id' => $payment->getKey(),
                'line_number' => 1,
                'payment_method_id' => $method->getKey(),
                'payment_method_code_snapshot' => (string) $method->code,
                'payment_method_name_snapshot' => (string) $method->name,
                'payment_method_type_snapshot' => PaymentMethodType::Cheque->value,
                'requires_reference_snapshot' => true,
                'requires_instrument_details_snapshot' => true,
                'reference_number' => 'CHQ-1001',
                'instrument_direction' => 'issued',
                'instrument_number' => '1001',
                'instrument_date' => '2026-06-11',
                'amount' => $amount,
                'cleared_amount' => '0.000000',
                'status' => 'pending',
            ]);
            $line->save();
            $template = ChequeTemplate::query()->create([
                'tenant_id' => $tenantId,
                'bank_name' => 'Example Bank',
                'template_name' => 'Default Bank Cheque',
                'page_width_mm' => '210.000',
                'page_height_mm' => '99.000',
                'date_x_mm' => '155.000',
                'date_y_mm' => '12.000',
                'payee_x_mm' => '25.000',
                'payee_y_mm' => '34.000',
                'amount_x_mm' => '160.000',
                'amount_y_mm' => '45.000',
                'amount_words_x_mm' => '25.000',
                'amount_words_y_mm' => '55.000',
                'cheque_number_x_mm' => '15.000',
                'cheque_number_y_mm' => '12.000',
                'font_size' => '12.00',
                'font_family' => 'Arial',
                'is_default' => true,
                'is_active' => true,
                'metadata' => $templateMetadata,
            ]);

            return [$payment->refresh(), $line->refresh(), $template->refresh()];
        });
    }

    private function tenantId(): int
    {
        $suffix = Str::upper(Str::random(8));

        return (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-CHQ-'.$suffix,
            'name' => 'Cheque Tenant '.$suffix,
            'slug' => 'cheque-tenant-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
