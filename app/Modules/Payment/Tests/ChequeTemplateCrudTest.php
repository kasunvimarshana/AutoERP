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
use LogicException;
use Modules\Payment\Database\Seeders\PaymentSeeder;
use Modules\Payment\Enums\PaymentAllocationState;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentInstrumentStatus;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Models\ChequePrintLog;
use Modules\Payment\Models\ChequeTemplate;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentLine;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\ChequeLayout;
use Modules\User\Constants\UserGuard;
use Modules\User\Constants\UserSystemRole;
use Modules\User\Models\UserModel;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class ChequeTemplateCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_create_cheque_template_via_api(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $payload = [
            'tenant_id' => $tenantId,
            'template_name' => 'Commercial Bank Standard Cheque',
            'bank_name' => 'Commercial Bank of Ceylon',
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
            'metadata' => [
                'date_format' => 'd/m/Y',
                'crossing_type' => 'ac_payee',
                'amount_prefix' => '**',
                'amount_suffix' => '**',
            ],
        ];

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->postJson('api/v1/payments/cheque-templates', $payload));

        $response->assertCreated();
        $response->assertJsonPath('data.template_name', 'Commercial Bank Standard Cheque');
        $response->assertJsonPath('data.bank_name', 'Commercial Bank of Ceylon');
        $response->assertJsonPath('data.row_version', 1);
        $response->assertJsonPath('data.is_default', true);
        $response->assertJsonPath('data.can_delete', false);

        $this->assertDatabaseHas('cheque_templates', [
            'tenant_id' => $tenantId,
            'template_name' => 'Commercial Bank Standard Cheque',
            'row_version' => 1,
            'is_default' => true,
        ]);
    }

    public function test_spatial_bounds_validation_rejects_coordinates_exceeding_page(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $payload = [
            'tenant_id' => $tenantId,
            'template_name' => 'Off Page Cheque',
            'page_width_mm' => '200.000',
            'page_height_mm' => '90.000',
            'date_x_mm' => '250.000',
            'date_y_mm' => '10.000',
            'payee_x_mm' => '20.000',
            'payee_y_mm' => '120.000',
            'amount_x_mm' => '150.000',
            'amount_y_mm' => '40.000',
            'amount_words_x_mm' => '20.000',
            'amount_words_y_mm' => '50.000',
            'font_size' => '12.00',
            'metadata' => [
                'crossing_x_mm' => 220.0,
                'amount_words_line_2_y_mm' => 95.0,
            ],
        ];

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->postJson('api/v1/payments/cheque-templates', $payload));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([
            'date_x_mm',
            'payee_y_mm',
            'metadata.crossing_x_mm',
            'metadata.amount_words_line_2_y_mm',
        ]);
    }

    public function test_unsaved_layout_sample_uses_calibration_fields_without_writing_a_template(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);
        $payload = [
            'tenant_id' => $tenantId,
            'page_width_mm' => '210',
            'page_height_mm' => '99',
            'date_x_mm' => '155',
            'date_y_mm' => '12',
            'payee_x_mm' => '0',
            'payee_y_mm' => '34',
            'amount_x_mm' => '160',
            'amount_y_mm' => '45',
            'amount_words_x_mm' => '25',
            'amount_words_y_mm' => '55',
            'font_size' => '12',
            'font_family' => 'dejavu serif',
            'metadata' => [
                'date_format' => 'Ymd',
                'date_letter_spacing' => 4,
                'currency_code' => 'JPY',
                'amount_prefix' => '',
                'amount_suffix' => '',
                'not_a_layout_setting' => true,
                'crossing_type' => 'not_negotiable',
                'crossing_x_mm' => 0,
                'crossing_y_mm' => 0,
                'printer_offset_x_mm' => 2,
                'printer_offset_y_mm' => 1,
                'amount_words_width_mm' => 88,
                'memo_x_mm' => 5,
                'memo_y_mm' => 78,
            ],
        ];
        $base = '/api/v1/payments/cheque-templates';

        $this->withTenantExecutionContext($tenantId, function () use ($payload, $base): void {
            $response = $this->postJson("$base/sample", $payload)
                ->assertOk()
                ->assertJsonPath('data.font', 'DejaVu Serif')
                ->assertJsonPath('data.width', 210)
                ->assertJsonPath('data.errors', []);
            $fields = collect($response->json('data.fields'))->keyBy('key');
            $this->assertEquals(2, $fields['payee']['x']);
            $this->assertEquals(2, $fields['crossing']['x']);
            $this->assertEquals(1, $fields['crossing']['y']);
            $this->assertSame('NOT NEGOTIABLE', $fields['crossing']['text']);
            $this->assertSame('123,457', $fields['amount']['text']);
            $this->assertSame('20301128', $fields->filter(fn (array $field) => str_starts_with($field['key'], 'date-'))->implode('text', ''));
            $this->assertEquals(161, $fields['date-1']['x']);
            $this->assertArrayHasKey('words-1', $fields->all());
            $this->assertArrayNotHasKey('cheque_number', $fields->all());
            $this->assertSame('CALIBRATION', $fields['memo']['text']);
            $this->assertDatabaseCount('cheque_templates', 0);

            $created = $this->postJson($base, [...$payload, 'template_name' => 'Preview parity', 'bank_name' => 'Test Bank'])->assertCreated();
            $this->assertSame('', $created->json('data.metadata.amount_prefix'));
            $id = $created->json('data.id');
            $saved = ChequeTemplate::query()->findOrFail($id);
            $this->assertEquals($response->json('data'), app(ChequeLayout::class)->calibrationSample($saved));
            $this->get("$base/$id/calibration?tenant_id={$payload['tenant_id']}&expected_version=2")->assertConflict();
            $this->get("$base/$id/calibration?tenant_id={$payload['tenant_id']}&expected_version=1")->assertOk()->assertDownload('cheque-calibration.pdf');

            $this->postJson("$base/sample", [...$payload, 'metadata' => ['memo_x_mm' => 0]])
                ->assertUnprocessable()->assertJsonValidationErrors('metadata.memo_y_mm');
            $invalidLayout = $this->postJson("$base/sample", [...$payload, 'metadata' => ['clearing_band_mm' => 50]])->assertOk();
            $this->assertContains('Amount in words does not fit above the reserved clearing band and within the page.', $invalidLayout->json('data.errors'));
        });
    }

    public function test_cheque_template_rejects_invalid_font_family(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $payload = [
            'tenant_id' => $tenantId,
            'template_name' => 'CSS Injection Cheque',
            'page_width_mm' => '200.000',
            'page_height_mm' => '90.000',
            'date_x_mm' => '150.000',
            'date_y_mm' => '10.000',
            'payee_x_mm' => '20.000',
            'payee_y_mm' => '30.000',
            'amount_x_mm' => '150.000',
            'amount_y_mm' => '40.000',
            'amount_words_x_mm' => '20.000',
            'amount_words_y_mm' => '50.000',
            'font_size' => '12.00',
            'font_family' => 'Arial; } </style><script>alert(1)</script>',
        ];

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->postJson('api/v1/payments/cheque-templates', $payload));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['font_family']);
    }

    public function test_setting_new_default_template_atomically_clears_previous_default(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template1 = $this->createTemplate($tenantId, 'Template Alpha', isDefault: true);
        self::assertTrue((bool) $template1->is_default);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->postJson('api/v1/payments/cheque-templates', [
            'tenant_id' => $tenantId,
            'template_name' => 'Template Beta',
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
            'font_size' => '12.00',
            'is_default' => true,
            'is_active' => true,
        ]));

        $response->assertCreated();
        $response->assertJsonPath('data.is_default', true);

        $template1->refresh();
        self::assertFalse((bool) $template1->is_default);
        self::assertSame(2, $template1->row_version);
    }

    public function test_updating_cheque_template_with_correct_version_increments_row_version(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Original Name');
        self::assertSame(1, (int) $template->row_version);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->putJson("api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 1,
            'template_name' => 'Updated Name',
            'page_width_mm' => '210.000',
            'page_height_mm' => '99.000',
            'date_x_mm' => '150.000',
            'date_y_mm' => '15.000',
            'payee_x_mm' => '30.000',
            'payee_y_mm' => '35.000',
            'amount_x_mm' => '165.000',
            'amount_y_mm' => '45.000',
            'amount_words_x_mm' => '30.000',
            'amount_words_y_mm' => '55.000',
            'font_size' => '14.00',
        ]));

        $response->assertOk();
        $response->assertJsonPath('data.template_name', 'Updated Name');
        $response->assertJsonPath('data.row_version', 2);

        $template->refresh();
        self::assertSame(2, (int) $template->row_version);
        self::assertSame('Updated Name', $template->template_name);
    }

    public function test_updating_cheque_template_with_stale_version_triggers_conflict_http_exception(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Stale Test Template');

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->putJson("api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 999,
            'template_name' => 'Concurrent Conflict Name',
            'page_width_mm' => '210.000',
            'page_height_mm' => '99.000',
            'date_x_mm' => '150.000',
            'date_y_mm' => '15.000',
            'payee_x_mm' => '30.000',
            'payee_y_mm' => '35.000',
            'amount_x_mm' => '165.000',
            'amount_y_mm' => '45.000',
            'amount_words_x_mm' => '30.000',
            'amount_words_y_mm' => '55.000',
            'font_size' => '14.00',
        ]));

        $response->assertStatus(409);
    }

    public function test_default_template_cannot_be_deleted(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Default Locked Template', isDefault: true);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->deleteJson("api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 1,
        ]));

        $response->assertConflict();
        $this->assertDatabaseHas('cheque_templates', ['id' => $template->id, 'deleted_at' => null]);
    }

    public function test_template_with_print_history_cannot_be_deleted(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Printed Cheque Template', isDefault: false);
        [$payment, $line] = $this->paymentFixture($tenantId);

        $this->withTenantExecutionContext($tenantId, fn () => ChequePrintLog::query()->create([
            'tenant_id' => $tenantId,
            'payment_id' => $payment->id,
            'payment_line_id' => $line->id,
            'cheque_template_id' => $template->id,
            'printed_at' => now(),
            'print_status' => 'printed',
            'notes' => 'Audited print entry',
        ]));

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->deleteJson("api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 1,
        ]));

        $response->assertConflict();
        $this->assertDatabaseHas('cheque_templates', ['id' => $template->id, 'deleted_at' => null]);
    }

    public function test_unreferenced_non_default_template_can_be_deleted(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Disposable Template', isDefault: false);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->deleteJson("api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 1,
        ]));

        $response->assertNoContent();
        $this->assertSoftDeleted('cheque_templates', ['id' => $template->id]);
    }

    public function test_index_supports_pagination_search_and_all_filter(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $this->createTemplate($tenantId, 'Sampath Bank A4', isDefault: false, bankName: 'Sampath Bank');
        $this->createTemplate($tenantId, 'Hatton National Bank Leaf', isDefault: false, bankName: 'Hatton National Bank');

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("api/v1/payments/cheque-templates?tenant_id={$tenantId}&search=Sampath"));
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.template_name', 'Sampath Bank A4');

        $allResponse = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("api/v1/payments/cheque-templates?tenant_id={$tenantId}&all=1"));
        $allResponse->assertOk();
        $allResponse->assertJsonCount(2, 'data');
    }

    public function test_cheque_print_export_html_renders_accurate_cheque_layout(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Export Layout Template', isDefault: true);
        [$payment, $line] = $this->paymentFixture($tenantId);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->get("api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print/export/html?tenant_id={$tenantId}"));

        $response->assertOk();
        $response->assertSee('Acme Supplier Ltd.');
        $response->assertSee('**12,500.00**');
        $response->assertSee('Twelve Thousand Five Hundred Only');
        $response->assertSee('A/C PAYEE ONLY');
        $response->assertSee('PREVIEW ONLY')->assertDontSee('Print cheque');
    }

    public function test_physical_export_requires_current_calibration_and_reprint_acknowledgement(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);
        $template = $this->createTemplate($tenantId, 'Operator Stock', isDefault: true);
        [$payment, $line] = $this->paymentFixture($tenantId);
        $root = "/api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print";
        $templateUrl = "/api/v1/payments/cheque-templates/{$template->id}";
        $query = "tenant_id={$tenantId}&cheque_template_id={$template->id}";

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $root, $templateUrl, $query): void {
            $before = $this->getJson("$root/preview?$query")->assertOk()->json('data');
            $this->getJson("$root/export/pdf?$query&print_token={$before['print_token']}")->assertUnprocessable();
            $this->get("$templateUrl/calibration?tenant_id=$tenantId")->assertOk()->assertDownload('cheque-calibration.pdf');
            $this->putJson($templateUrl, ['tenant_id' => $tenantId, 'expected_version' => 1, 'confirm_calibration' => true])
                ->assertOk()->assertJsonPath('data.is_calibrated', true);
            $this->getJson("$root/export/pdf?$query&print_token={$before['print_token']}")->assertConflict();

            $current = $this->getJson("$root/preview?$query")->assertOk()->assertJsonPath('data.print_blockers', [])->json('data');
            $pdf = $this->get("$root/export/pdf?$query&print_token={$current['print_token']}")->assertOk()->assertDownload();
            self::assertStringStartsWith('%PDF-', $pdf->getContent());
            self::assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf->getContent()));
            self::assertSame(1, preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf->getContent(), $paper));
            self::assertEqualsWithDelta(210 * 72 / 25.4, (float) $paper[1], 0.1);
            self::assertEqualsWithDelta(99 * 72 / 25.4, (float) $paper[2], 0.1);

            $this->postJson($root, ['tenant_id' => $tenantId, 'print_token' => $current['print_token']])->assertCreated();
            $this->postJson($root, ['tenant_id' => $tenantId, 'print_token' => $current['print_token']])->assertConflict();
            $reprint = $this->getJson("$root/preview?$query")->assertOk()->assertJsonPath('data.line.is_reprint', true)->json('data');
            $this->getJson("$root/export/pdf?$query&print_token={$reprint['print_token']}")->assertUnprocessable();
            $this->postJson($root, ['tenant_id' => $tenantId, 'print_token' => $reprint['print_token']])->assertUnprocessable();
            $this->putJson($templateUrl, ['tenant_id' => $tenantId, 'expected_version' => 2, 'payee_x_mm' => 26])
                ->assertOk()->assertJsonPath('data.is_calibrated', false);
        });
    }

    public function test_partial_updates_validate_the_merged_template(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);
        $template = $this->createTemplate($tenantId, 'Partial Layout');

        $this->withTenantExecutionContext($tenantId, fn () => $this->putJson("/api/v1/payments/cheque-templates/{$template->id}", [
            'tenant_id' => $tenantId,
            'expected_version' => 1,
            'page_width_mm' => 150,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['date_x_mm', 'amount_x_mm']);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $template): void {
            $path = "/api/v1/payments/cheque-templates/{$template->id}";
            $this->putJson($path, ['tenant_id' => $tenantId, 'expected_version' => 1, 'cheque_number_x_mm' => 205])
                ->assertOk();
            $this->putJson($path, ['tenant_id' => $tenantId, 'expected_version' => 2, 'page_width_mm' => 204])
                ->assertOk()->assertJsonPath('data.cheque_number_x_mm', '205.000');
        });
    }

    public function test_payment_with_printed_cheques_cannot_be_deleted(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Audit Template', isDefault: false);
        [$payment, $line] = $this->paymentFixture($tenantId);

        $this->withTenantExecutionContext($tenantId, fn () => ChequePrintLog::query()->create([
            'tenant_id' => $tenantId,
            'payment_id' => $payment->id,
            'payment_line_id' => $line->id,
            'cheque_template_id' => $template->id,
            'printed_at' => now(),
            'print_status' => 'printed',
        ]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Payments with printed cheques cannot be deleted.');

        $this->withTenantExecutionContext($tenantId, fn () => $payment->delete());
    }

    public function test_cheque_print_logs_endpoint_returns_history(): void
    {
        $tenantId = $this->tenantId();
        $admin = $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Log Template', isDefault: false);
        [$payment, $line] = $this->paymentFixture($tenantId);

        $this->withTenantExecutionContext($tenantId, fn () => ChequePrintLog::query()->create([
            'tenant_id' => $tenantId,
            'payment_id' => $payment->id,
            'payment_line_id' => $line->id,
            'cheque_template_id' => $template->id,
            'printed_by' => $admin->id,
            'printed_at' => now(),
            'print_status' => 'printed',
            'notes' => 'First print test run',
        ]));

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("/api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print/logs?tenant_id={$tenantId}"));
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.print_status', 'printed');
        $response->assertJsonPath('data.0.notes', 'First print test run');
        $response->assertJsonPath('data.0.printed_by', $admin->id);
        $response->assertJsonPath('data.0.printed_by_name', $admin->name);
    }

    public function test_cheque_preview_prioritizes_payment_currency_and_formats_last_printed_by_name(): void
    {
        $tenantId = $this->tenantId();
        $admin = $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Currency Priority Template', isDefault: false);
        $this->withTenantExecutionContext($tenantId, fn () => $template->update(['metadata' => array_merge($template->metadata ?? [], ['currency_code' => 'LKR'])]));

        [$payment, $line] = $this->paymentFixture($tenantId);

        $this->withTenantExecutionContext($tenantId, fn () => ChequePrintLog::query()->create([
            'tenant_id' => $tenantId,
            'payment_id' => $payment->id,
            'payment_line_id' => $line->id,
            'cheque_template_id' => $template->id,
            'printed_by' => $admin->id,
            'printed_at' => now(),
            'print_status' => 'printed',
            'notes' => 'Initial run',
        ]));

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("/api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print/preview?tenant_id={$tenantId}&cheque_template_id={$template->id}"));
        $response->assertOk();
        $response->assertJsonPath('data.line.print_count', 1);
        $response->assertJsonPath('data.line.is_reprint', true);
        $response->assertJsonPath('data.line.last_printed_by', $admin->id);
        $response->assertJsonPath('data.line.last_printed_by_name', $admin->name);
    }

    public function test_cheque_preview_supports_signatory_printer_offset_and_uppercase_words(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->withTenantExecutionContext($tenantId, fn () => ChequeTemplate::query()->create([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'bank_name' => 'Commercial Bank of Ceylon',
            'template_name' => 'Custom Commercial Bank',
            'page_width_mm' => '203.200',
            'page_height_mm' => '88.900',
            'date_x_mm' => '152.000',
            'date_y_mm' => '11.000',
            'payee_x_mm' => '25.000',
            'payee_y_mm' => '28.500',
            'amount_x_mm' => '152.000',
            'amount_y_mm' => '42.000',
            'amount_words_x_mm' => '32.000',
            'amount_words_y_mm' => '37.000',
            'font_size' => '11.00',
            'font_family' => 'Arial',
            'is_default' => false,
            'is_active' => true,
            'metadata' => [
                'date_format' => 'd/m/Y',
                'crossing_type' => 'ac_payee',
                'amount_prefix' => '**',
                'amount_suffix' => '**',
                'amount_words_case' => 'upper',
                'printer_offset_x_mm' => 2.5,
                'printer_offset_y_mm' => -1.0,
                'signatory_text' => 'For ACME HOLDINGS PLC',
                'signatory_x_mm' => 140.0,
                'signatory_y_mm' => 70.0,
            ],
        ]));

        [$payment, $line] = $this->paymentFixture($tenantId);

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("/api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print/preview?tenant_id={$tenantId}&cheque_template_id={$template->id}"));
        $response->assertOk();
        $response->assertJsonPath('data.line.signatory_text', 'For ACME HOLDINGS PLC');
        $response->assertJsonPath('data.line.printer_offset_x_mm', 2.5);
        $response->assertJsonPath('data.line.printer_offset_y_mm', -1);
        $response->assertJsonPath('data.line.amount_words_line_1', 'TWELVE THOUSAND FIVE HUNDRED ONLY');
    }

    public function test_payee_name_falls_back_to_party_name_snapshot(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $template = $this->createTemplate($tenantId, 'Fallback Template', isDefault: false);

        [$payment, $line] = $this->withTenantExecutionContext($tenantId, function () use ($tenantId): array {
            $method = PaymentMethod::query()->create([
                'tenant_id' => $tenantId,
                'code' => 'CHQ-FB-'.Str::upper(Str::random(6)),
                'name' => 'Cheque Method FB',
                'method_type' => PaymentMethodType::Cheque->value,
                'direction_allowed' => 'outbound',
                'requires_reference' => true,
                'requires_instrument_details' => true,
                'is_active' => true,
            ]);

            $p = new Payment;
            $p->forceFill([
                'tenant_id' => $tenantId,
                'payment_number' => 'PAY-FB-'.Str::upper(Str::random(4)),
                'payment_type' => 'supplier_payment',
                'direction' => 'outbound',
                'document_status' => PaymentDocumentStatus::Approved->value,
                'allocation_status' => PaymentAllocationState::Unallocated->value,
                'posting_status' => PaymentPostingStatus::Posted->value,
                'instrument_status' => PaymentInstrumentStatus::Pending->value,
                'payment_date' => '2026-06-11',
                'reference_number' => 'CHQ-8801',
                'cheque_number' => '8801',
                'cheque_date' => '2026-06-11',
                'payee_name' => null,
                'party_name_snapshot' => 'Ceylon Tea Exporters Ltd.',
                'total_amount' => '5000.000000',
                'allocated_amount' => '0.000000',
                'unapplied_amount' => '5000.000000',
                'refunded_amount' => '0.000000',
            ]);
            $p->save();

            $l = new PaymentLine;
            $l->forceFill([
                'tenant_id' => $tenantId,
                'payment_id' => $p->getKey(),
                'line_number' => 1,
                'payment_method_id' => $method->getKey(),
                'payment_method_code_snapshot' => (string) $method->code,
                'payment_method_name_snapshot' => (string) $method->name,
                'payment_method_type_snapshot' => PaymentMethodType::Cheque->value,
                'requires_reference_snapshot' => true,
                'requires_instrument_details_snapshot' => true,
                'reference_number' => 'CHQ-8801',
                'instrument_direction' => 'issued',
                'instrument_number' => '8801',
                'instrument_date' => '2026-06-11',
                'amount' => '5000.000000',
                'cleared_amount' => '0.000000',
                'status' => 'pending',
            ]);
            $l->save();

            return [$p, $l];
        });

        $response = $this->withTenantExecutionContext($tenantId, fn () => $this->getJson("/api/v1/payments/{$payment->id}/lines/{$line->id}/cheque-print/preview?tenant_id={$tenantId}&cheque_template_id={$template->id}"));
        $response->assertOk();
        $response->assertJsonPath('data.line.payee_name', 'Ceylon Tea Exporters Ltd.');
    }

    public function test_payment_seeder_seeds_bank_cheque_templates(): void
    {
        $tenantId = $this->tenantId();
        $this->actingAsSuperAdmin($tenantId);

        $this->seed(PaymentSeeder::class);

        $count = DB::table('cheque_templates')->where('tenant_id', $tenantId)->count();
        self::assertGreaterThanOrEqual(5, $count);

        $cts = DB::table('cheque_templates')->where('tenant_id', $tenantId)->where('template_name', 'Standard CTS-2010 Cheque')->first();
        self::assertNotNull($cts);
        self::assertTrue((bool) $cts->is_default);

        $comBank = DB::table('cheque_templates')->where('tenant_id', $tenantId)->where('template_name', 'Commercial Bank Standard Cheque')->first();
        self::assertNotNull($comBank);
        self::assertSame('Commercial Bank of Ceylon', $comBank->bank_name);
    }

    private function actingAsSuperAdmin(int $tenantId): UserModel
    {
        $now = now();
        $userId = (int) TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'first_name' => 'Payment',
            'last_name' => 'Admin',
            'email' => 'payment-admin-'.Str::lower(Str::random(8)).'@example.test',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $roleId = (int) DB::table('roles')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => UserSystemRole::SUPER_ADMIN_NAME,
            'guard_name' => UserGuard::TENANT_API,
            'system_key' => UserSystemRole::SUPER_ADMIN,
            'is_system' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'role_id' => $roleId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = $this->withTenantExecutionContext($tenantId, fn () => UserModel::query()->findOrFail($userId));
        $this->actingAs($user);

        return $user;
    }

    private function createTemplate(int $tenantId, string $name, bool $isDefault = false, string $bankName = 'Sampath Bank'): ChequeTemplate
    {
        return $this->withTenantExecutionContext($tenantId, fn () => ChequeTemplate::query()->create([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'bank_name' => $bankName,
            'template_name' => $name,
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
            'is_default' => $isDefault,
            'is_active' => true,
            'metadata' => [
                'date_format' => 'd/m/Y',
                'crossing_type' => 'ac_payee',
                'amount_prefix' => '**',
                'amount_suffix' => '**',
                'currency_code' => 'LKR',
            ],
        ]));
    }

    /**
     * @return array{0: Payment, 1: PaymentLine}
     */
    private function paymentFixture(int $tenantId): array
    {
        return $this->withTenantExecutionContext($tenantId, function () use ($tenantId): array {
            $method = PaymentMethod::query()->create([
                'tenant_id' => $tenantId,
                'code' => 'CHQ-'.Str::upper(Str::random(6)),
                'name' => 'Cheque Method',
                'method_type' => PaymentMethodType::Cheque->value,
                'direction_allowed' => 'outbound',
                'requires_reference' => true,
                'requires_instrument_details' => true,
                'is_active' => true,
            ]);

            $payment = new Payment;
            $payment->forceFill([
                'tenant_id' => $tenantId,
                'payment_number' => 'PAY-CHQ-'.Str::upper(Str::random(4)),
                'payment_type' => 'supplier_payment',
                'direction' => 'outbound',
                'document_status' => PaymentDocumentStatus::Approved->value,
                'allocation_status' => PaymentAllocationState::Unallocated->value,
                'posting_status' => PaymentPostingStatus::Posted->value,
                'instrument_status' => PaymentInstrumentStatus::Pending->value,
                'payment_date' => '2026-06-11',
                'reference_number' => 'CHQ-8800',
                'cheque_number' => '8800',
                'cheque_date' => '2026-06-11',
                'payee_name' => 'Acme Supplier Ltd.',
                'currency_code_snapshot' => 'LKR',
                'total_amount' => '12500.000000',
                'allocated_amount' => '0.000000',
                'unapplied_amount' => '12500.000000',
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
                'reference_number' => 'CHQ-8800',
                'instrument_direction' => 'issued',
                'instrument_number' => '8800',
                'instrument_date' => '2026-06-11',
                'amount' => '12500.000000',
                'cleared_amount' => '0.000000',
                'status' => 'pending',
            ]);
            $line->save();

            return [$payment, $line];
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
