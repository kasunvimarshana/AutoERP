<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Feature\Sequence;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Configuration\Constants\ConfigurationKey;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Sequence\Constants\SequencePermission;
use Modules\Sequence\Database\Seeders\SequenceSeeder;
use Modules\Sequence\Models\SequenceModel;
use Modules\User\Constants\UserGuard;
use Modules\User\Constants\UserStatus;
use Modules\User\Constants\UserSystemRole;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class SequenceTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/sequence/sequences';

    public function test_cross_tenant_sequence_access_is_rejected(): void
    {
        $contextA = $this->createAuthContext(['code' => 'SQA', 'email' => 'admin.sqa@example.test']);
        $contextB = $this->createAuthContext(['code' => 'SQB', 'email' => 'admin.sqb@example.test']);

        // Tenant A creates a sequence
        $createResponse = $this->withAuth($contextA)->postJson('/api/v1/sequence/sequences', [
            'tenant_id' => $contextA['tenant_id'],
            'organization_unit_id' => $contextA['organization_unit_id'],
            'document_type' => 'invoice',
            'prefix' => 'INV-',
            'padding' => 6,
            'next_number' => 1,
            'period_type' => 'yearly',
        ])->assertCreated();

        $sequenceId = (int) $createResponse->json('data.id');

        // Tenant B cannot view Tenant A's sequence
        $this->withAuth($contextB)
            ->getJson("/api/v1/sequence/sequences/{$sequenceId}")
            ->assertNotFound();

        // Tenant B cannot update Tenant A's sequence
        $this->withAuth($contextB)
            ->matchJson(['put'], "/api/v1/sequence/sequences/{$sequenceId}", [
                'tenant_id' => $contextB['tenant_id'],
                'organization_unit_id' => $contextB['organization_unit_id'],
                'document_type' => 'invoice',
                'prefix' => 'HACKED-',
                'padding' => 6,
                'next_number' => 1,
                'period_type' => 'yearly',
            ])->assertNotFound();

        // Tenant B cannot delete Tenant A's sequence
        $this->withAuth($contextB)
            ->deleteJson("/api/v1/sequence/sequences/{$sequenceId}", ['expected_version' => 1])
            ->assertNotFound();

        // Tenant A can view its own sequence
        $this->withAuth($contextA)
            ->getJson("/api/v1/sequence/sequences/{$sequenceId}")
            ->assertOk()
            ->assertJsonPath('data.prefix', 'INV-');
    }

    public function test_sequence_cannot_be_deleted_if_numbers_already_issued(): void
    {
        $context = $this->createAuthContext();

        $createResponse = $this->withAuth($context)->postJson('/api/v1/sequence/sequences', [
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => $context['organization_unit_id'],
            'document_type' => 'sale_receipt',
            'prefix' => 'RCP-',
            'padding' => 5,
            'next_number' => 10, // Already issued 9 numbers
            'period_type' => 'yearly',
        ])->assertCreated();

        $sequenceId = (int) $createResponse->json('data.id');

        // Deleting should fail with 409 Conflict
        $this->withAuth($context)
            ->deleteJson("/api/v1/sequence/sequences/{$sequenceId}", ['expected_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Sequences that have already generated document numbers cannot be deleted.');
    }

    public function test_sequence_can_be_deleted_if_unused(): void
    {
        $context = $this->createAuthContext();

        $createResponse = $this->withAuth($context)->postJson('/api/v1/sequence/sequences', [
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => $context['organization_unit_id'],
            'document_type' => 'quotation',
            'prefix' => 'QTN-',
            'padding' => 5,
            'next_number' => 1,
            'period_type' => 'yearly',
        ])->assertCreated();

        $sequenceId = (int) $createResponse->json('data.id');

        $this->withAuth($context)
            ->deleteJson("/api/v1/sequence/sequences/{$sequenceId}", ['expected_version' => 1])
            ->assertNoContent();
    }

    public function test_sequence_update_verifies_optimistic_concurrency(): void
    {
        $context = $this->createAuthContext();

        $createResponse = $this->withAuth($context)->postJson('/api/v1/sequence/sequences', [
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => $context['organization_unit_id'],
            'document_type' => 'delivery_order',
            'prefix' => 'DO-',
            'padding' => 5,
            'next_number' => 1,
            'period_type' => 'yearly',
        ])->assertCreated();

        $sequenceId = (int) $createResponse->json('data.id');

        // Mismatched expected_version should fail with 409
        $this->withAuth($context)->matchJson(['put'], "/api/v1/sequence/sequences/{$sequenceId}", [
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => $context['organization_unit_id'],
            'document_type' => 'delivery_order',
            'prefix' => 'DO-UPDATED-',
            'padding' => 5,
            'next_number' => 1,
            'period_type' => 'yearly',
            'expected_version' => 999,
        ])->assertStatus(409);

        // Correct expected_version succeeds and bumps row_version
        $this->withAuth($context)->matchJson(['put'], "/api/v1/sequence/sequences/{$sequenceId}", [
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => $context['organization_unit_id'],
            'document_type' => 'delivery_order',
            'prefix' => 'DO-UPDATED-',
            'padding' => 5,
            'next_number' => 1,
            'period_type' => 'yearly',
            'expected_version' => 1,
        ])->assertOk()->assertJsonPath('data.prefix', 'DO-UPDATED-');
    }

    public function test_create_preview_generate_and_replay_share_a_business_period_and_increment_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
        $context = $this->createAuthContext();
        config(['sequence.defaults.suffix' => '-DEFAULT']);
        $configuration = $this->createMock(ConfigurationResolverInterface::class);
        $configuration->method('value')->willReturnCallback(
            static fn (string $key) => $key === ConfigurationKey::WORKSPACE_TIMEZONE ? 'Asia/Colombo' : null,
        );
        $this->app->instance(ConfigurationResolverInterface::class, $configuration);
        $this->withAuth($context);

        $settings = ['document_type' => 'rental_bill', 'prefix' => 'RB-{PERIOD}-', 'period_type' => 'monthly'];
        $id = $this->postJson(self::ENDPOINT, $settings)->assertCreated()
            ->assertJsonPath('data.period_value', '2027-01')
            ->assertJsonPath('data.next_number', 1)->json('data.id');

        $this->postJson(self::ENDPOINT, $settings)->assertConflict();
        $this->postJson(self::ENDPOINT.'/preview-number', $settings)
            ->assertOk()->assertJsonPath('preview_number', 'RB-2027-01-00001-DEFAULT');
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.row_version', 1);

        $response = $this->postJson(self::ENDPOINT.'/generate-number', $settings, ['Idempotency-Key' => 'monthly-1'])
            ->assertOk()
            ->assertJsonPath('sequence_id', $id)
            ->assertJsonPath('generated_number', 'RB-2027-01-00001-DEFAULT')
            ->assertJsonPath('row_version', 2);
        $this->postJson(self::ENDPOINT.'/generate-number', $settings, ['Idempotency-Key' => 'monthly-1'])
            ->assertOk()->assertExactJson($response->json());
        $this->postJson(self::ENDPOINT.'/generate-number', $settings + ['padding' => 8], ['Idempotency-Key' => 'monthly-1'])
            ->assertConflict();
        $this->postJson(self::ENDPOINT.'/generate-number', $settings + ['at_date' => '2026-12-31'])
            ->assertOk()->assertJsonPath('generated_number', 'RB-2026-12-00001-DEFAULT');
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.next_number', 2);
    }

    public function test_scope_selection_isolates_peer_units_and_exposes_shared_counters_explicitly(): void
    {
        $first = $this->createAuthContext();
        $second = $this->createAuthContext(['tenant_id' => $first['tenant_id'], 'role_id' => $first['roleId']]);

        $this->withAuth($first);
        $unitId = $this->postJson(self::ENDPOINT, [
            'document_type' => 'branch_receipt',
            'organization_unit_id' => $second['organization_unit_id'],
        ])->assertCreated()->assertJsonPath('data.organization_unit_id', $first['organization_unit_id'])->json('data.id');
        $sharedId = $this->postJson(self::ENDPOINT, ['document_type' => 'customer', 'tenant_wide' => true, 'period_type' => 'infinite'])
            ->assertCreated()->assertJsonPath('data.organization_unit_id', null)->json('data.id');

        $this->withAuth($second);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ENDPOINT.'/'.$unitId)->assertNotFound();
        $this->patchJson(self::ENDPOINT.'/'.$unitId, ['expected_version' => 1, 'prefix' => 'B'])->assertNotFound();
        $this->deleteJson(self::ENDPOINT.'/'.$unitId, ['expected_version' => 1])->assertNotFound();
        $this->getJson(self::ENDPOINT.'/'.$sharedId)->assertNotFound();
        $this->getJson(self::ENDPOINT.'?tenant_wide=1')->assertOk()->assertJsonPath('data.0.id', $sharedId);
        $this->getJson(self::ENDPOINT.'/'.$sharedId.'?tenant_wide=1')->assertOk();
        $this->postJson(self::ENDPOINT.'/generate-number', ['document_type' => 'customer', 'tenant_wide' => true, 'period_type' => 'infinite'])
            ->assertOk()->assertJsonPath('sequence_id', $sharedId);
    }

    public function test_versions_and_consumed_scope_are_protected(): void
    {
        $this->withAuth($this->createAuthContext());
        $settings = ['document_type' => 'draft', 'period_type' => 'infinite', 'metadata' => ['source' => 'test']];
        $id = $this->postJson(self::ENDPOINT, $settings + ['prefix' => 'D-'])->assertCreated()->json('data.id');
        $url = self::ENDPOINT.'/'.$id;

        $this->patchJson($url, ['prefix' => null])->assertUnprocessable();
        $this->deleteJson($url)->assertUnprocessable();
        $this->patchJson($url, ['row_version' => 1, 'prefix' => null])->assertOk()
            ->assertJsonPath('data.prefix', '')
            ->assertJsonPath('data.metadata.source', 'test')
            ->assertJsonPath('data.row_version', 2);
        $this->deleteJson($url, ['expected_version' => 1])->assertConflict();
        $this->deleteJson($url, ['expected_version' => 2])->assertNoContent();
        $newId = $this->postJson(self::ENDPOINT, $settings)->assertCreated()->json('data.id');
        $this->postJson(self::ENDPOINT.'/generate-number', $settings)->assertOk()->assertJsonPath('consumed_number', 1);
        $this->patchJson(self::ENDPOINT.'/'.$newId, ['expected_version' => 2, 'next_number' => 1])->assertConflict();
        $this->patchJson(self::ENDPOINT.'/'.$newId, ['expected_version' => 2, 'document_type' => 'renamed'])->assertConflict();
        $this->deleteJson(self::ENDPOINT.'/'.$newId, ['expected_version' => 2])->assertConflict();
    }

    public function test_validation_rejects_invalid_periods_untrusted_tokens_and_exhausted_numbers(): void
    {
        $this->withAuth($this->createAuthContext());
        $this->postJson(self::ENDPOINT, [
            'document_type' => 'monthly', 'period_type' => 'monthly', 'period_value' => '2026-13',
        ])->assertUnprocessable();
        $this->postJson(self::ENDPOINT, [
            'document_type' => 'forever', 'period_type' => 'infinite', 'period_value' => 'none',
        ])->assertUnprocessable();
        $this->postJson(self::ENDPOINT.'/preview-number', [
            'document_type' => 'monthly', 'period_type' => 'monthly', 'at_date' => '2026-02-30',
        ])->assertUnprocessable();
        $this->postJson(self::ENDPOINT.'/generate-number', [
            'document_type' => 'monthly', 'period_type' => 'monthly', 'tokens' => [' PERIOD ' => '2024-01'],
        ])->assertUnprocessable();
        $this->getJson(self::ENDPOINT)->assertJsonCount(0, 'data');

        $settings = ['document_type' => 'exhausted', 'period_type' => 'infinite', 'next_number' => PHP_INT_MAX - 1];
        $id = $this->postJson(self::ENDPOINT, $settings)->assertCreated()->json('data.id');
        $this->postJson(self::ENDPOINT.'/generate-number', $settings)->assertOk()->assertJsonPath('next_number', PHP_INT_MAX);
        $this->postJson(self::ENDPOINT.'/preview-number', $settings)->assertConflict();
        $this->postJson(self::ENDPOINT.'/generate-number', $settings)->assertConflict();
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.row_version', 2);
    }

    public function test_create_uses_the_requested_business_date_and_returns_the_read_representation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
        $this->withAuth($this->createAuthContext());
        config(['sequence.defaults.prefix' => 'DEFAULT-', 'sequence.defaults.suffix' => ' DEFAULT']);

        $settings = ['document_type' => 'civil_date', 'period_type' => 'monthly', 'at_date' => '2025-02-13', 'prefix' => null];
        $this->postJson(self::ENDPOINT, ['at_date' => '2025-02-30'] + $settings)->assertUnprocessable();
        $preview = $this->postJson(self::ENDPOINT.'/preview-number', $settings)->assertOk();
        $created = $this->postJson(self::ENDPOINT, $settings)->assertCreated()
            ->assertJsonPath('data.period_value', '2025-02')
            ->assertJsonPath('data.prefix', '')
            ->assertJsonPath('data.suffix', ' DEFAULT');
        $url = self::ENDPOINT.'/'.$created->json('data.id');

        $this->getJson($url)->assertOk()->assertExactJson($created->json());
        $this->postJson(self::ENDPOINT.'/generate-number', $settings)->assertOk()
            ->assertJsonPath('generated_number', '00001 DEFAULT')
            ->assertJsonPath('generated_number', $preview->json('preview_number'));
    }

    public function test_draft_period_changes_resolve_a_new_bucket_and_preserve_omitted_fields(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
        $this->withAuth($this->createAuthContext());
        $id = $this->postJson(self::ENDPOINT, [
            'document_type' => 'period_change', 'period_type' => 'yearly', 'period_value' => '2025',
            'prefix' => 'B-', 'padding' => 7, 'metadata' => ['source' => 'test'],
        ])->assertCreated()->json('data.id');
        $url = self::ENDPOINT.'/'.$id;

        $this->patchJson($url, ['expected_version' => 1, 'period_type' => 'monthly'])
            ->assertOk()->assertJsonPath('data.period_value', '2026-12')
            ->assertJsonPath('data.prefix', 'B-')->assertJsonPath('data.padding', 7)
            ->assertJsonPath('data.metadata.source', 'test');
        $this->putJson($url, ['expected_version' => 2, 'at_date' => '2025-02-13'])
            ->assertOk()->assertJsonPath('data.period_value', '2025-02');
        $this->patchJson($url, ['expected_version' => 3, 'prefix' => 'C-'])
            ->assertOk()->assertJsonPath('data.period_value', '2025-02');
        $this->patchJson($url, ['expected_version' => 4, 'period_type' => 'infinite', 'metadata' => null])
            ->assertOk()->assertJsonPath('data.period_value', null)
            ->assertJsonPath('data.metadata', [])->assertJsonPath('data.row_version', 5);
        $this->getJson($url)->assertOk()->assertJsonPath('data.period_type', 'infinite');
    }

    public function test_non_integer_write_values_and_conflicting_versions_are_rejected(): void
    {
        $this->withAuth($this->createAuthContext());
        $settings = ['document_type' => 'strict_fields', 'period_type' => 'infinite'];
        $this->postJson(self::ENDPOINT, $settings + ['padding' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('padding');
        $this->postJson(self::ENDPOINT, $settings + ['next_number' => 2.0], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('next_number');
        $id = $this->postJson(self::ENDPOINT, $settings)->assertCreated()->json('data.id');
        $url = self::ENDPOINT.'/'.$id;

        $this->patchJson($url, ['expected_version' => true, 'prefix' => 'BAD-'])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->patchJson($url, ['expected_version' => 1, 'row_version' => 2, 'prefix' => 'BAD-'])
            ->assertUnprocessable()->assertJsonValidationErrors('row_version');
        $this->deleteJson($url, ['expected_version' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->getJson($url)->assertOk()->assertJsonPath('data.row_version', 1)->assertJsonPath('data.prefix', '');
        $this->deleteJson($url, ['expected_version' => '1'])->assertNoContent();
    }

    public function test_list_filters_and_pages_in_id_order_without_including_archived_rows(): void
    {
        $context = $this->createAuthContext();
        $this->withAuth($context);
        $settings = ['document_type' => 'paged', 'period_type' => 'yearly'];
        $first = $this->postJson(self::ENDPOINT, $settings + ['period_value' => '2025'])->assertCreated()->json('data.id');
        $second = $this->postJson(self::ENDPOINT, $settings + ['period_value' => '2026'])->assertCreated()->json('data.id');
        $archived = $this->postJson(self::ENDPOINT, $settings + ['period_value' => '2024'])->assertCreated()->json('data.id');
        app(TenantExecutionContextInterface::class)->runForTenant(
            $context['tenant_id'],
            fn () => SequenceModel::query()->findOrFail($archived)->delete(),
        );
        $this->postJson(self::ENDPOINT, ['document_type' => 'other', 'period_type' => 'yearly', 'period_value' => '2025'])->assertCreated();

        $url = self::ENDPOINT.'?document_type=paged&period_type=yearly&per_page=1';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $first)->assertJsonPath('meta.total', 2);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('meta.from', 2)->assertJsonPath('meta.to', 2);
        $this->getJson($url.'&page=3')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.from', null);
        $this->getJson($url.'&period_value=2026')->assertOk()->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('meta.total', 1);
        $this->getJson(self::ENDPOINT.'?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson(self::ENDPOINT.'?tenant_wide[]=1')->assertUnprocessable()->assertJsonValidationErrors('tenant_wide');
        $this->getJson(self::ENDPOINT.'/'.$archived)->assertNotFound();
        $this->patchJson(self::ENDPOINT.'/'.$archived, ['expected_version' => 1])->assertNotFound();
        $this->deleteJson(self::ENDPOINT.'/'.$archived, ['expected_version' => 1])->assertNotFound();
        $this->postJson(self::ENDPOINT, $settings + ['period_value' => '2024'])->assertConflict();
        $this->patchJson(self::ENDPOINT.'/'.$first, ['expected_version' => 1, 'period_value' => '2024'])->assertConflict();
        $this->patchJson(self::ENDPOINT.'/'.$first, ['expected_version' => 1, 'period_value' => '2026'])->assertConflict();
        $this->getJson(self::ENDPOINT.'/'.$first)->assertOk()->assertJsonPath('data.period_value', '2025')
            ->assertJsonPath('data.row_version', 1);
    }

    public function test_empty_idempotency_header_cannot_allocate_a_number(): void
    {
        $this->withAuth($this->createAuthContext());
        $this->postJson(self::ENDPOINT.'/generate-number', [
            'document_type' => 'empty_key', 'period_type' => 'infinite',
        ], ['Idempotency-Key' => '   '])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_advanced_legacy_period_label_can_be_corrected_without_moving_the_counter(): void
    {
        $context = $this->createAuthContext();
        $this->withAuth($context);
        $id = app(TenantExecutionContextInterface::class)->runForTenant(
            $context['tenant_id'],
            fn () => SequenceModel::query()->create([
                'tenant_id' => $context['tenant_id'],
                'organization_unit_id' => $context['organization_unit_id'],
                'document_type' => 'legacy_period',
                'period_type' => 'yearly',
                'period_value' => '2025-02',
                'scope_key' => $context['organization_unit_id'].':2025-02',
                'next_number' => 8,
            ])->getKey(),
        );
        $url = self::ENDPOINT.'/'.$id;

        $this->patchJson($url, ['expected_version' => 1, 'period_type' => 'infinite'])->assertConflict();
        $this->patchJson($url, ['expected_version' => 1, 'period_type' => 'monthly'])
            ->assertOk()->assertJsonPath('data.period_value', '2025-02')->assertJsonPath('data.next_number', 8);
        $this->postJson(self::ENDPOINT.'/generate-number', [
            'document_type' => 'legacy_period', 'period_type' => 'monthly', 'period_value' => '2025-02',
        ])->assertOk()->assertJsonPath('sequence_id', $id)->assertJsonPath('consumed_number', 8);
    }

    public function test_view_permission_allows_reads_and_preview_but_denies_mutations(): void
    {
        $context = $this->createAuthContext(['permissions' => [SequencePermission::VIEW]]);
        $this->withAuth($context);
        $id = app(TenantExecutionContextInterface::class)->runForTenant(
            $context['tenant_id'],
            fn () => SequenceModel::query()->create([
                'tenant_id' => $context['tenant_id'],
                'document_type' => 'read_only',
                'period_type' => 'infinite',
                'scope_key' => 'global:none',
            ])->getKey(),
        );
        $url = self::ENDPOINT.'/'.$id.'?tenant_wide=1';
        $settings = ['document_type' => 'read_only', 'period_type' => 'infinite', 'tenant_wide' => true];

        $this->getJson(self::ENDPOINT.'?tenant_wide=true')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->json('HEAD', self::ENDPOINT.'/'.$id.'?tenant_wide=true')->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.next_number', 1);
        $this->postJson(self::ENDPOINT.'/preview-number', $settings)->assertOk()->assertJsonPath('next_number', 1);
        $this->postJson(self::ENDPOINT, ['document_type' => 'other'] + $settings)->assertForbidden();
        $this->patchJson($url, ['expected_version' => 1, 'prefix' => 'BAD-'])->assertForbidden();
        $this->deleteJson($url, ['expected_version' => 1])->assertForbidden();
        $this->postJson(self::ENDPOINT.'/generate-number', $settings)->assertForbidden();
        $this->getJson($url)->assertOk()->assertJsonPath('data.row_version', 1);
    }

    public function test_reseeding_preserves_live_configuration_and_counter(): void
    {
        $context = $this->createAuthContext(['code' => 'SEQSEED']);
        config(['app.bootstrap.tenant_code' => 'SEQSEED']);
        $this->withAuth($context);
        $this->postJson(self::ENDPOINT.'/generate-number', [
            'document_type' => 'customer',
            'tenant_wide' => true,
            'period_type' => 'infinite',
            'prefix' => 'CUSTOM-',
            'next_number' => 20,
        ])->assertOk();

        $this->seed(SequenceSeeder::class);
        $this->seed(SequenceSeeder::class);

        $this->postJson(self::ENDPOINT.'/generate-number', [
            'document_type' => 'customer', 'tenant_wide' => true, 'period_type' => 'infinite',
        ])->assertOk()
            ->assertJsonPath('generated_number', 'CUSTOM-00021')
            ->assertJsonPath('row_version', 3);
    }

    public function test_invoices_share_a_counter_across_units_and_skip_existing_references(): void
    {
        $context = $this->createAuthContext();
        $tenantId = $context['tenant_id'];
        $firstUnit = $context['organization_unit_id'];
        $secondUnit = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other unit', 'code' => 'OTHER']);

        app(TenantExecutionContextInterface::class)->runForTenant($tenantId, function () use ($tenantId, $firstUnit, $secondUnit): void {
            SequenceModel::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $firstUnit,
                'document_type' => 'invoice_sales',
                'period_type' => 'yearly',
                'period_value' => '2026',
                'scope_key' => $firstUnit.':2026',
                'prefix' => 'SALES-{PERIOD}-',
                'padding' => 6,
                'next_number' => 10,
            ]);
            SequenceModel::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $secondUnit,
                'document_type' => 'invoice_sales',
                'period_type' => 'yearly',
                'period_value' => '2026',
                'scope_key' => $secondUnit.':2026',
                'prefix' => 'BRANCH-{ORG_ID}-{PERIOD}-',
                'padding' => 4,
                'next_number' => 1,
            ]);
            $create = app(InvoiceCreationService::class);
            $invoice = fn (int $unit, ?string $number = null): CreateInvoiceData => new CreateInvoiceData(
                $tenantId,
                InvoiceType::Sales,
                InvoiceDirection::Outbound,
                '2026-06-01',
                organizationUnitId: $unit,
                invoiceNumber: $number,
                lines: [new InvoiceLineData(1, 'Audit line', '1.000000', '10.000000')],
            );

            $create->create($invoice($firstUnit, 'SALES-2026-000010'));
            self::assertSame('SALES-2026-000011', $create->create($invoice($firstUnit))->invoice_number);
            self::assertSame("BRANCH-{$secondUnit}-2026-0012", $create->create($invoice($secondUnit))->invoice_number);
            self::assertSame(10, SequenceModel::query()->where('organization_unit_id', $firstUnit)->sole()->next_number);
        });
    }

    /** @param array<string,mixed> $overrides */
    private function createAuthContext(array $overrides = []): array
    {
        $now = now();
        $code = strtoupper((string) ($overrides['code'] ?? Str::upper(Str::random(6))));
        $tenantId = $overrides['tenant_id'] ?? (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(), 'code' => $code, 'name' => $code.' Tenant',
            'slug' => strtolower($code).'-tenant', 'status' => 'active', 'row_version' => 1,
            'status_reason' => 'Integration test tenant.', 'status_changed_at' => $now,
            'activated_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if (! isset($overrides['tenant_id'])) {
            ActiveTenantSubscriptionFixture::create($tenantId);
        }
        $organizationUnitId = (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId, 'name' => 'Main Branch', 'code' => 'MB-'.$code,
            'path' => '/mb-'.strtolower($code), 'is_active' => true, 'row_version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $email = (string) ($overrides['email'] ?? strtolower($code).'@example.test');
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId, 'first_name' => 'Admin', 'email' => $email,
            'status' => UserStatus::ACTIVE, 'password' => 'secret-password',
        ]);
        $isAdmin = ! isset($overrides['permissions']);
        $roleName = $isAdmin ? 'Super Admin' : 'Sequence Viewer';
        $roleId = $overrides['role_id'] ?? (int) DB::table('roles')->insertGetId([
            'tenant_id' => $tenantId, 'name' => $roleName, 'active_name_key' => strtolower($roleName),
            'guard_name' => UserGuard::TENANT_API, 'system_key' => $isAdmin ? UserSystemRole::SUPER_ADMIN : null,
            'is_system' => $isAdmin, 'description' => $roleName, 'row_version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $permissions = isset($overrides['role_id']) ? [] : SequencePermission::descriptions();
        foreach ($permissions as $permission => $desc) {
            if (! $isAdmin && ! in_array($permission, $overrides['permissions'], true)) {
                continue;
            }

            $permId = (int) DB::table('permissions')->insertGetId([
                'tenant_id' => $tenantId, 'name' => $permission, 'guard_name' => UserGuard::TENANT_API,
                'module' => 'Sequence', 'description' => $desc, 'is_active' => true,
                'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('role_permissions')->insert([
                'tenant_id' => $tenantId, 'role_id' => $roleId, 'permission_id' => $permId,
                'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId, 'user_id' => $userId, 'role_id' => $roleId,
            'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId, 'organization_unit_id' => $organizationUnitId, 'user_id' => $userId,
            'status' => 'active', 'is_default' => true, 'default_marker' => 'default',
            'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        TenantAuthenticationFixture::provision($tenantId, $userId, $email);

        $token = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $organizationUnitId,
            'identifier' => $email,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        return compact('tenantId', 'organizationUnitId', 'userId', 'roleId', 'token') + [
            'tenant_id' => $tenantId,
            'organization_unit_id' => $organizationUnitId,
            'user_id' => $userId,
        ];
    }

    /** @param array<string,mixed> $context */
    private function withAuth(array $context): self
    {
        return $this->withToken((string) $context['token'])->withHeaders([
            'X-Tenant-Id' => (string) $context['tenant_id'],
        ]);
    }

    /** @param list<string> $methods @param array<string,mixed> $data */
    private function matchJson(array $methods, string $uri, array $data = []): TestResponse
    {
        return $this->putJson($uri, $data);
    }
}
