<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleService\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Inventory\DTOs\StockBalanceData;
use Modules\Inventory\DTOs\StockMovementData;
use Modules\Inventory\Enums\InventoryDirection;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Inventory\Models\InventoryReservation;
use Modules\Inventory\Services\BatchTrackingService;
use Modules\Inventory\Services\StockAvailabilityService;
use Modules\Inventory\Services\StockMovementService;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceSourceLine;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoicePostingPlanFactory;
use Modules\Invoice\Services\InvoicePrintService;
use Modules\Item\DTOs\CreateItemData;
use Modules\Item\DTOs\ItemPriceData;
use Modules\Item\Enums\CostingMethod;
use Modules\Item\Enums\ItemPriceType;
use Modules\Item\Enums\ItemType;
use Modules\Item\Enums\TrackingType;
use Modules\Item\Models\Item;
use Modules\Item\Services\ItemCreationService;
use Modules\Item\Services\ItemPriceService;
use Modules\Payment\Enums\PaymentAllocationState;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentMethodDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\PaymentMethodService;
use Modules\Promotion\Services\PromotionCardActivityService;
use Modules\Promotion\Services\PromotionCardService;
use Modules\Promotion\Services\PromotionOfferService;
use Modules\Promotion\Services\PromotionRuntimeService;
use Modules\User\Models\UserModel;
use Modules\Vehicle\Data\CreateVehicleOwnershipData;
use Modules\Vehicle\Enums\VehicleOwnershipType;
use Modules\Vehicle\Enums\VehicleOwnerType;
use Modules\Vehicle\Enums\VehicleStatus;
use Modules\Vehicle\Services\Ownership\VehicleOwnershipCommandService;
use Modules\Vehicle\Services\VehicleAvailabilityService;
use Modules\VehicleService\DTOs\VehicleServiceEmployeeAssignmentBatchEntryData;
use Modules\VehicleService\DTOs\VehicleServiceEmployeeAssignmentData;
use Modules\VehicleService\DTOs\VehicleServiceInspectionData;
use Modules\VehicleService\DTOs\VehicleServiceJobData;
use Modules\VehicleService\DTOs\VehicleServiceJobDiscountData;
use Modules\VehicleService\DTOs\VehicleServiceLineData;
use Modules\VehicleService\DTOs\VehicleServicePaymentData;
use Modules\VehicleService\DTOs\VehicleServicePaymentLineData;
use Modules\VehicleService\Enums\VehicleServiceCommissionType;
use Modules\VehicleService\Enums\VehicleServiceDiscountCalculationType;
use Modules\VehicleService\Enums\VehicleServiceJobStatus;
use Modules\VehicleService\Enums\VehicleServiceLineSourceType;
use Modules\VehicleService\Http\Resources\VehicleServiceJobLineResource;
use Modules\VehicleService\Http\Resources\VehicleServiceJobResource;
use Modules\VehicleService\Models\VehicleServiceInvoiceLink;
use Modules\VehicleService\Models\VehicleServiceJob;
use Modules\VehicleService\Models\VehicleServiceJobDiscount;
use Modules\VehicleService\Models\VehicleServiceJobLine;
use Modules\VehicleService\Models\VehicleServicePaymentLink;
use Modules\VehicleService\Services\Availability\VehicleServiceAvailabilityBlocker;
use Modules\VehicleService\Services\VehicleServiceEmployeeAssignmentService;
use Modules\VehicleService\Services\VehicleServiceInspectionService;
use Modules\VehicleService\Services\VehicleServiceInventoryIntegrationService;
use Modules\VehicleService\Services\VehicleServiceInvoiceIntegrationService;
use Modules\VehicleService\Services\VehicleServiceJobDiscountService;
use Modules\VehicleService\Services\VehicleServiceJobService;
use Modules\VehicleService\Services\VehicleServiceLineItemLookupService;
use Modules\VehicleService\Services\VehicleServiceLineService;
use Modules\VehicleService\Services\VehicleServicePaymentIntegrationService;
use Modules\VehicleService\Services\VehicleServicePaymentOptionService;
use Modules\VehicleService\Services\VehicleServiceStatusService;
use Tests\Support\CurrencyFixture;
use Tests\Support\FinancePostingFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class VehicleServiceEngineTest extends TestCase
{
    use Concerns\TestsVehicleServiceBillingReversal;
    use Concerns\TestsVehicleServiceCancellation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_count_offer_uses_matching_posted_paid_units_and_restores_a_reversed_reward(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $offer = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->create(
            $tenantId, null, $actorId, [
                'code' => 'WASH-FIVE', 'name' => 'Five washes, one free',
                'qualifying_item_id' => (int) $context['service']->id,
                'reward_item_id' => (int) $context['service']->id,
                'paid_quantity' => 5, 'reward_quantity' => 1, 'count_scope' => 'vehicle',
                'starts_on' => '2026-01-01', 'ends_on' => null,
            ],
        ));
        $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->assign(
            $tenantId, null, $actorId, (int) $offer['id'], [
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));

        $wrongJob = $this->createJob($context);
        $this->line($wrongJob, VehicleServiceLineSourceType::LabourItem, $context['labour'], '1.000000', '100.000000');
        $this->changeStatus($wrongJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($wrongJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($wrongJob, '2026-06-07');
        $this->assertSame(0, DB::table('promotion_qualification_events')->count());

        $paidJob = $this->createJob($context);
        $this->line($paidJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '5.000000', '100.000000');
        $this->changeStatus($paidJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($paidJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($paidJob, '2026-06-07');
        $available = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('1.000000', $available['offers'][0]['available_rewards']);
        $this->assertSame('0.000000', $available['offers'][0]['progress_quantity']);

        $rewardJob = $this->createJob($context);
        $rewardLine = $this->withTenantExecutionContext($tenantId, fn (): VehicleServiceJobLine => app(VehicleServiceLineService::class)->create(
            $rewardJob,
            new VehicleServiceLineData(
                lineSourceType: VehicleServiceLineSourceType::ServiceItem,
                description: 'Free service',
                quantity: '1.000000',
                unitPrice: '100.000000',
                itemId: (int) $context['service']->id,
                uomId: $context['service']->base_uom_id,
            ),
            $this->currentJobVersion($rewardJob),
            $actorId,
            ['offer_assignment_id' => $available['offers'][0]['id']],
        ));
        $this->assertSame('100.000000', (string) $rewardLine->promotion_discount_amount);
        $this->changeStatus($rewardJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($rewardJob, VehicleServiceJobStatus::Completed);
        $rewardInvoice = $this->createServiceInvoice($rewardJob, '2026-06-07');
        $afterReward = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('0.000000', $afterReward['offers'][0]['available_rewards']);

        $secondPaidJob = $this->createJob($context);
        $this->line($secondPaidJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '5.000000', '100.000000');
        $this->changeStatus($secondPaidJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($secondPaidJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($secondPaidJob, '2026-06-07');
        $secondCycle = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('1.000000', $secondCycle['offers'][0]['available_rewards']);

        $this->reverseBillingInvoice($rewardInvoice, $actorId);
        $afterReversal = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('2.000000', $afterReversal['offers'][0]['available_rewards']);
    }

    public function test_count_card_completes_after_one_free_use_and_can_be_assigned_again_from_zero(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $offer = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->create(
            $tenantId, null, $actorId, [
                'code' => 'CARD-ONE', 'name' => 'One service, one free',
                'qualifying_item_id' => (int) $context['service']->id,
                'reward_item_id' => (int) $context['service']->id,
                'paid_quantity' => 1, 'reward_quantity' => 1, 'count_scope' => 'vehicle',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
            ],
        ));
        $template = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->createTemplate(
            $tenantId, null, $actorId, [
                'code' => 'CARD-ONE-DESIGN', 'name' => 'One service count card',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
                'benefits' => [['kind' => 'earned', 'offer_id' => $offer['id']]],
            ],
        ));
        $card = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'CARD-ONE-1',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));

        $paidJob = $this->createJob($context);
        $this->line($paidJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');
        $this->changeStatus($paidJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($paidJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($paidJob, '2026-06-07');
        $available = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('1.000000', $available['offers'][0]['available_rewards']);
        $this->assertSame('1.000000', $available['offers'][0]['progress_quantity']);

        $extraPaidJob = $this->createJob($context);
        $this->line($extraPaidJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');
        $this->changeStatus($extraPaidJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($extraPaidJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($extraPaidJob, '2026-06-07');
        $capped = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('1.000000', $capped['offers'][0]['qualifying_quantity']);
        $this->assertSame('1.000000', $capped['offers'][0]['available_rewards']);

        $rewardJob = $this->createJob($context);
        $rewardLine = $this->line($rewardJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');
        $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->choose(
            $tenantId, null, $actorId, (int) $rewardJob->id, (int) $rewardLine->id,
            $this->currentJobVersion($rewardJob), ['offer_assignment_id' => $available['offers'][0]['id']],
        ));
        $this->changeStatus($rewardJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($rewardJob, VehicleServiceJobStatus::Completed);
        $rewardInvoice = $this->createServiceInvoice($rewardJob, '2026-06-07');
        $this->assertSame('0.000000', (string) $rewardInvoice->grand_total);
        $this->assertDatabaseHas('promotion_offer_assignments', [
            'id' => $available['offers'][0]['id'], 'status' => 'exhausted',
        ]);
        $this->assertDatabaseHas('promotion_cards', ['id' => $card['id'], 'status' => 'exhausted']);

        $next = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'CARD-ONE-2',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));
        $renewed = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertCount(1, $renewed['offers']);
        $this->assertSame($next['id'], $renewed['offers'][0]['card_id']);
        $this->assertSame('0.000000', $renewed['offers'][0]['qualifying_quantity']);

        $this->reverseBillingInvoice($rewardInvoice, $actorId);
        $this->assertDatabaseHas('promotion_offer_assignments', [
            'id' => $available['offers'][0]['id'], 'status' => 'exhausted',
        ]);
        $this->assertDatabaseHas('promotion_offer_assignments', [
            'id' => $renewed['offers'][0]['id'], 'status' => 'active',
        ]);
        $activity = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardActivityService::class)->list(
            $tenantId, null, (int) $context['customer_id'],
        ));
        $firstCard = collect($activity)->firstWhere('id', $card['id']);
        $this->assertSame('review_required', $firstCard['status_label']);
        $invoices = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardActivityService::class)->invoices(
            $tenantId, null, (int) $card['id'],
        ));
        $this->assertCount(2, $invoices['redemptions']);

        $this->travelTo(CarbonImmutable::parse('2027-01-01'));
        $expired = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame([], $expired['cards']);
        $this->assertSame([], $expired['offers']);
        $this->assertSame([], $expired['card_designs']);
        $this->travelBack();
    }

    public function test_unused_offer_can_be_paused_and_deleted_with_lifecycle_history(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $offer = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->create(
            $tenantId, null, $actorId, [
                'code' => 'DELETE-UNUSED', 'name' => 'Unused offer',
                'qualifying_item_id' => (int) $context['service']->id,
                'reward_item_id' => (int) $context['service']->id,
                'paid_quantity' => 5, 'reward_quantity' => 1, 'count_scope' => 'vehicle',
                'starts_on' => '2026-01-01', 'ends_on' => null,
            ],
        ));
        $paused = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->changeStatus(
            $tenantId, null, $actorId, (int) $offer['id'], (int) $offer['row_version'], 'paused',
        ));
        $this->withTenantExecutionContext($tenantId, fn () => app(PromotionOfferService::class)->deleteUnused(
            $tenantId, null, $actorId, (int) $offer['id'], (int) $paused['row_version'],
        ));

        $this->assertFalse(DB::table('promotion_offers')->where('id', $offer['id'])->exists());
        $this->assertSame(['created', 'paused', 'deleted'], DB::table('promotion_offer_lifecycle_events')
            ->where('offer_id', $offer['id'])->orderBy('id')->pluck('action')->all());
    }

    public function test_card_uses_the_best_available_benefit_and_expires(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $template = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->createTemplate(
            $tenantId, null, $actorId, [
                'code' => 'WASH-CARD', 'name' => 'Wash card',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
                'benefits' => [
                    ['kind' => 'direct', 'item_id' => (int) $context['service']->id,
                        'discount_type' => 'free', 'use_limit' => 1],
                    ['kind' => 'direct', 'item_id' => (int) $context['service']->id,
                        'discount_type' => 'percentage', 'discount_rate' => '25', 'use_limit' => 2],
                ],
            ],
        ));
        $availableDesigns = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertContains((int) $template['id'], array_map(
            static fn ($design): int => (int) $design->id,
            $availableDesigns['card_designs'],
        ));
        $card = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'CARD-WASH-1',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));
        $percentage = $template['benefits'][1];
        $firstJob = $this->createJob($context);
        $firstLine = $this->withTenantExecutionContext($tenantId, fn (): VehicleServiceJobLine => app(VehicleServiceLineService::class)->create(
            $firstJob,
            new VehicleServiceLineData(
                lineSourceType: VehicleServiceLineSourceType::ServiceItem,
                description: 'Card service',
                quantity: '1.000000',
                unitPrice: '200.000000',
                itemId: (int) $context['service']->id,
                uomId: $context['service']->base_uom_id,
            ),
            $this->currentJobVersion($firstJob),
            $actorId,
            ['card_id' => $card['id'], 'card_benefit_id' => $percentage['id']],
        ));
        $this->assertSame('200.000000', (string) $firstLine->refresh()->promotion_discount_amount);
        $this->changeStatus($firstJob, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($firstJob, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($firstJob, '2026-06-07');

        $secondJob = $this->createJob($context);
        $secondLine = $this->line($secondJob, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '200.000000');
        $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->choose(
            $tenantId, null, $actorId, (int) $secondJob->id, (int) $secondLine->id,
            $this->currentJobVersion($secondJob), ['card_id' => $card['id'], 'card_benefit_id' => $percentage['id']],
        ));
        $this->assertSame('50.000000', (string) $secondLine->refresh()->promotion_discount_amount);

        $this->travel(1)->years();
        $available = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame([], $available['cards']);
    }

    public function test_issued_card_ends_when_vehicle_customer_changes(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $template = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->createTemplate(
            $tenantId, null, $actorId, [
                'code' => 'OWNER-CARD', 'name' => 'Owner card',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
                'benefits' => [['kind' => 'direct', 'item_id' => (int) $context['service']->id,
                    'discount_type' => 'free', 'use_limit' => 2]],
            ],
        ));
        $card = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'OWNER-CARD-1',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));
        $newCustomerId = $this->customer($tenantId, 'NEW-OWNER');
        $this->withTenantExecutionContext($tenantId, fn () => app(VehicleOwnershipCommandService::class)->create(
            new CreateVehicleOwnershipData(
                (int) $context['vehicle_id'], VehicleOwnerType::Customer, $newCustomerId,
                VehicleOwnershipType::CustomerOwned, now()->addDay()->toDateTimeString(), null, true, null,
            ), $tenantId, null,
        ));

        $this->assertDatabaseHas('promotion_cards', ['id' => $card['id'], 'status' => 'ended', 'row_version' => 2]);
        $this->assertDatabaseHas('promotion_card_lifecycle_events', ['card_id' => $card['id'], 'action' => 'ownership_ended']);
        $available = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, $newCustomerId, (int) $context['vehicle_id'],
        ));
        $this->assertSame([], $available['cards']);
    }

    public function test_card_line_quantity_consumes_remaining_uses_and_ends_card(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $template = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->createTemplate(
            $tenantId, null, $actorId, [
                'code' => 'TWO-USES', 'name' => 'Two uses',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
                'benefits' => [['kind' => 'direct', 'item_id' => (int) $context['service']->id,
                    'discount_type' => 'free', 'use_limit' => 2]],
            ],
        ));
        $card = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'TWO-USES-1',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '2.000000', '200.000000');
        $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->choose(
            $tenantId, null, $actorId, (int) $job->id, (int) $line->id,
            $this->currentJobVersion($job), ['card_id' => $card['id'], 'card_benefit_id' => $template['benefits'][0]['id']],
        ));
        $this->assertSame('400.000000', (string) $line->refresh()->promotion_discount_amount);
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($job, VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($job, '2026-06-07');

        $this->assertDatabaseHas('promotion_cards', ['id' => $card['id'], 'status' => 'exhausted']);
        $available = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame([], $available['cards']);
        $this->reverseBillingInvoice($invoice, $actorId);
        $this->assertDatabaseHas('promotion_cards', ['id' => $card['id'], 'status' => 'active']);
    }

    public function test_card_transfer_keeps_old_vehicle_count_history_without_carrying_progress(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $actorId = $this->cancellationActor($context);
        $offer = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionOfferService::class)->create(
            $tenantId, null, $actorId, [
                'code' => 'TRANSFER-WASH', 'name' => 'Transfer wash offer',
                'qualifying_item_id' => (int) $context['service']->id,
                'reward_item_id' => (int) $context['service']->id,
                'paid_quantity' => 5, 'reward_quantity' => 1, 'count_scope' => 'vehicle',
                'starts_on' => '2026-01-01', 'ends_on' => null,
            ],
        ));
        $template = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->createTemplate(
            $tenantId, null, $actorId, [
                'code' => 'TRANSFER-CARD', 'name' => 'Transfer card',
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
                'benefits' => [['kind' => 'earned', 'offer_id' => $offer['id']]],
            ],
        ));
        $card = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->issue(
            $tenantId, null, $actorId, [
                'template_id' => $template['id'], 'card_number' => 'TRANSFER-1',
                'customer_id' => $context['customer_id'], 'vehicle_id' => $context['vehicle_id'],
            ],
        ));
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($job, VehicleServiceJobStatus::Completed);
        $this->createServiceInvoice($job, '2026-06-07');

        $nextVehicleId = $this->vehicle($tenantId, (int) $context['customer_id'], 'TRANSFER-TO');
        $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionCardService::class)->transfer(
            $tenantId, null, $actorId, (int) $card['id'], $nextVehicleId, (int) $card['row_version'], 'Manager approved transfer',
        ));
        $next = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], $nextVehicleId,
        ));
        $old = $this->withTenantExecutionContext($tenantId, fn (): array => app(PromotionRuntimeService::class)->available(
            $tenantId, null, (int) $context['customer_id'], (int) $context['vehicle_id'],
        ));
        $this->assertSame('0.000000', $next['offers'][0]['progress_quantity']);
        $this->assertSame([], $old['offers']);
        $this->assertSame(1, DB::table('promotion_qualification_events')->count());
        $this->assertSame(2, DB::table('promotion_offer_assignments')->where('card_id', $card['id'])->count());
    }

    public function test_line_item_search_prioritizes_name_prefixes_across_item_types(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '1.000000');
        $this->withTenantExecutionContext((int) $context['tenant_id'], function () use ($context): void {
            $context['stock']->forceFill(['name' => 'ACURA WIPER WASH'])->save();
            $context['service']->forceFill(['name' => 'WASH & VACUUM'])->save();
            $context['labour']->forceFill(['name' => 'WASH LABOUR'])->save();
        });

        $result = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => app(VehicleServiceLineItemLookupService::class)->search(
                tenantId: (int) $context['tenant_id'],
                organizationUnitId: null,
                search: 'wash',
                page: 1,
                perPage: 20,
                includeBatchOptions: false,
            ),
        );

        $this->assertSame(
            ['WASH & VACUUM', 'WASH LABOUR', 'ACURA WIPER WASH'],
            array_map(fn (array $option): string => (string) $option['model']->name, $result['options']),
        );
    }

    public function test_line_item_search_hides_unavailable_stock_without_hiding_other_item_types(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $this->withTenantExecutionContext($tenantId, function () use ($context): void {
            $context['stock']->forceFill(['name' => 'FILTERABLE STOCK'])->save();
            $context['service']->forceFill(['name' => 'FILTERABLE SERVICE'])->save();
            $context['labour']->forceFill(['name' => 'FILTERABLE LABOUR'])->save();
        });

        $search = fn (string $term): array => $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServiceLineItemLookupService::class)->search(
                tenantId: $tenantId,
                organizationUnitId: null,
                search: $term,
                page: 1,
                perPage: 1,
                includeBatchOptions: false,
            ),
        );

        $unavailable = $search('FILTERABLE STOCK');
        $this->assertSame([], $unavailable['options']);
        $this->assertSame(0, $unavailable['meta']['total']);
        $this->assertTrue($unavailable['meta']['unavailable_stock_matches']);
        $this->assertFalse($search('UNKNOWN ITEM')['meta']['unavailable_stock_matches']);

        $otherTypes = $search('FILTERABLE');
        $this->assertSame(2, $otherTypes['meta']['total']);
        $this->assertFalse($otherTypes['meta']['unavailable_stock_matches']);

        $this->receiveStock($context, '1.000000');
        $available = $search('FILTERABLE STOCK');
        $this->assertSame(1, $available['meta']['total']);
        $this->assertSame((int) $context['stock']->getKey(), (int) $available['options'][0]['model']->getKey());
        $this->assertFalse($available['meta']['unavailable_stock_matches']);

        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000');
        $this->assertSame([], $search('FILTERABLE STOCK')['options']);
    }

    public function test_line_item_search_only_returns_batches_with_available_stock(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $item = $this->item($tenantId, 'BATCH-LOOKUP', ItemType::Stock, true, $context['uom_id'], TrackingType::Batch);
        $batch = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(BatchTrackingService::class)->create($tenantId, (int) $item->getKey(), 'BATCH-LOOKUP-ONE'),
        );
        $search = fn (): array => $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServiceLineItemLookupService::class)->search(
                tenantId: $tenantId,
                organizationUnitId: null,
                search: 'BATCH-LOOKUP',
                page: 1,
                perPage: 20,
                includeBatchOptions: true,
            ),
        );

        $unavailable = $search();
        $this->assertSame([], $unavailable['options']);
        $this->assertTrue($unavailable['meta']['unavailable_stock_matches']);

        $this->withTenantExecutionContext($tenantId, function () use ($context, $item, $batch): void {
            app(StockMovementService::class)->record(new StockMovementData(
                tenantId: (int) $context['tenant_id'],
                movementDate: '2026-06-07',
                movementType: InventoryMovementType::Receipt,
                direction: InventoryDirection::In,
                itemId: (int) $item->getKey(),
                warehouseId: $context['warehouse_id'],
                warehouseLocationId: $context['warehouse_location_id'],
                quantity: '1.000000',
                unitCost: '10.000000',
                batchId: (int) $batch->getKey(),
            ));
        });

        $available = $search();
        $this->assertSame(1, $available['meta']['total']);
        $this->assertSame((int) $batch->getKey(), (int) $available['options'][0]['model']->getKey());
    }

    public function test_create_service_job_inspection_and_mixed_lines_use_decimal_totals(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '2.000000');
        $job = $this->createJob($context, VehicleServiceCommissionType::Percentage, '10.000000');
        $inspection = $this->saveInspection($job, new VehicleServiceInspectionData(
            customerComplaint: 'Brake noise',
            inspectionNotes: 'Front pads worn',
            diagnosis: 'Replace front pads',
            odometerReading: '12500.500000',
            fuelLevel: 'half',
        ));

        $inventory = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '2.000000', '100.000000');
        $external = $this->line($job, VehicleServiceLineSourceType::ExternalItem, null, '1.000000', '50.000000', description: 'Outside gasket');
        $customerSupplied = $this->line(
            $job,
            VehicleServiceLineSourceType::ExternalItem,
            null,
            '1.000000',
            '500.000000',
            customerSupplied: true,
            description: 'Customer supplied oil',
        );
        $service = $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceLineService::class)->create($job, new VehicleServiceLineData(
                lineSourceType: VehicleServiceLineSourceType::ServiceItem,
                description: 'Brake service',
                quantity: '1.000000',
                unitPrice: '200.000000',
                itemId: (int) $context['service']->getKey(),
                discountCalculationType: 'percentage',
                discountRate: '10.000000',
                taxCalculationType: 'percentage',
                taxRate: '15.000000',
                chargeCalculationType: 'fixed',
                chargeAmount: '5.000000',
            )),
        );

        $job = $this->refreshJob($job);
        $this->assertSame('Brake noise', $inspection->customer_complaint);
        $this->assertSame('200.000000', (string) $inventory->line_total);
        $this->assertSame('50.000000', (string) $external->line_total);
        $this->assertFalse((bool) $customerSupplied->is_billable);
        $this->assertSame('215.000000', (string) $service->line_total);
        $this->assertSame('450.000000', (string) $job->subtotal);
        $this->assertSame('20.000000', (string) $job->discount_total);
        $this->assertSame('30.000000', (string) $job->tax_total);
        $this->assertSame('5.000000', (string) $job->charge_total);
        $this->assertSame('465.000000', (string) $job->grand_total);
        $this->assertSame('46.500000', (string) $job->supervisor_commission_amount);
    }

    public function test_next_service_date_defaults_to_null_when_omitted(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);

        $this->assertSame('2026-06-07', $job->job_date->toDateString());
        $this->assertNull($job->next_service_date);

        $resource = (new VehicleServiceJobResource($job))->resolve(request());
        $this->assertNull($resource['next_service_date']);
    }

    public function test_next_service_date_can_be_customized_or_explicitly_left_empty_and_updated(): void
    {
        $context = $this->context();

        $jobWithCustom = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
                tenantId: $context['tenant_id'],
                jobDate: '2026-06-07',
                customerId: $context['customer_id'],
                vehicleId: $context['vehicle_id'],
                nextServiceDate: '2026-09-15',
                nextServiceDateProvided: true,
                odometerReading: '12000.000000',
            )),
        );
        $this->assertSame('2026-09-15', $jobWithCustom->next_service_date?->toDateString());

        $jobWithNull = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
                tenantId: $context['tenant_id'],
                jobDate: '2026-06-07',
                customerId: $context['customer_id'],
                vehicleId: $context['vehicle_id'],
                nextServiceDate: null,
                nextServiceDateProvided: true,
                odometerReading: '12000.000000',
            )),
        );
        $this->assertNull($jobWithNull->next_service_date);

        $updatedJob = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->update(
                $jobWithCustom,
                new VehicleServiceJobData(
                    tenantId: $context['tenant_id'],
                    jobDate: '2026-06-07',
                    customerId: $context['customer_id'],
                    vehicleId: $context['vehicle_id'],
                    nextServiceDate: null,
                    nextServiceDateProvided: true,
                    odometerReading: '12000.000000',
                ),
            ),
        );
        $this->assertNull($updatedJob->next_service_date);

        $repopulatedJob = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->update(
                $updatedJob,
                new VehicleServiceJobData(
                    tenantId: $context['tenant_id'],
                    jobDate: '2026-06-07',
                    customerId: $context['customer_id'],
                    vehicleId: $context['vehicle_id'],
                    nextServiceDate: '2026-10-01',
                    nextServiceDateProvided: true,
                    odometerReading: '12000.000000',
                ),
            ),
        );
        $this->assertSame('2026-10-01', $repopulatedJob->next_service_date?->toDateString());
    }

    public function test_next_service_date_validation_via_http_endpoint(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);

        $basePayload = [
            'tenant_id' => $context['tenant_id'],
            'job_date' => '2026-06-07',
            'type' => 'full_service',
            'customer_id' => $context['customer_id'],
            'vehicle_id' => $context['vehicle_id'],
            'supervisor_employee_id' => $context['supervisor_employee_id'],
            'odometer_reading' => '12000.000000',
            'manual_job_card' => 'MJC-VAL-DATE',
        ];

        // 1. next_service_date before job_date fails validation
        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', array_merge($basePayload, [
            'next_service_date' => '2026-06-01',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('next_service_date');

        // 2. next_service_date with invalid format fails validation
        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', array_merge($basePayload, [
            'next_service_date' => 'not-a-date',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('next_service_date');

        // 3. valid next_service_date succeeds and is returned in the resource
        $response = $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', array_merge($basePayload, [
            'next_service_date' => '2026-07-15',
        ]))->assertCreated();

        $this->assertSame('2026-07-15', $response->json('data.next_service_date'));
    }

    public function test_whole_job_discount_combines_with_line_discounts_and_keeps_immutable_revisions(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceLineService::class)->create($job, new VehicleServiceLineData(
                lineSourceType: VehicleServiceLineSourceType::ServiceItem,
                description: 'Discounted service',
                quantity: '1.000000',
                unitPrice: '200.000000',
                itemId: (int) $context['service']->getKey(),
                discountCalculationType: 'percentage',
                discountRate: '10.000000',
            )),
        );

        $job = $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceJobDiscountService::class)->set(
                $this->refreshJob($job),
                new VehicleServiceJobDiscountData(
                    calculationType: VehicleServiceDiscountCalculationType::Percentage,
                    rate: '10.000000',
                    fixedAmount: '0.000000',
                    reason: 'Approved loyalty discount',
                ),
            ),
        );

        $this->assertSame('200.000000', (string) $job->subtotal);
        $this->assertSame('20.000000', (string) $job->line_discount_total);
        $this->assertSame('180.000000', (string) $job->job_discount_base);
        $this->assertSame('18.000000', (string) $job->job_discount_amount);
        $this->assertSame('38.000000', (string) $job->discount_total);
        $this->assertSame('162.000000', (string) $job->grand_total);

        $this->line($job, VehicleServiceLineSourceType::ExternalItem, null, '1.000000', '100.000000');
        $job = $this->refreshJob($job);
        $this->assertSame('280.000000', (string) $job->job_discount_base);
        $this->assertSame('28.000000', (string) $job->job_discount_amount);
        $this->assertSame('252.000000', (string) $job->grand_total);

        $job = $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceJobDiscountService::class)->remove(
                $job,
                'Customer no longer qualifies',
            ),
        );
        $this->assertSame('0.000000', (string) $job->job_discount_amount);
        $this->assertSame('280.000000', (string) $job->grand_total);
        $this->assertSame(2, $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn (): int => VehicleServiceJobDiscount::query()
                ->where('vehicle_service_job_id', $job->getKey())
                ->count(),
        ));
    }

    public function test_supervisor_and_employee_fixed_and_percentage_commissions(): void
    {
        $context = $this->context();
        $fixedJob = $this->createJob($context, VehicleServiceCommissionType::Fixed, '75.000000');
        $line = $this->line($fixedJob, VehicleServiceLineSourceType::LabourItem, $context['labour'], '2.000000', '100.000000');
        $fixed = $this->assignEmployee($fixedJob, $line, new VehicleServiceEmployeeAssignmentData(
            employeeId: $context['employee_id'],
            commissionType: VehicleServiceCommissionType::Fixed,
            commissionValue: '25.000000',
        ));
        $percentage = $this->assignEmployee($fixedJob, $line, new VehicleServiceEmployeeAssignmentData(
            employeeId: $context['helper_employee_id'],
            commissionType: VehicleServiceCommissionType::Percentage,
            commissionValue: '12.500000',
        ));

        $this->assertSame('75.000000', (string) $this->refreshJob($fixedJob)->supervisor_commission_amount);
        $this->assertSame('25.000000', (string) $fixed->commission_amount);
        $this->assertSame('25.000000', (string) $percentage->commission_amount);
    }

    public function test_job_supervisor_must_have_the_supervisor_designation(): void
    {
        $context = $this->context();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only employees with the Supervisor designation can supervise service jobs.');

        $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
                tenantId: $context['tenant_id'],
                jobDate: '2026-06-07',
                customerId: $context['customer_id'],
                vehicleId: $context['vehicle_id'],
                supervisorEmployeeId: $context['employee_id'],
                odometerReading: '12000.000000',
            )),
        );
    }

    public function test_employee_assignment_is_restricted_to_service_labour_and_service_combo_children(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);
        $inventory = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000');
        $external = $this->line($job, VehicleServiceLineSourceType::ExternalItem, null, '1.000000', '20.000000');
        $service = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');

        foreach ([$inventory, $external] as $line) {
            try {
                $this->assignEmployee($job, $line, new VehicleServiceEmployeeAssignmentData($context['employee_id']));
                $this->fail('Expected non-service employee assignment to fail.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Employees can only be assigned to service or labour lines.', $exception->getMessage());
            }
        }

        $allowed = $this->assignEmployee($job, $service, new VehicleServiceEmployeeAssignmentData($context['employee_id']));
        $this->assertSame($context['employee_id'], (int) $allowed->employee_id);
    }

    public function test_combo_parent_expands_children_with_inventory_and_workforce_flags(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '6.000000');
        $combo = $this->item($context['tenant_id'], 'COMBO', ItemType::Combo, false, $context['uom_id']);
        DB::table('item_bundles')->insert([
            [
                'tenant_id' => $context['tenant_id'],
                'parent_item_id' => $combo->getKey(),
                'child_item_id' => $context['stock']->getKey(),
                'quantity' => '2.000000',
                'uom_id' => $context['uom_id'],
                'line_type' => 'item',
                'unit_cost' => '0.000000',
                'uses_job_supervisor' => false,
                'is_required' => true,
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $context['tenant_id'],
                'parent_item_id' => $combo->getKey(),
                'child_item_id' => $context['labour']->getKey(),
                'quantity' => '1.000000',
                'uom_id' => $context['uom_id'],
                'line_type' => 'labour',
                'unit_cost' => '125.000000',
                'uses_job_supervisor' => false,
                'is_required' => true,
                'sort_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $job = $this->createJob($context);
        $parent = $this->line($job, VehicleServiceLineSourceType::ComboParent, $combo, '3.000000', '500.000000');
        $children = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => $parent->children()->with('item')->orderBy('line_number')->get(),
        );

        $this->assertCount(2, $children);
        $this->assertSame('6.000000', (string) $children[0]->quantity);
        $this->assertTrue((bool) $children[0]->is_inventory_tracked);
        $this->assertFalse((bool) $children[0]->is_employee_assignable);
        $this->assertFalse((bool) $children[0]->is_billable);
        $this->assertTrue((bool) $children[1]->is_employee_assignable);
        $this->assertFalse((bool) $children[1]->is_billable);
        $this->assertSame('125.000000', (string) $children[1]->unit_cost);
        $this->assertFalse((bool) $children[1]->uses_job_supervisor);
        $this->assertSame('0.000000', (string) $children[1]->unit_price);
        $this->assertSame('0.000000', (string) $children[1]->line_total);
        $this->assertSame('1500.000000', (string) $this->refreshJob($job)->grand_total);

        $workforceLine = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => (new VehicleServiceJobLineResource($children[1]->load('parent')))->resolve(),
        );
        $this->assertSame($parent->getKey(), $workforceLine['parent_line']['id']);
        $this->assertSame($parent->description, $workforceLine['parent_line']['description']);

        $assignment = $this->assignEmployee(
            $job,
            $children[1],
            new VehicleServiceEmployeeAssignmentData($context['employee_id']),
        );
        $this->assertSame($children[1]->getKey(), $assignment->vehicle_service_job_line_id);
        $this->assertSame('375.000000', (string) $assignment->commission_amount);
        $this->assertSame('375.000000', (string) $this->refreshJob($job)->commission_cost_total);

        $currentJob = $this->refreshJob($job);
        $updatedParent = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJobLine => app(VehicleServiceLineService::class)->update(
                $currentJob,
                $parent,
                new VehicleServiceLineData(
                    lineSourceType: VehicleServiceLineSourceType::ComboParent,
                    description: (string) $parent->description,
                    quantity: '2.000000',
                    unitPrice: (string) $parent->unit_price,
                    itemId: (int) $combo->getKey(),
                    uomId: $context['uom_id'],
                ),
                (int) $currentJob->row_version,
            ),
        );
        $rescaledChildren = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => $updatedParent->children()->with('employeeAssignments')->orderBy('line_number')->get(),
        );
        $rescaledAssignment = $rescaledChildren[1]->employeeAssignments->firstOrFail();

        $this->assertSame('4.000000', (string) $rescaledChildren[0]->quantity);
        $this->assertSame('2.000000', (string) $rescaledChildren[1]->quantity);
        $this->assertSame('250.000000', (string) $rescaledAssignment->commission_value);
        $this->assertSame('250.000000', (string) $rescaledAssignment->commission_amount);
        $this->assertSame('1000.000000', (string) $this->refreshJob($job)->grand_total);
        $this->assertSame('250.000000', (string) $this->refreshJob($job)->commission_cost_total);

        $this->expectException(InvalidArgumentException::class);
        $this->assignEmployee(
            $job,
            $parent,
            new VehicleServiceEmployeeAssignmentData($context['employee_id']),
        );
    }

    public function test_combo_labour_cost_is_snapshotted_before_later_bundle_changes(): void
    {
        $context = $this->context();
        $combo = $this->item($context['tenant_id'], 'COMBO-NO-PRICE', ItemType::Combo, false, $context['uom_id']);
        $bundleId = (int) DB::table('item_bundles')->insertGetId([
            'tenant_id' => $context['tenant_id'],
            'parent_item_id' => $combo->getKey(),
            'child_item_id' => $context['labour']->getKey(),
            'quantity' => '1.000000',
            'uom_id' => $context['uom_id'],
            'line_type' => 'labour',
            'unit_cost' => '80.000000',
            'uses_job_supervisor' => false,
            'is_required' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $job = $this->createJob($context);
        $parent = $this->line($job, VehicleServiceLineSourceType::ComboParent, $combo, '1.000000', '500.000000');
        $child = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJobLine => $parent->children()->firstOrFail(),
        );
        DB::table('item_bundles')->where('id', $bundleId)->update([
            'unit_cost' => '120.000000',
            'uses_job_supervisor' => true,
        ]);

        $assignment = $this->assignEmployee(
            $job,
            $child,
            new VehicleServiceEmployeeAssignmentData($context['helper_employee_id']),
        );

        $this->assertSame('80.000000', (string) $child->unit_cost);
        $this->assertFalse((bool) $child->uses_job_supervisor);
        $this->assertSame('helper', $assignment->role_type);
        $this->assertSame('80.000000', (string) $assignment->commission_amount);
    }

    public function test_combo_supervisor_labour_uses_job_supervisor_and_replaces_global_commission(): void
    {
        $context = $this->context();
        $alternateSupervisorEmployeeId = $this->employee(
            $context['tenant_id'],
            'EMP-ALT-SUPERVISOR',
            $context['supervisor_designation_id'],
        );
        $combo = $this->item($context['tenant_id'], 'COMBO-SUPERVISOR', ItemType::Combo, false, $context['uom_id']);
        DB::table('item_bundles')->insert([
            'tenant_id' => $context['tenant_id'],
            'parent_item_id' => $combo->getKey(),
            'child_item_id' => $context['labour']->getKey(),
            'quantity' => '1.000000',
            'uom_id' => $context['uom_id'],
            'line_type' => 'labour',
            'unit_cost' => '60.000000',
            'uses_job_supervisor' => true,
            'is_required' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $job = $this->createJob($context, VehicleServiceCommissionType::Fixed, '25.000000');
        $parent = $this->line($job, VehicleServiceLineSourceType::ComboParent, $combo, '1.000000', '500.000000');
        $child = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJobLine => $parent->children()->firstOrFail(),
        );

        $assignment = $this->assignEmployee(
            $job,
            $child,
            new VehicleServiceEmployeeAssignmentData($context['supervisor_employee_id']),
        );
        $job = $this->refreshJob($job);

        $this->assertSame($context['supervisor_employee_id'], $assignment->employee_id);
        $this->assertSame('supervisor', $assignment->role_type);
        $this->assertSame('60.000000', (string) $job->supervisor_commission_amount);
        $this->assertSame('60.000000', (string) $job->commission_cost_total);
        $this->assertSame('440.000000', (string) $job->net_after_commission);

        try {
            $this->assignEmployee(
                $job,
                $child,
                new VehicleServiceEmployeeAssignmentData($alternateSupervisorEmployeeId),
            );
            $this->fail('Expected an alternate supervisor assignment to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'This labour line must use the Job Card supervisor.',
                $exception->getMessage(),
            );
        }
    }

    public function test_workforce_batch_allows_same_employee_on_different_lines_but_not_twice_on_one_line(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $combo = $this->item($context['tenant_id'], 'COMBO-WORKFORCE', ItemType::Combo, false, $context['uom_id']);
        $otherLabour = $this->item($context['tenant_id'], 'LABOUR-WORKFORCE', ItemType::Labour, false, $context['uom_id']);
        DB::table('item_bundles')->insert([
            [
                'tenant_id' => $context['tenant_id'],
                'parent_item_id' => $combo->getKey(),
                'child_item_id' => $context['labour']->getKey(),
                'quantity' => '1.000000',
                'uom_id' => $context['uom_id'],
                'line_type' => 'labour',
                'unit_cost' => '50.000000',
                'uses_job_supervisor' => false,
                'is_required' => true,
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $context['tenant_id'],
                'parent_item_id' => $combo->getKey(),
                'child_item_id' => $otherLabour->getKey(),
                'quantity' => '1.000000',
                'uom_id' => $context['uom_id'],
                'line_type' => 'labour',
                'unit_cost' => '50.000000',
                'uses_job_supervisor' => false,
                'is_required' => true,
                'sort_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $job = $this->createJob($context);
        $parent = $this->line($job, VehicleServiceLineSourceType::ComboParent, $combo, '1.000000', '100.000000');
        [$firstLine, $secondLine] = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => $parent->children()->orderBy('line_number')->get()->all(),
        );
        $url = "/api/v1/vehicle-service/jobs/{$job->getKey()}/employees/batch";

        $this->tenantPostJson($context['tenant_id'], $url, [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'lines' => [
                ['line_id' => $firstLine->getKey(), 'employee_ids' => [$context['employee_id']]],
                ['line_id' => $secondLine->getKey(), 'employee_ids' => [$context['employee_id']]],
            ],
        ])->assertCreated();

        $this->assertSame(1, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $firstLine->employeeAssignments()->count(),
        ));
        $this->assertSame(1, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $secondLine->employeeAssignments()->count(),
        ));

        $this->tenantPostJson($context['tenant_id'], $url, [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'lines' => [
                ['line_id' => $firstLine->getKey(), 'employee_ids' => [
                    $context['helper_employee_id'],
                    $context['helper_employee_id'],
                ]],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines.0.employee_ids.1');

        $this->assertSame(1, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $firstLine->employeeAssignments()->count(),
        ));
    }

    public function test_workforce_batch_assignment_is_atomic_and_bumps_job_version_once(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $firstLine = $this->line(
            $job,
            VehicleServiceLineSourceType::LabourItem,
            $context['labour'],
            '1.000000',
            '100.000000',
            description: 'First batch labour line',
        );
        $beforeVersion = $this->currentJobVersion($job);

        $created = $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceEmployeeAssignmentService::class)->createBatch(
                $job,
                [
                    new VehicleServiceEmployeeAssignmentBatchEntryData(
                        (int) $firstLine->getKey(),
                        new VehicleServiceEmployeeAssignmentData(
                            $context['employee_id'],
                            commissionType: VehicleServiceCommissionType::Fixed,
                            commissionValue: '150.000000',
                        ),
                    ),
                    new VehicleServiceEmployeeAssignmentBatchEntryData(
                        (int) $firstLine->getKey(),
                        new VehicleServiceEmployeeAssignmentData(
                            $context['helper_employee_id'],
                            commissionType: VehicleServiceCommissionType::Fixed,
                            commissionValue: '150.000000',
                        ),
                    ),
                ],
                $beforeVersion,
            ),
        );

        $this->assertCount(2, $created);
        $this->assertSame(
            ['75.000000', '75.000000'],
            $created->pluck('commission_amount')->map(static fn ($amount): string => (string) $amount)->all(),
        );
        $this->assertSame($beforeVersion + 1, $this->currentJobVersion($job));

        $rollbackJob = $this->createJob($context);
        $rollbackLine = $this->line(
            $rollbackJob,
            VehicleServiceLineSourceType::LabourItem,
            $context['labour'],
            '1.000000',
            '100.000000',
            description: 'Rollback batch labour line',
        );

        try {
            $this->withTenantExecutionContext(
                (int) $rollbackJob->tenant_id,
                fn () => app(VehicleServiceEmployeeAssignmentService::class)->createBatch(
                    $rollbackJob,
                    [
                        new VehicleServiceEmployeeAssignmentBatchEntryData(
                            (int) $rollbackLine->getKey(),
                            new VehicleServiceEmployeeAssignmentData($context['employee_id']),
                        ),
                        new VehicleServiceEmployeeAssignmentBatchEntryData(
                            999999,
                            new VehicleServiceEmployeeAssignmentData($context['helper_employee_id']),
                        ),
                    ],
                    $this->currentJobVersion($rollbackJob),
                ),
            );
            $this->fail('Expected an invalid batch line to reject the complete assignment batch.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'One or more workforce lines do not belong to the service job.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, $rollbackLine->employeeAssignments()->count());
    }

    public function test_inventory_reservation_prevents_overbooking_and_manual_recovery_can_issue_reserved_line(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '5.000000');
        $job = $this->createJob($context);
        $inventory = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '2.000000', '20.000000');
        $this->line($job, VehicleServiceLineSourceType::ExternalItem, null, '1.000000', '10.000000');
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '100.000000');

        $issued = $this->issueInventory($job, $context['warehouse_id'], $context['warehouse_location_id']);
        $this->assertCount(1, $issued);
        $this->assertSame($inventory->getKey(), $issued[0]->source_line_id);
        $movementCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => InventoryMovement::query()->where('source_type', 'vehicle_service_job')->count(),
        );
        $this->assertSame(1, $movementCount);
        $availability = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => app(StockAvailabilityService::class)->availability(new StockBalanceData(
                $context['tenant_id'],
                (int) $context['stock']->getKey(),
                $context['warehouse_id'],
            )),
        );
        $this->assertSame('3.000000', $availability->quantityAvailable);

        $secondJob = $this->createJob($context);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Inventory reservation quantity cannot exceed available stock.');
        $this->line($secondJob, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '4.000000', '20.000000');
    }

    public function test_line_update_and_delete_keep_reservations_and_available_stock_consistent(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '5.000000');
        $job = $this->createJob($context);
        $line = $this->line(
            $job,
            VehicleServiceLineSourceType::InventoryItem,
            $context['stock'],
            '2.000000',
            '20.000000',
        );

        $updatedJob = $this->refreshJob($job);
        $line = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJobLine => app(VehicleServiceLineService::class)->update(
                $updatedJob,
                $line,
                new VehicleServiceLineData(
                    lineSourceType: VehicleServiceLineSourceType::InventoryItem,
                    description: (string) $line->description,
                    quantity: '1.000000',
                    unitPrice: (string) $line->unit_price,
                    itemId: (int) $context['stock']->getKey(),
                    uomId: $context['uom_id'],
                    unitCost: (string) $line->unit_cost,
                ),
                (int) $updatedJob->row_version,
            ),
        );

        $this->withTenantExecutionContext((int) $context['tenant_id'], function () use ($context, $job, $line): void {
            $this->assertSame(1, InventoryReservation::query()
                ->where('source_id', $job->getKey())
                ->where('source_line_id', $line->getKey())
                ->where('status', 'active')
                ->count());
            $this->assertSame(1, InventoryReservation::query()
                ->where('source_id', $job->getKey())
                ->where('source_line_id', $line->getKey())
                ->where('status', 'released')
                ->count());
            $this->assertSame('4.000000', app(StockAvailabilityService::class)->availability(new StockBalanceData(
                $context['tenant_id'],
                (int) $context['stock']->getKey(),
                $context['warehouse_id'],
            ))->quantityAvailable);
        });

        $updatedJob = $this->refreshJob($job);
        $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => app(VehicleServiceLineService::class)->delete(
                $updatedJob,
                $line,
                (int) $updatedJob->row_version,
            ),
        );

        $this->withTenantExecutionContext((int) $context['tenant_id'], function () use ($context, $job, $line): void {
            $this->assertSame(0, InventoryReservation::query()
                ->where('source_id', $job->getKey())
                ->where('source_line_id', $line->getKey())
                ->where('status', 'active')
                ->count());
            $this->assertSame(2, InventoryReservation::query()
                ->where('source_id', $job->getKey())
                ->where('source_line_id', $line->getKey())
                ->where('status', 'released')
                ->count());
            $this->assertSame('5.000000', app(StockAvailabilityService::class)->availability(new StockBalanceData(
                $context['tenant_id'],
                (int) $context['stock']->getKey(),
                $context['warehouse_id'],
            ))->quantityAvailable);
        });
    }

    public function test_invoice_contains_only_billable_lines_and_prevents_duplicate_full_invoice(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $billable = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '250.000000');
        $customerItem = $this->line(
            $job,
            VehicleServiceLineSourceType::ExternalItem,
            null,
            '1.000000',
            '999.000000',
            customerSupplied: true,
        );
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
        $this->assertSame('250.000000', (string) $invoice->grand_total);
        $this->assertCount(1, $invoice->lines);
        $this->assertSame($billable->getKey(), $invoice->lines->first()->source_line_id);
        $sourceLineCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => InvoiceSourceLine::query()->where('source_line_id', $customerItem->getKey())->count(),
        );
        $linkCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => VehicleServiceInvoiceLink::query()->where('vehicle_service_job_id', $job->getKey())->count(),
        );
        $this->assertSame(0, $sourceLineCount);
        $this->assertSame(1, $linkCount);
        $this->assertSame(InvoiceStatus::Posted, $invoice->status);
        $this->assertNotNull($invoice->posted_at);
        $this->assertSame(VehicleServiceJobStatus::Invoiced, $this->refreshJob($job)->status);

        $method = $this->paymentMethod($context);
        $paymentJob = $this->refreshJob($job);
        $payment = $this->prepareServicePayment(
            $paymentJob,
            new VehicleServicePaymentData(
                expectedVersion: $this->currentJobVersion($paymentJob),
                invoiceId: (int) $invoice->getKey(),
                paymentDate: '2026-06-07',
                lines: [new VehicleServicePaymentLineData('100.000000', (int) $method->getKey())],
            ),
        );
        $this->assertSame(PaymentType::ServiceReceipt, $payment->paymentType);
        $this->assertCount(1, $payment->allocations);
        $paymentCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => Payment::query()->count(),
        );
        $this->assertSame(0, $paymentCount);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No billable service job lines remain to invoice.');
        $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
    }

    public function test_service_invoice_prints_immutable_job_vehicle_and_mileage_references_in_purchaser_box(): void
    {
        $context = $this->context();
        DB::table('vehicles')->where('id', $context['vehicle_id'])->update([
            'odometer_unit' => 'km',
            'updated_at' => now(),
        ]);
        $job = $this->createJob($context, nextServiceMileage: '17000.000000');
        $vehicleNumber = (string) DB::table('vehicles')
            ->where('id', $context['vehicle_id'])
            ->value('registration_number');
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '250.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
        $expectedFields = [
            ['label' => 'Job No', 'value' => (string) $job->job_number],
            ['label' => 'Vehicle No', 'value' => $vehicleNumber],
            ['label' => 'Current Mileage', 'value' => '12,000 km'],
            ['label' => 'Next Service Mileage', 'value' => '17,000 km'],
        ];

        DB::table('vehicle_service_jobs')->where('id', $job->getKey())->update([
            'job_number' => 'CHANGED-JOB',
            'odometer_reading' => '99000.000000',
            'next_service_mileage' => '199000.000000',
            'updated_at' => now(),
        ]);
        DB::table('vehicles')->where('id', $context['vehicle_id'])->update([
            'registration_number' => 'CHANGED-VEHICLE',
            'odometer_unit' => 'mi',
            'updated_at' => now(),
        ]);

        $printData = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            function () use ($invoice): array {
                $invoice = Invoice::query()
                    ->with(['tenant', 'organizationUnit', 'lines', 'documentSnapshot'])
                    ->findOrFail($invoice->getKey());

                return app(InvoicePrintService::class)->viewData($invoice, mode: 'pdf');
            },
        );
        $document = $printData['document'];
        $html = view('invoice.print', $printData)->render();

        $this->assertSame($expectedFields, $document['purchaser_reference_fields']);
        $this->assertStringContainsString('Job No:</span> '.$expectedFields[0]['value'], $html);
        $this->assertStringContainsString('Vehicle No:</span> '.$vehicleNumber, $html);
        $this->assertStringContainsString('Current Mileage:</span> 12,000 km', $html);
        $this->assertStringContainsString('Next Service Mileage:</span> 17,000 km', $html);
        $this->assertStringNotContainsString('CHANGED-JOB', $html);
        $this->assertStringNotContainsString('CHANGED-VEHICLE', $html);
        $this->assertStringNotContainsString('99,000 mi', $html);
        $this->assertStringNotContainsString('199,000 mi', $html);
    }

    public function test_job_cannot_start_without_an_active_service_line(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Add at least one active job line before starting this service job.');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
    }

    public function test_quick_completion_posts_invoice_from_draft_without_fake_intermediate_statuses(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '20.000000');

        $response = $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/complete-and-bill", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
        ])->assertOk();

        $invoice = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): Invoice => Invoice::query()->findOrFail($response->json('data.invoice_id')),
        );
        $this->assertSame(InvoiceStatus::Posted, $invoice->status);
        $this->assertSame($job->job_date->toDateString(), $invoice->invoice_date->toDateString());
        $this->assertSame($job->job_date->toDateString(), CarbonImmutable::parse((string) DB::table('invoice_posting_plans')
            ->where('invoice_id', $invoice->getKey())->value('posting_date'))->toDateString());
        $this->assertSame(VehicleServiceJobStatus::Invoiced, $this->refreshJob($job)->status);
        $this->assertEqualsCanonicalizing(['draft', 'completed', 'invoiced'], $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => $job->statusHistories()->get()
                ->map(fn ($history): string => $history->new_status->value)
                ->all(),
        ));
    }

    public function test_quick_completion_issues_reserved_stock_before_posting_the_invoice(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000');

        $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/complete-and-bill", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
        ])->assertOk();

        $this->assertNotNull($line->refresh()->inventory_movement_id);
        $this->assertSame($job->job_date->toDateString(), CarbonImmutable::parse((string) DB::table('inventory_movements')
            ->where('id', $line->inventory_movement_id)->value('movement_date'))->toDateString());
        $this->assertSame(VehicleServiceJobStatus::Invoiced, $this->refreshJob($job)->status);
    }

    public function test_job_date_cannot_change_after_stock_reservation(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Service job date cannot change after stock or billing records exist.');
        $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->update(
                $job,
                new VehicleServiceJobData(
                    tenantId: $context['tenant_id'],
                    jobDate: '2026-06-06',
                    customerId: $context['customer_id'],
                    vehicleId: $context['vehicle_id'],
                    odometerReading: '12000.000000',
                ),
                $this->currentJobVersion($job),
            ),
        );
    }

    public function test_quick_completion_without_a_billable_line_rolls_back_the_job(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000', true);
        $version = $this->currentJobVersion($job);

        $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/complete-and-bill", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $version,
        ])->assertUnprocessable()
            ->assertJsonPath('error.message', 'Add at least one billable job line before completing and billing this job.');

        $this->assertSame(VehicleServiceJobStatus::Draft, $this->refreshJob($job)->status);
        $this->assertSame($version, $this->currentJobVersion($job));
        $this->assertSame(0, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $job->invoiceLinks()->count(),
        ));
    }

    public function test_quick_completion_rejects_a_stale_job_version(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);
        $staleVersion = $this->currentJobVersion($job);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '20.000000');

        $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/complete-and-bill", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $staleVersion,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('expected_version');

        $this->assertSame(VehicleServiceJobStatus::Draft, $this->refreshJob($job)->status);
        $this->assertSame(0, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $job->invoiceLinks()->count(),
        ));
    }

    public function test_status_workflow_rejects_invalid_transitions_and_records_history(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '20.000000');
        $this->assignEmployee($job, $line, new VehicleServiceEmployeeAssignmentData($context['employee_id']));
        $this->changeStatus($job, VehicleServiceJobStatus::Inspected);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $this->assertSame(VehicleServiceJobStatus::Completed, $this->refreshJob($job)->status);
        $historyCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $job->statusHistories()->count(),
        );
        $this->assertSame(4, $historyCount);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid service job status transition');
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Draft);
    }

    public function test_job_start_automatically_issues_reserved_inventory_and_completion_needs_no_stock_click(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);
        $line = $this->line(
            $job,
            VehicleServiceLineSourceType::InventoryItem,
            $context['stock'],
            '1.000000',
            '20.000000',
        );
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::InProgress);

        $reservation = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): InventoryReservation => InventoryReservation::query()
                ->where('source_line_id', $line->getKey())
                ->sole(),
        );
        $this->assertSame('released', $reservation->status->value);
        $this->assertSame('0.000000', (string) $reservation->quantity_remaining);
        $this->assertNotNull($line->refresh()->inventory_movement_id);
        $this->assertSame(VehicleServiceJobStatus::InProgress, $this->refreshJob($job)->status);

        $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/complete", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
        ])->assertOk()
            ->assertJsonPath('data.status', VehicleServiceJobStatus::Completed->value);

        $this->assertNotNull($line->refresh()->inventory_movement_id);
        $this->assertSame(VehicleServiceJobStatus::Completed, $this->refreshJob($job)->status);
    }

    public function test_tenant_and_organization_isolation_reject_cross_scope_references(): void
    {
        $context = $this->context();
        $other = $this->context('OTHER');

        $this->expectException(ModelNotFoundException::class);
        app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
            tenantId: $context['tenant_id'],
            jobDate: '2026-06-07',
            customerId: $other['customer_id'],
            vehicleId: $other['vehicle_id'],
        ));
    }

    public function test_job_update_persists_and_clears_customer_complaint_on_inspection(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->saveInspection($job, new VehicleServiceInspectionData(
            customerComplaint: 'Old complaint',
            inspectionNotes: 'Keep this note',
            diagnosis: 'Keep diagnosis',
        ));

        $updated = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->update(
                $this->refreshJob($job),
                new VehicleServiceJobData(
                    tenantId: $context['tenant_id'],
                    jobDate: '2026-06-07',
                    customerId: $context['customer_id'],
                    vehicleId: $context['vehicle_id'],
                    supervisorEmployeeId: $context['supervisor_employee_id'],
                    odometerReading: '12000.000000',
                    fuelLevel: 'half',
                    customerComplaint: 'New complaint',
                    customerComplaintProvided: true,
                ),
                $this->currentJobVersion($job),
            ),
        );

        $this->assertSame('New complaint', $updated->inspection?->customer_complaint);
        $this->assertSame('Keep this note', $updated->inspection?->inspection_notes);
        $this->assertSame('Keep diagnosis', $updated->inspection?->diagnosis);

        $cleared = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->update(
                $this->refreshJob($updated),
                new VehicleServiceJobData(
                    tenantId: $context['tenant_id'],
                    jobDate: '2026-06-07',
                    customerId: $context['customer_id'],
                    vehicleId: $context['vehicle_id'],
                    supervisorEmployeeId: $context['supervisor_employee_id'],
                    odometerReading: '12000.000000',
                    fuelLevel: 'half',
                    customerComplaint: null,
                    customerComplaintProvided: true,
                ),
                $this->currentJobVersion($updated),
            ),
        );

        $this->assertNull($cleared->inspection?->customer_complaint);
        $this->assertSame('Keep this note', $cleared->inspection?->inspection_notes);
    }

    public function test_bill_to_customer_drives_service_invoice_and_payment_party(): void
    {
        $context = $this->context();
        $billToCustomerId = $this->customer($context['tenant_id'], 'BILL-'.$context['tenant_id']);
        $job = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
                tenantId: $context['tenant_id'],
                jobDate: '2026-06-07',
                customerId: $context['customer_id'],
                vehicleId: $context['vehicle_id'],
                billToCustomerId: $billToCustomerId,
                supervisorEmployeeId: $context['supervisor_employee_id'],
                odometerReading: '12000.000000',
            )),
        );
        $this->assertSame($billToCustomerId, (int) $job->bill_to_customer_id);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '150.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
        $this->assertSame('customer', $invoice->party_type);
        $this->assertSame($billToCustomerId, (int) $invoice->party_id);

        $method = $this->paymentMethod($context);
        $paymentJob = $this->refreshJob($job);
        $payment = $this->prepareServicePayment(
            $paymentJob,
            new VehicleServicePaymentData(
                expectedVersion: $this->currentJobVersion($paymentJob),
                invoiceId: (int) $invoice->getKey(),
                paymentDate: '2026-06-07',
                lines: [new VehicleServicePaymentLineData('50.000000', (int) $method->getKey())],
            ),
        );

        $this->assertSame($billToCustomerId, $payment->partyId);
    }

    public function test_job_resource_keeps_decimals_readable_and_relations_compact(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::LabourItem, $context['labour'], '1.000000', '125.500000');
        $job = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => $job->refresh()->load(array_merge(
                app(VehicleServiceJobService::class)->relations(),
                ['lines.item', 'lines.variant', 'lines.uom'],
            )),
        );
        $resource = (new VehicleServiceJobResource($job))->resolve();

        $this->assertSame('125.500000', $resource['grand_total']);
        $this->assertSame($context['customer_id'], $resource['customer']['id']);
        $this->assertSame($context['customer_id'], $resource['bill_to_customer']['id']);
        $this->assertSame($context['vehicle_id'], $resource['vehicle']['id']);
        $this->assertSame('125.500000', $resource['lines'][0]['line_total']);
        $this->assertSame($this->currentJobVersion($job), $resource['row_version']);
    }

    public function test_vehicle_service_boolean_inputs_are_normalized_before_validation(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);

        foreach ([
            true => [true, 'true', 1, '1'],
            false => [false, 'false', 0, '0'],
        ] as $expected => $values) {
            foreach ($values as $index => $value) {
                $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines", [
                    'tenant_id' => $context['tenant_id'],
                    'expected_version' => $this->currentJobVersion($job),
                    'line_source_type' => 'service_item',
                    'item_id' => $context['service']->getKey(),
                    'description' => "Boolean line {$expected}-{$index}",
                    'quantity' => '1.000000',
                    'unit_price' => '10.000000',
                    'is_billable' => $value,
                    'is_inventory_tracked' => $value,
                    'is_employee_assignable' => $value,
                    'expand_combo' => $value,
                ])->assertCreated()
                    ->assertJsonPath('data.is_billable', (bool) $expected)
                    ->assertJsonPath('data.is_inventory_tracked', false)
                    ->assertJsonPath('data.is_employee_assignable', true);
            }
        }
    }

    public function test_line_mutations_return_authoritative_workforce_snapshots(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);
        $payload = [
            'tenant_id' => $context['tenant_id'],
            'line_source_type' => VehicleServiceLineSourceType::LabourItem->value,
            'item_id' => $context['labour']->getKey(),
            'description' => 'Technician labour',
            'quantity' => '1.000000',
            'unit_price' => '100.000000',
        ];

        $created = $this->tenantPostJson(
            $context['tenant_id'],
            "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines",
            [...$payload, 'expected_version' => $this->currentJobVersion($job)],
        )->assertCreated()
            ->assertJsonPath('meta.workforce_lines.0.description', 'Technician labour')
            ->assertJsonCount(1, 'meta.workforce_lines');
        $lineId = (int) $created->json('data.id');
        $createdVersion = (int) $created->json('meta.row_version');

        $updated = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => $this->putJson(
                "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines/{$lineId}",
                [...$payload, 'description' => 'Senior technician labour', 'expected_version' => $createdVersion],
            ),
        )->assertOk()
            ->assertJsonPath('meta.workforce_lines.0.id', $lineId)
            ->assertJsonPath('meta.workforce_lines.0.description', 'Senior technician labour');

        $this->tenantDeleteJson(
            $context['tenant_id'],
            "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines/{$lineId}",
            ['tenant_id' => $context['tenant_id'], 'expected_version' => (int) $updated->json('meta.row_version')],
        )->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonCount(0, 'meta.workforce_lines');
    }

    public function test_optional_job_fields_persist_and_nullable_commission_fields_default_to_none(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);

        $createdJobId = (int) $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', [
            'tenant_id' => $context['tenant_id'],
            'job_date' => '2026-06-07',
            'type' => 'full_service',
            'customer_id' => $context['customer_id'],
            'vehicle_id' => $context['vehicle_id'],
            'supervisor_employee_id' => $context['supervisor_employee_id'],
            'supervisor_commission_type' => null,
            'supervisor_commission_value' => null,
            'odometer_reading' => '10000',
            'next_service_mileage' => '15000',
            'manual_job_card' => 'MJC-1042',
        ])->assertCreated()
            ->assertJsonPath('data.supervisor_commission_type', VehicleServiceCommissionType::None->value)
            ->assertJsonPath('data.supervisor_commission_value', '0.000000')
            ->assertJsonPath('data.next_service_mileage', '15000.000000')
            ->assertJsonPath('data.manual_job_card', 'MJC-1042')
            ->json('data.id');

        $job = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => VehicleServiceJob::query()->findOrFail($createdJobId),
        );
        $this->assertSame('15000.000000', (string) $job->next_service_mileage);
        $this->assertSame('MJC-1042', $job->manual_job_card);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '25.000000');

        $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines/{$line->getKey()}/employees", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'employee_id' => $context['employee_id'],
            'commission_type' => null,
            'commission_value' => null,
        ])->assertCreated()
            ->assertJsonPath('data.commission_type', VehicleServiceCommissionType::None->value)
            ->assertJsonPath('data.commission_value', '0.000000');
    }

    public function test_job_type_enforces_mileage_field_rules(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $basePayload = [
            'tenant_id' => $context['tenant_id'],
            'job_date' => '2026-06-07',
            'customer_id' => $context['customer_id'],
            'vehicle_id' => $context['vehicle_id'],
        ];

        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', [
            ...$basePayload,
            'manual_job_card' => 'MJC-MILEAGE',
            'type' => 'full_service',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('odometer_reading');

        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', [
            ...$basePayload,
            'manual_job_card' => 'MJC-MILEAGE',
            'type' => 'body_wash',
            'odometer_reading' => '10000',
            'next_service_mileage' => '15000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['odometer_reading', 'next_service_mileage']);

        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', [
            ...$basePayload,
            'manual_job_card' => 'MJC-MILEAGE',
            'type' => 'oil_change',
            'odometer_reading' => '10000',
            'next_service_mileage' => '15500',
        ])->assertCreated()
            ->assertJsonPath('data.type', 'oil_change')
            ->assertJsonPath('data.odometer_reading', '10000.000000')
            ->assertJsonPath('data.next_service_mileage', '15500.000000');

        $this->tenantPostJson($context['tenant_id'], '/api/v1/vehicle-service/jobs', [
            ...$basePayload,
            'manual_job_card' => 'MJC-MILEAGE',
            'type' => 'accessories',
            'odometer_reading' => '10000',
            'next_service_mileage' => '15000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['odometer_reading', 'next_service_mileage']);
    }

    public function test_line_sources_enforce_inventory_and_customer_supplied_rules(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);
        $inventory = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '10.000000');
        $customerSupplied = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '10.000000', customerSupplied: true);
        $external = $this->line($job, VehicleServiceLineSourceType::ExternalItem, null, '1.000000', '10.000000');
        $labour = $this->line($job, VehicleServiceLineSourceType::LabourItem, $context['labour'], '1.000000', '10.000000');
        $service = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '10.000000');

        $this->assertTrue((bool) $inventory->is_inventory_tracked);
        $this->assertFalse((bool) $customerSupplied->is_inventory_tracked);
        $this->assertFalse((bool) $customerSupplied->is_billable);
        $this->assertFalse((bool) $external->is_inventory_tracked);
        $this->assertFalse((bool) $labour->is_inventory_tracked);
        $this->assertFalse((bool) $service->is_inventory_tracked);

        $eligible = $this->issueLines($job);
        $this->assertSame([(int) $inventory->getKey()], $eligible->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_line_uom_must_belong_to_selected_item(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $otherUomId = $this->uom($context['tenant_id'], 'ALT-'.$context['tenant_id']);
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);

        $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'line_source_type' => 'service_item',
            'item_id' => $context['service']->getKey(),
            'uom_id' => $otherUomId,
            'description' => 'Wrong UOM service line',
            'quantity' => '1.000000',
            'unit_price' => '10.000000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('uom_id');
    }

    public function test_invalid_combo_child_relationships_are_rejected(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);

        try {
            $this->line($job, VehicleServiceLineSourceType::ComboChild, $context['stock'], '1.000000', '0.000000');
            $this->fail('Expected a combo child without a parent to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Combo child lines require a combo parent line.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only combo child lines may reference a parent line.');
        $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn () => app(VehicleServiceLineService::class)->create($job, new VehicleServiceLineData(
                lineSourceType: VehicleServiceLineSourceType::ServiceItem,
                description: 'Invalid parent reference',
                quantity: '1.000000',
                unitPrice: '10.000000',
                parentLineId: 999,
                itemId: (int) $context['service']->getKey(),
            )),
        );
    }

    public function test_partial_invoice_tracks_remaining_quantity_and_reaches_invoiced_status(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '4.000000', '50.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $first = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07', [(int) $line->getKey() => '1.500000']);
        $this->assertSame(InvoiceStatus::Posted, $first->status);
        $this->assertSame('75.000000', (string) $first->grand_total);
        $this->assertSame(VehicleServiceJobStatus::Completed, $this->refreshJob($job)->status);
        $readiness = $this->billableLines($this->refreshJob($job))->firstWhere('id', $line->getKey());
        $this->assertSame('1.500000', (string) $readiness?->invoiced_quantity);
        $this->assertSame('2.500000', (string) $readiness?->remaining_billable_quantity);
        $this->assertSame('partially_invoiced', $readiness?->invoice_state);

        $second = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07', [(int) $line->getKey() => '2.500000']);
        $this->assertSame(InvoiceStatus::Posted, $second->status);
        $this->assertSame(VehicleServiceJobStatus::Invoiced, $this->refreshJob($job)->status);
    }

    public function test_whole_job_discount_is_allocated_across_partial_invoices_with_exact_remainder(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '4.000000', '50.000000');
        $job = $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceJobDiscountService::class)->set(
                $this->refreshJob($job),
                new VehicleServiceJobDiscountData(
                    calculationType: VehicleServiceDiscountCalculationType::Percentage,
                    rate: '10.000000',
                    fixedAmount: '0.000000',
                    reason: 'Approved whole-job discount',
                ),
            ),
        );
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);

        $first = $this->createServiceInvoice(
            $this->refreshJob($job),
            '2026-06-07',
            [(int) $line->getKey() => '1.500000'],
        );
        $second = $this->createServiceInvoice(
            $this->refreshJob($job),
            '2026-06-08',
            [(int) $line->getKey() => '2.500000'],
        );

        $this->assertSame('7.500000', (string) $first->adjustments->first()->amount);
        $this->assertSame('67.500000', (string) $first->grand_total);
        $this->assertSame('12.500000', (string) $second->adjustments->first()->amount);
        $this->assertSame('112.500000', (string) $second->grand_total);
        $this->assertSame('20.000000', app(DecimalMath::class)->normalize($this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn (): string => (string) VehicleServiceInvoiceLink::query()
                ->where('vehicle_service_job_id', $job->getKey())
                ->sum('allocated_adjustment_total'),
        )));
    }

    public function test_cancelled_invoice_source_quantity_can_be_invoiced_again(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '80.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $first = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
        $this->withTenantExecutionContext((int) $context['tenant_id'], function () use ($first): void {
            $first->forceFill(['status' => InvoiceStatus::Cancelled->value])->save();
        });

        $replacement = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07', [(int) $line->getKey() => '1.000000']);
        $this->assertNotSame($first->getKey(), $replacement->getKey());
        $this->assertSame('80.000000', (string) $replacement->grand_total);
    }

    public function test_payment_creation_allocates_invoice_and_updates_job_status(): void
    {
        $context = $this->context();
        $currencyId = $this->setTenantBaseCurrency($context['tenant_id']);
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '250.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07', currencyId: $currencyId);
        $this->assertSame(InvoiceStatus::Posted, $invoice->status);

        $method = $this->paymentMethod($context);
        $this->paymentFinanceContext($context['tenant_id']);

        try {
            $paymentJob = $this->refreshJob($job);
            $this->prepareServicePayment($paymentJob, new VehicleServicePaymentData(
                expectedVersion: $this->currentJobVersion($paymentJob),
                invoiceId: (int) $invoice->getKey(),
                paymentDate: '2026-06-07',
                lines: [new VehicleServicePaymentLineData('251.000000', (int) $method->getKey())],
            ));
            $this->fail('Expected payment amount above the invoice balance to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Payment amount cannot exceed invoice remaining balance.', $exception->getMessage());
        }

        $paymentJob = $this->refreshJob($job);
        $first = $this->createServicePayment($paymentJob, new VehicleServicePaymentData(
            expectedVersion: $this->currentJobVersion($paymentJob),
            invoiceId: (int) $invoice->getKey(),
            paymentDate: '2026-06-07',
            lines: [new VehicleServicePaymentLineData('100.000000', (int) $method->getKey())],
        ));
        $this->assertSame(PaymentDocumentStatus::Approved, $first->document_status);
        $this->assertSame(PaymentPostingStatus::Posted, $first->posting_status);
        $this->assertSame(PaymentAllocationState::FullyAllocated, $first->allocation_status);
        $this->assertSame($currencyId, $first->currency_id);
        $balanceDue = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): string => (string) Invoice::query()->findOrFail($invoice->getKey())->balance_due,
        );
        $this->assertSame('150.000000', $balanceDue);
        $this->assertSame(VehicleServiceJobStatus::PartiallyPaid, $this->refreshJob($job)->status);
        $resourceJob = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => $job->refresh()->load(app(VehicleServiceJobService::class)->relations()),
        );
        $resource = (new VehicleServiceJobResource($resourceJob))->resolve();
        $this->assertSame('150.000000', $resource['invoice_links'][0]['balance_due']);

        $paymentJob = $this->refreshJob($job);
        $second = $this->createServicePayment($paymentJob, new VehicleServicePaymentData(
            expectedVersion: $this->currentJobVersion($paymentJob),
            invoiceId: (int) $invoice->getKey(),
            paymentDate: '2026-06-07',
            lines: [new VehicleServicePaymentLineData('150.000000', (int) $method->getKey())],
        ));
        $this->assertSame(PaymentDocumentStatus::Approved, $second->document_status);
        $this->assertSame(PaymentPostingStatus::Posted, $second->posting_status);
        $this->assertSame(PaymentAllocationState::FullyAllocated, $second->allocation_status);
        $this->assertSame(VehicleServiceJobStatus::Paid, $this->refreshJob($job)->status);
        $linkCount = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => VehicleServicePaymentLink::query()->where('vehicle_service_job_id', $job->getKey())->count(),
        );
        $this->assertSame(2, $linkCount);
    }

    public function test_card_brand_is_kept_on_the_vehicle_service_payment_line(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '250.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');
        $method = $this->paymentMethod($context, PaymentMethodType::Card);
        $this->paymentFinanceContext($context['tenant_id']);

        $payment = $this->createServicePayment($this->refreshJob($job), new VehicleServicePaymentData(
            expectedVersion: $this->currentJobVersion($job),
            invoiceId: (int) $invoice->getKey(),
            paymentDate: '2026-06-07',
            lines: [new VehicleServicePaymentLineData(
                amount: '250.000000',
                paymentMethodId: (int) $method->getKey(),
                cardBrand: 'visa',
            )],
        ));

        $this->assertSame('visa', $payment->lines->first()?->metadata['card_brand'] ?? null);
    }

    public function test_payment_options_expose_credit_only_for_an_active_allowed_customer_profile(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => null,
            'customer_id' => $context['customer_id'],
            'credit_limit' => '25000.000000',
            'credit_allowed' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $options = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($job),
        );

        $this->assertTrue($options['credit_allowed']);

        DB::table('customer_credit_profiles')
            ->where('customer_id', $context['customer_id'])
            ->update(['is_active' => false]);
        $inactiveOptions = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($job),
        );

        $this->assertFalse($inactiveOptions['credit_allowed']);
    }

    public function test_payment_options_permits_unlimited_credit_when_credit_limit_is_null(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $context['tenant_id'],
            'organization_unit_id' => null,
            'customer_id' => $context['customer_id'],
            'credit_limit' => null,
            'credit_allowed' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $options = $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($job),
        );

        $this->assertTrue($options['credit_allowed']);
        $this->assertTrue($options['credit_assessment']['available']);
        $this->assertNull($options['credit_assessment']['credit_limit']);
        $this->assertNull($options['credit_assessment']['remaining_credit']);
        $this->assertTrue($options['credit_assessment']['can_keep_on_credit']);
        $this->assertNull($options['credit_assessment']['warning']);
    }

    public function test_payment_options_handles_multi_currency_credit_assessment_without_error(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $customerId = (int) $context['customer_id'];
        $usdCurrencyId = CurrencyFixture::create(['code' => 'USD', 'name' => 'US Dollar']);

        FinancePostingFixture::seedCustomerInvoiceProfiles($tenantId);

        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'customer_id' => $customerId,
            'credit_limit' => '100000.000000',
            'credit_allowed' => true,
            'allow_over_credit' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-05',
            partyType: 'customer',
            partyId: $customerId,
            currencyId: $usdCurrencyId,
            exchangeRate: '300.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'USD prior invoice', quantity: '1.000000', unitPrice: '100.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-05', FinanceAccountRoleCode::Revenue, '100.000000'),
        )));

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-06',
            partyType: 'customer',
            partyId: $customerId,
            exchangeRate: '1.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'Base prior invoice', quantity: '1.000000', unitPrice: '20000.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-06', FinanceAccountRoleCode::Revenue, '20000.000000'),
        )));

        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '15000.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');

        $options = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($this->refreshJob($job)),
        );

        $this->assertTrue($options['credit_allowed']);
        $assessment = $options['credit_assessment'];
        $this->assertTrue($assessment['available']);
        $this->assertTrue($assessment['can_keep_on_credit']);
        $this->assertSame('100000.000000', $assessment['credit_limit']);
        $this->assertSame('65000.000000', $assessment['open_exposure']);
        $this->assertSame('35000.000000', $assessment['remaining_credit']);
        $this->assertNull($assessment['warning']);

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(VehicleServicePaymentIntegrationService::class)->keepInvoiceOnCredit(
                $this->refreshJob($job),
                (int) $invoice->getKey(),
                $this->currentJobVersion($job),
            ),
        );

        $link = DB::table('vehicle_service_invoice_links')
            ->where('invoice_id', $invoice->getKey())
            ->first();
        $this->assertSame('credit', $link->settlement_mode);
    }

    public function test_payment_options_blocks_over_limit_with_multi_currency_when_over_credit_not_allowed(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $customerId = (int) $context['customer_id'];
        $usdCurrencyId = CurrencyFixture::create(['code' => 'USD', 'name' => 'US Dollar']);

        FinancePostingFixture::seedCustomerInvoiceProfiles($tenantId);

        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'customer_id' => $customerId,
            'credit_limit' => '50000.000000',
            'credit_allowed' => true,
            'allow_over_credit' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-05',
            partyType: 'customer',
            partyId: $customerId,
            currencyId: $usdCurrencyId,
            exchangeRate: '300.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'USD prior invoice', quantity: '1.000000', unitPrice: '100.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-05', FinanceAccountRoleCode::Revenue, '100.000000'),
        )));

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-06',
            partyType: 'customer',
            partyId: $customerId,
            exchangeRate: '1.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'Base prior invoice', quantity: '1.000000', unitPrice: '25000.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-06', FinanceAccountRoleCode::Revenue, '25000.000000'),
        )));

        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '10000.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');

        $options = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($this->refreshJob($job)),
        );

        $assessment = $options['credit_assessment'];
        $this->assertTrue($assessment['available']);
        $this->assertFalse($assessment['can_keep_on_credit']);
        $this->assertSame('50000.000000', $assessment['credit_limit']);
        $this->assertSame('65000.000000', $assessment['open_exposure']);
        $this->assertSame('This customer is over the credit limit. Collect a direct payment before proceeding.', $assessment['warning']);

        $this->expectException(ValidationException::class);
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(VehicleServicePaymentIntegrationService::class)->keepInvoiceOnCredit(
                $this->refreshJob($job),
                (int) $invoice->getKey(),
                $this->currentJobVersion($job),
            ),
        );
    }

    public function test_payment_options_allows_over_credit_when_profile_permits_multi_currency(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $customerId = (int) $context['customer_id'];
        $usdCurrencyId = CurrencyFixture::create(['code' => 'USD', 'name' => 'US Dollar']);

        FinancePostingFixture::seedCustomerInvoiceProfiles($tenantId);

        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'customer_id' => $customerId,
            'credit_limit' => '50000.000000',
            'credit_allowed' => true,
            'allow_over_credit' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-05',
            partyType: 'customer',
            partyId: $customerId,
            currencyId: $usdCurrencyId,
            exchangeRate: '300.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'USD prior invoice', quantity: '1.000000', unitPrice: '100.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-05', FinanceAccountRoleCode::Revenue, '100.000000'),
        )));

        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-06',
            partyType: 'customer',
            partyId: $customerId,
            exchangeRate: '1.000000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'Base prior invoice', quantity: '1.000000', unitPrice: '25000.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-06', FinanceAccountRoleCode::Revenue, '25000.000000'),
        )));

        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '10000.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');

        $options = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($this->refreshJob($job)),
        );

        $assessment = $options['credit_assessment'];
        $this->assertTrue($assessment['available']);
        $this->assertTrue($assessment['can_keep_on_credit']);
        $this->assertSame('50000.000000', $assessment['credit_limit']);
        $this->assertSame('65000.000000', $assessment['open_exposure']);
        $this->assertSame('This customer is over the credit limit, but over-credit is allowed.', $assessment['warning']);

        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(VehicleServicePaymentIntegrationService::class)->keepInvoiceOnCredit(
                $this->refreshJob($job),
                (int) $invoice->getKey(),
                $this->currentJobVersion($job),
            ),
        );

        $link = DB::table('vehicle_service_invoice_links')
            ->where('invoice_id', $invoice->getKey())
            ->first();
        $this->assertSame('credit', $link->settlement_mode);
    }

    public function test_payment_options_blocks_credit_when_exchange_rates_are_missing(): void
    {
        $context = $this->context();
        $tenantId = (int) $context['tenant_id'];
        $customerId = (int) $context['customer_id'];
        $jpyCurrencyId = CurrencyFixture::create(['code' => 'JPY', 'name' => 'Japanese Yen']);
        $eurCurrencyId = CurrencyFixture::create(['code' => 'EUR', 'name' => 'Euro']);

        DB::table('customers')->where('id', $customerId)->update(['default_currency_id' => $eurCurrencyId]);
        FinancePostingFixture::seedCustomerInvoiceProfiles($tenantId);

        DB::table('customer_credit_profiles')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'customer_id' => $customerId,
            'credit_limit' => '50000.000000',
            'credit_allowed' => true,
            'allow_over_credit' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Prior invoice in JPY - no EUR exchange rate is recorded for the tenant
        $this->withTenantExecutionContext($tenantId, fn () => app(InvoiceCreationService::class)->create(new CreateInvoiceData(
            tenantId: $tenantId,
            invoiceType: InvoiceType::Manual,
            direction: InvoiceDirection::Outbound,
            invoiceDate: '2026-06-05',
            partyType: 'customer',
            partyId: $customerId,
            currencyId: $jpyCurrencyId,
            exchangeRate: '2.500000',
            status: InvoiceStatus::Posted,
            lines: [new InvoiceLineData(lineNumber: 1, description: 'JPY prior invoice', quantity: '1.000000', unitPrice: '1000.000000')],
            postingPlan: app(InvoicePostingPlanFactory::class)->outbound(FinancePostingProfileCode::SalesInvoice, '2026-06-05', FinanceAccountRoleCode::Revenue, '1000.000000'),
        )));

        $job = $this->createJob($context);
        $this->line($job, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '10000.000000');
        $this->changeStatus($job, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($this->refreshJob($job), VehicleServiceJobStatus::Completed);
        $invoice = $this->createServiceInvoice($this->refreshJob($job), '2026-06-07');

        $options = $this->withTenantExecutionContext(
            $tenantId,
            fn (): array => app(VehicleServicePaymentOptionService::class)->options($this->refreshJob($job)),
        );

        $assessment = $options['credit_assessment'];
        $this->assertFalse($assessment['available']);
        $this->assertFalse($assessment['can_keep_on_credit']);
        $this->assertStringContainsString('Credit limit cannot be assessed accurately because exchange rates are missing', $assessment['warning']);

        $this->expectException(ValidationException::class);
        $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(VehicleServicePaymentIntegrationService::class)->keepInvoiceOnCredit(
                $this->refreshJob($job),
                (int) $invoice->getKey(),
                $this->currentJobVersion($job),
            ),
        );
    }

    public function test_inventory_issue_rejects_line_ids_from_another_job(): void
    {
        $context = $this->context();
        $this->receiveStock($context, '5.000000');
        $job = $this->createJob($context);
        $otherJob = $this->createJob($context);
        $otherLine = $this->line($otherJob, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '10.000000');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('One or more selected inventory lines are invalid or already issued.');
        $this->issueInventory(
            $job,
            $context['warehouse_id'],
            $context['warehouse_location_id'],
            lineIds: [(int) $otherLine->getKey()],
        );
    }

    public function test_vehicle_service_http_actions_reject_stale_expected_version(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $job = $this->createJob($context);

        $this->tenantPatchJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/start", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => 999,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('expected_version');

        $this->assertSame(VehicleServiceJobStatus::Draft, $this->refreshJob($job)->status);
    }

    public function test_line_create_api_returns_domain_error_when_stock_cannot_be_reserved(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $this->receiveStock($context, '1.000000');
        $job = $this->createJob($context);

        $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'line_source_type' => VehicleServiceLineSourceType::InventoryItem->value,
            'item_id' => $context['stock']->getKey(),
            'uom_id' => $context['uom_id'],
            'description' => 'Overbooked stock item',
            'quantity' => '2.000000',
            'unit_price' => '20.000000',
            'unit_cost' => '10.000000',
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'DOMAIN_RULE_FAILED')
            ->assertJsonPath('error.message', 'Inventory reservation quantity cannot exceed available stock.');

        $this->assertSame(0, $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): int => $job->lines()->count(),
        ));
    }

    public function test_inventory_issue_api_requires_exact_warehouse_location(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $this->receiveStock($context, '2.000000');
        $job = $this->createJob($context);
        $line = $this->line($job, VehicleServiceLineSourceType::InventoryItem, $context['stock'], '1.000000', '20.000000');

        $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/issue-inventory", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'warehouse_id' => $context['warehouse_id'],
            'line_ids' => [(int) $line->getKey()],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('warehouse_location_id');
    }

    public function test_tracked_inventory_lines_require_a_batch_before_reservation(): void
    {
        $context = $this->context();
        $tracked = $this->item(
            $context['tenant_id'],
            'BATCH-'.$context['tenant_id'],
            ItemType::Stock,
            true,
            $context['uom_id'],
            TrackingType::Batch,
        );
        $job = $this->createJob($context);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Select a batch or lot for this inventory item.');
        $this->line($job, VehicleServiceLineSourceType::InventoryItem, $tracked, '1.000000', '10.000000');
    }

    public function test_split_http_endpoints_preserve_resources_and_document_validation(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $this->receiveStock($context, '7.000000');
        $job = $this->createJob($context);
        $line = $this->line(
            $job,
            VehicleServiceLineSourceType::InventoryItem,
            $context['stock'],
            '1.000000',
            '25.000000',
        );
        $query = http_build_query(['tenant_id' => $context['tenant_id']]);

        $this->tenantGetJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/lines?{$query}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $line->getKey())
            ->assertJsonPath('data.0.item.code', $context['stock']->code)
            ->assertJsonPath('data.0.available_stock_quantity', '6.000000')
            ->assertJsonPath('data.0.line_total', '25.000000');

        $this->tenantGetJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/status-history?{$query}")
            ->assertOk()
            ->assertJsonPath('data.0.new_status', VehicleServiceJobStatus::Draft->value);

        $this->tenantPostJson($context['tenant_id'], "/api/v1/vehicle-service/jobs/{$job->getKey()}/documents", [
            'tenant_id' => $context['tenant_id'],
            'expected_version' => $this->currentJobVersion($job),
            'document_type' => 'image',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    public function test_job_board_groups_filtered_jobs_and_returns_current_job_totals(): void
    {
        $this->withoutMiddleware();
        $context = $this->context();
        $this->actingAsTenantUser($context['tenant_id']);
        $draft = $this->createJob($context);
        $inProgress = $this->createJob($context);
        DB::table('vehicle_service_jobs')->where('id', $inProgress->getKey())->update([
            'status' => VehicleServiceJobStatus::InProgress->value,
            'grand_total' => '125.000000',
        ]);

        $url = '/api/v1/vehicle-service/jobs/board?'.http_build_query([
            'tenant_id' => $context['tenant_id'],
            'date_from' => '2026-06-07',
            'date_to' => '2026-06-07',
        ]);
        $this->tenantGetJson($context['tenant_id'], $url)
            ->assertOk()
            ->assertJsonPath('lanes.pending.total', 1)
            ->assertJsonPath('lanes.pending.data.0.id', $draft->getKey())
            ->assertJsonPath('lanes.in_progress.total', 1)
            ->assertJsonPath('lanes.in_progress.data.0.grand_total', '125.000000')
            ->assertJsonPath('lanes.completed.total', 0)
            ->assertJsonPath('lanes.billing_closed.total', 0);

        $this->tenantGetJson($context['tenant_id'], $url.'&status=draft')
            ->assertOk()
            ->assertJsonPath('lanes.pending.total', 1)
            ->assertJsonPath('lanes.in_progress.total', 0);

        DB::table('customers')->where('id', $context['customer_id'])->update(['display_name' => 'Board Customer']);
        $this->tenantGetJson($context['tenant_id'], $url.'&search=Board%20Customer')
            ->assertOk()
            ->assertJsonPath('lanes.pending.total', 1)
            ->assertJsonPath('lanes.in_progress.total', 1);
    }

    public function test_open_ended_availability_includes_future_workshop_jobs(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->changeStatus($job, VehicleServiceJobStatus::Inspected);

        $this->withTenantExecutionContext($context['tenant_id'], function () use ($context): void {
            $blocker = app(VehicleServiceAvailabilityBlocker::class);
            $this->assertNotNull($blocker->blockingReason($context['tenant_id'], null, $context['vehicle_id'], '2026-06-01', null));
            $this->assertNull($blocker->blockingReason($context['tenant_id'], null, $context['vehicle_id'], '2026-06-01', '2026-06-06'));
            $this->assertNotNull($blocker->blockingReason($context['tenant_id'], null, $context['vehicle_id'], '2026-06-01', '2026-06-07'));
        });
    }

    public function test_shared_vehicle_workshop_block_is_independent_of_requesting_organization(): void
    {
        $context = $this->context();
        $job = $this->createJob($context);
        $this->changeStatus($job, VehicleServiceJobStatus::Inspected);
        $organizationId = OrganizationUnitFixture::create([
            'tenant_id' => $context['tenant_id'], 'code' => 'RENTAL-BRANCH', 'name' => 'Rental Branch',
        ]);

        $this->withTenantExecutionContext($context['tenant_id'], function () use ($context, $organizationId): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('blocked by an active Vehicle Service job');
            DB::transaction(fn () => app(VehicleAvailabilityService::class)->assertAvailable(
                $context['tenant_id'], $organizationId, $context['vehicle_id'], '2026-06-07', '2026-06-08',
            ));
        });
    }

    public function test_completing_one_branch_job_does_not_release_vehicle_in_service_elsewhere(): void
    {
        $context = $this->context();
        $first = $this->createJob($context);
        $second = $this->createJob($context);
        $this->line($first, VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '20.000000');
        $organizationId = OrganizationUnitFixture::create([
            'tenant_id' => $context['tenant_id'], 'code' => 'WORKSHOP-BRANCH', 'name' => 'Workshop Branch',
        ]);
        // Existing jobs may belong to different branches while referring to one tenant-wide vehicle.
        DB::table('vehicle_service_jobs')->where('id', $second->getKey())->update(['organization_unit_id' => $organizationId]);
        // Attach this branch's operational line after moving the legacy test fixture.
        $this->line($this->refreshJob($second), VehicleServiceLineSourceType::ServiceItem, $context['service'], '1.000000', '20.000000');
        $this->changeStatus($first, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($second, VehicleServiceJobStatus::InProgress);
        $this->changeStatus($first, VehicleServiceJobStatus::Completed);
        $this->assertDatabaseHas('vehicles', ['id' => $context['vehicle_id'], 'status' => VehicleStatus::UnderService->value]);
        $this->changeStatus($second, VehicleServiceJobStatus::Completed);
        $this->assertDatabaseHas('vehicles', ['id' => $context['vehicle_id'], 'status' => VehicleStatus::Active->value]);
    }

    /** @return array<string, mixed> */
    private function context(string $suffix = ''): array
    {
        $suffix = $suffix !== '' ? $suffix : Str::upper(Str::random(5));
        $tenantId = $this->tenant($suffix);
        FinancePostingFixture::seedCustomerInvoiceProfiles($tenantId);
        $uomId = $this->uom($tenantId, 'PCS-'.$suffix);
        $warehouseId = $this->warehouse($tenantId, 'WH-'.$suffix);
        $warehouseLocationId = $this->warehouseLocation($tenantId, $warehouseId, 'BIN-'.$suffix);
        $customerId = $this->customer($tenantId, 'CUS-'.$suffix);
        $vehicleId = $this->vehicle($tenantId, $customerId, 'VEH-'.$suffix);
        $supervisorDesignationId = $this->designation($tenantId, 'SUPERVISOR', 'Service Supervisor');
        $technicianDesignationId = $this->designation($tenantId, 'TECHNICIAN', 'Technician');
        $helperDesignationId = $this->designation($tenantId, 'HELPER', 'Helper');
        $supervisorEmployeeId = $this->employee($tenantId, 'EMP-SUP-'.$suffix, $supervisorDesignationId);
        $employeeId = $this->employee($tenantId, 'EMP-TECH-'.$suffix, $technicianDesignationId);
        $helperEmployeeId = $this->employee($tenantId, 'EMP-HELP-'.$suffix, $helperDesignationId);

        return [
            'tenant_id' => $tenantId,
            'uom_id' => $uomId,
            'warehouse_id' => $warehouseId,
            'warehouse_location_id' => $warehouseLocationId,
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'employee_id' => $employeeId,
            'helper_employee_id' => $helperEmployeeId,
            'supervisor_employee_id' => $supervisorEmployeeId,
            'supervisor_designation_id' => $supervisorDesignationId,
            'stock' => $this->item($tenantId, 'STOCK-'.$suffix, ItemType::Stock, true, $uomId),
            'service' => $this->item($tenantId, 'SERVICE-'.$suffix, ItemType::Service, false, $uomId),
            'labour' => $this->item($tenantId, 'LABOUR-'.$suffix, ItemType::Labour, false, $uomId),
        ];
    }

    private function createJob(
        array $context,
        VehicleServiceCommissionType $commissionType = VehicleServiceCommissionType::None,
        string $commissionValue = '0.000000',
        ?string $nextServiceMileage = null,
    ): VehicleServiceJob {
        return $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): VehicleServiceJob => app(VehicleServiceJobService::class)->create(new VehicleServiceJobData(
                tenantId: $context['tenant_id'],
                jobDate: '2026-06-07',
                customerId: $context['customer_id'],
                vehicleId: $context['vehicle_id'],
                supervisorEmployeeId: $context['supervisor_employee_id'],
                supervisorCommissionType: $commissionType,
                supervisorCommissionValue: $commissionValue,
                odometerReading: '12000.000000',
                nextServiceMileage: $nextServiceMileage,
                fuelLevel: 'half',
            )),
        );
    }

    private function refreshJob(VehicleServiceJob $job): VehicleServiceJob
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn (): VehicleServiceJob => $job->refresh(),
        );
    }

    private function currentJobVersion(VehicleServiceJob $job): int
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn (): int => (int) VehicleServiceJob::query()
                ->whereKey($job->getKey())
                ->value('row_version'),
        );
    }

    private function saveInspection(VehicleServiceJob $job, VehicleServiceInspectionData $data)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceInspectionService::class)->save($job, $data),
        );
    }

    private function assignEmployee(
        VehicleServiceJob $job,
        VehicleServiceJobLine $line,
        VehicleServiceEmployeeAssignmentData $data,
    ) {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceEmployeeAssignmentService::class)->create($job, $line, $data),
        );
    }

    private function changeStatus(VehicleServiceJob $job, VehicleServiceJobStatus $status): VehicleServiceJob
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn (): VehicleServiceJob => app(VehicleServiceStatusService::class)->change($job, $status),
        );
    }

    private function createServiceInvoice(VehicleServiceJob $job, string $invoiceDate, array $lineQuantities = [], ?int $currencyId = null)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceInvoiceIntegrationService::class)->create($job, $invoiceDate, $lineQuantities, currencyId: $currencyId),
        );
    }

    private function billableLines(VehicleServiceJob $job)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceInvoiceIntegrationService::class)->billableLines($job),
        );
    }

    private function prepareServicePayment(VehicleServiceJob $job, VehicleServicePaymentData $data)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServicePaymentIntegrationService::class)->prepare(
                VehicleServiceJob::query()->findOrFail($job->getKey()),
                $data,
            ),
        );
    }

    private function createServicePayment(VehicleServiceJob $job, VehicleServicePaymentData $data)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServicePaymentIntegrationService::class)->create(
                VehicleServiceJob::query()->findOrFail($job->getKey()),
                $data,
            ),
        );
    }

    private function issueInventory(VehicleServiceJob $job, int $warehouseId, int $warehouseLocationId, array $lineIds = [])
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceInventoryIntegrationService::class)->issue($job, $warehouseId, $warehouseLocationId, lineIds: $lineIds),
        );
    }

    private function issueLines(VehicleServiceJob $job, ?int $warehouseId = null, ?int $warehouseLocationId = null)
    {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceInventoryIntegrationService::class)->issueLines($job, $warehouseId, $warehouseLocationId),
        );
    }

    private function actingAsTenantUser(int $tenantId): void
    {
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'first_name' => 'Vehicle',
            'last_name' => 'Service',
            'email' => 'vehicle-service-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'secret-password',
            'status' => 'active',
        ]);

        $user = $this->withTenantExecutionContext(
            $tenantId,
            fn (): UserModel => UserModel::query()->findOrFail($userId),
        );

        $this->actingAs($user);
    }

    private function line(
        VehicleServiceJob $job,
        VehicleServiceLineSourceType $source,
        ?Item $item,
        string $quantity,
        string $unitPrice,
        bool $customerSupplied = false,
        string $description = 'Service line',
    ) {
        return $this->withTenantExecutionContext(
            (int) $job->tenant_id,
            fn () => app(VehicleServiceLineService::class)->create($job, new VehicleServiceLineData(
                lineSourceType: $source,
                description: $description,
                quantity: $quantity,
                unitPrice: $unitPrice,
                itemId: $item === null ? null : (int) $item->getKey(),
                uomId: $item?->base_uom_id,
                unitCost: $source === VehicleServiceLineSourceType::InventoryItem ? '10.000000' : '0.000000',
                isCustomerSupplied: $customerSupplied,
            )),
        );
    }

    private function paymentMethod(array $context, PaymentMethodType $type = PaymentMethodType::Cash): PaymentMethod
    {
        return $this->withTenantExecutionContext(
            (int) $context['tenant_id'],
            fn (): PaymentMethod => app(PaymentMethodService::class)->create([
                'code' => $type->value.'-'.Str::upper(Str::random(5)),
                'name' => $type === PaymentMethodType::Card ? 'Card' : 'Cash',
                'method_type' => $type->value,
                'direction_allowed' => PaymentMethodDirection::Inbound->value,
                'requires_reference' => false,
                'requires_instrument_details' => false,
                'is_active' => true,
            ], $context['tenant_id'], null),
        );
    }

    private function paymentFinanceContext(int $tenantId): void
    {
        FinancePostingFixture::seedCustomerPaymentProfiles($tenantId);
    }

    private function receiveStock(array $context, string $quantity): void
    {
        $this->withTenantExecutionContext((int) $context['tenant_id'], function () use ($context, $quantity): void {
            app(StockMovementService::class)->record(new StockMovementData(
                tenantId: $context['tenant_id'],
                movementDate: '2026-06-07',
                movementType: InventoryMovementType::Receipt,
                direction: InventoryDirection::In,
                itemId: (int) $context['stock']->getKey(),
                warehouseId: $context['warehouse_id'],
                warehouseLocationId: $context['warehouse_location_id'],
                quantity: $quantity,
                unitCost: '10.000000',
            ));
        });
    }

    private function item(
        int $tenantId,
        string $code,
        ItemType $type,
        bool $stockable,
        int $uomId,
        TrackingType $trackingType = TrackingType::None,
    ): Item {
        return $this->withTenantExecutionContext(
            $tenantId,
            fn (): Item => app(ItemCreationService::class)->create(new CreateItemData(
                tenantId: $tenantId,
                code: $code,
                name: str_replace('-', ' ', $code),
                itemType: $type,
                trackingType: $trackingType,
                costingMethod: $stockable ? CostingMethod::Fifo : CostingMethod::None,
                baseUomId: $uomId,
                isStockable: $stockable,
            )),
        );
    }

    private function setTenantBaseCurrency(int $tenantId): int
    {
        $currencyId = CurrencyFixture::create();
        DB::table('tenants')->where('id', $tenantId)->update(['base_currency_id' => $currencyId]);

        return $currencyId;
    }

    private function servicePrice(Item $item, int $currencyId, int $uomId, string $amount): void
    {
        $this->withTenantExecutionContext(
            (int) $item->tenant_id,
            fn () => app(ItemPriceService::class)->create($item, new ItemPriceData(
                priceType: ItemPriceType::Service,
                amount: $amount,
                currencyId: $currencyId,
                uomId: $uomId,
                organizationUnitId: null,
                effectiveFrom: '2026-01-01',
            )),
        );
    }

    private function tenant(string $suffix): int
    {
        return (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-VS-'.$suffix,
            'name' => 'Vehicle Service '.$suffix,
            'slug' => 'vehicle-service-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function uom(int $tenantId, string $code): int
    {
        return (int) DB::table('unit_of_measures')->insertGetId([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'code' => $code,
            'name' => 'Unit '.$code,
            'symbol' => 'pcs',
            'type' => 'unit',
            'category' => 'quantity',
            'decimal_precision' => 6,
            'allow_fractional_quantity' => true,
            'is_base' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function warehouse(int $tenantId, string $code): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'name' => 'Warehouse '.$code,
            'code' => $code,
            'type' => 'standard',
            'is_active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function warehouseLocation(int $tenantId, int $warehouseId, string $code): int
    {
        return (int) DB::table('warehouse_locations')->insertGetId([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'warehouse_id' => $warehouseId,
            'name' => 'Location '.$code,
            'code' => $code,
            'type' => 'bin',
            'is_active' => true,
            'is_pickable' => true,
            'is_receivable' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function customer(int $tenantId, string $code): int
    {
        return (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => $code,
            'code' => $code,
            'name' => 'Customer '.$code,
            'display_name' => 'Customer '.$code,
            'customer_type' => 'individual',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function vehicle(int $tenantId, int $customerId, string $code): int
    {
        $vehicleId = (int) DB::table('vehicles')->insertGetId([
            'tenant_id' => $tenantId,
            'vehicle_number' => $code,
            'registration_number' => 'REG-'.$code,
            'odometer_reading' => '12000.000000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('vehicle_ownerships')->insert([
            'row_version' => 1,
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'vehicle_id' => $vehicleId,
            'owner_type' => 'customer',
            'owner_id' => $customerId,
            'owner_key' => 'customer:'.$customerId,
            'owner_code_snapshot' => $code,
            'owner_name_snapshot' => 'Customer '.$code,
            'ownership_type' => 'customer_owned',
            'started_at' => now(),
            'is_current' => true,
            'current_guard' => 1,
            'active_guard' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $vehicleId;
    }

    private function designation(int $tenantId, string $code, string $name): int
    {
        return (int) DB::table('hr_designations')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employee(int $tenantId, string $code, int $designationId): int
    {
        return (int) DB::table('hr_employees')->insertGetId([
            'tenant_id' => $tenantId,
            'employee_number' => $code,
            'code' => $code,
            'first_name' => 'Tech',
            'display_name' => 'Technician '.$code,
            'designation_id' => $designationId,
            'status' => 'active',
            'availability_status' => 'available',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
