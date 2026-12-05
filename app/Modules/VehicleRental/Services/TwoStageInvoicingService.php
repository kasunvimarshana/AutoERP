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

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\DTOs\InvoiceSourceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceBalanceUpdater;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Payment\Services\PaymentAllocationReversalService;
use Modules\Payment\Services\PaymentAllocationService;
use Modules\Tax\DTOs\TaxAmountData;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Services\UserAccessResolver;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleItemType;
use Modules\VehicleRental\Enums\BillingCycleMode;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\BillingFinalizationMode;
use Modules\VehicleRental\Enums\MileagePolicy;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\Agreement;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\BillingCycleChart;
use Modules\VehicleRental\Models\BillingCycleItem;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleRentalReassignment;
use Modules\VehicleRental\Models\VehicleUse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class TwoStageInvoicingService
{
    private const WHOLE_CHARGE = '1.000000';

    private const OVERRIDE_PREFIX = 'Charge override [';

    private const RECOVERY_PREFIX = 'Expense recovery [';

    public const OVERRIDABLE_CHARGES = [
        'base_rent_amount' => 'Base rent',
        'excess_km_amount' => 'Excess mileage',
        'overtime_amount' => 'Driver overtime',
        'night_out_amount' => 'Night-out allowance',
        'tolls_amount' => 'Tolls',
    ];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly BaseRentPreview $baseRentPreview,
        private readonly TaxedSourceInvoiceFactory $invoiceFactory,
        private readonly InvoiceCreationService $invoiceService,
        private readonly InvoiceStatusService $invoiceStatusService,
        private readonly InvoiceBalanceUpdater $balanceUpdater,
        private readonly PaymentAllocationService $allocationService,
        private readonly PaymentAllocationReversalService $allocationReversalService,
        private readonly BillingCycleNumberService $cycleNumberService,
        private readonly RentalCalendar $calendar,
        private readonly RentalDriverPricing $driverPricing,
        private readonly RentalAirConditioningPricing $airConditioningPricing,
        private readonly RentalUsagePricing $usagePricing,
        private readonly OwnerSettlementBillingService $ownerSettlements,
        private readonly RentalChargeDocuments $chargeDocuments,
        private readonly EmployeeQueryService $employees,
        private readonly UserAccessResolver $access,
    ) {}

    public function createCycle(
        AgreementKind $kind,
        AgreementContext $context,
        int $agreementId,
        array $input
    ): BillingCycle {
        $this->authorization->assertBilling($context, $kind);

        $periodFrom = (string) ($input['period_from'] ?? '');
        $periodUntil = (string) ($input['period_until'] ?? '');
        if ($periodFrom === '' || $periodUntil === '') {
            throw ValidationException::withMessages(['period' => ['Specify both period from and period until.']]);
        }

        $timezone = $this->calendar->timezone($context);
        $from = CarbonImmutable::parse($periodFrom, $timezone)->startOfDay();
        $until = CarbonImmutable::parse($periodUntil, $timezone)->endOfDay();
        if ($until->lessThan($from)) {
            throw ValidationException::withMessages(['period_until' => ['Period until must be on or after period from.']]);
        }

        return DB::transaction(function () use ($kind, $context, $agreementId, $input, $periodFrom, $periodUntil, $from, $until): BillingCycle {
            $customer = $kind === AgreementKind::Customer;
            $agreement = $customer
                ? CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->findOrFail($agreementId)
                : OwnerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->findOrFail($agreementId);
            if ($agreement->status === AgreementStatus::Draft) {
                throw ValidationException::withMessages(['agreement' => ['Activate the agreement before creating a billing cycle.']]);
            }
            if (! $customer) {
                $this->ownerSettlements->assertNoLiveSettlement($context, $agreementId, $periodFrom, $periodUntil);
            }
            $existingBase = ! empty($input['use_existing_base_invoice']);
            $baseChargeModel = $customer ? CustomerBaseCharge::class : OwnerBaseCharge::class;
            $baseCharges = $baseChargeModel::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->where('agreement_id', $agreementId)
                ->whereNull('voided_at')
                ->where('period_from', '<=', $periodUntil)
                ->where('period_until', '>=', $periodFrom)
                ->get();
            $baseSource = BaseChargeSource::forKind($kind)->value;
            $baseCharge = null;
            $priorInvoice = null;
            if ($existingBase) {
                $baseCharge = $baseCharges->count() === 1 ? $baseCharges->first() : null;
                if (! $customer || $baseCharge === null || $baseCharge->period_from !== $periodFrom || $baseCharge->period_until !== $periodUntil) {
                    throw ValidationException::withMessages(['use_existing_base_invoice' => ['The cycle dates must exactly match one recorded customer base charge.']]);
                }
                $priorInvoices = Invoice::query()
                    ->where('tenant_id', $context->tenantId)
                    ->where('organization_unit_id', $context->organizationUnitId)
                    ->where('invoice_type', InvoiceType::Sales)
                    ->where('direction', InvoiceDirection::Outbound)
                    ->where('party_type', InvoicePartyType::Customer)
                    ->where('party_id', $agreement->customer_id)
                    ->where('currency_id', $agreement->currency_id)
                    ->whereNotIn('status', [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed])
                    ->whereHas('sources', fn (Builder $query) => $query->where('source_type', $baseSource)->where('source_id', $baseCharge->id))
                    ->has('sources', '=', 1)
                    ->lockForUpdate()
                    ->get();
                if ($priorInvoices->count() !== 1) {
                    throw ValidationException::withMessages(['use_existing_base_invoice' => ['Select dates with one active customer base rent invoice in the agreement currency.']]);
                }
                $priorInvoice = $priorInvoices->sole();
            } else {
                $this->chargeDocuments->assertChargesHaveNoLiveDocuments($context, $baseSource, $baseCharges->modelKeys());
            }

            $foreignCol = $customer ? 'customer_agreement_id' : 'owner_agreement_id';
            $overlapExists = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where($foreignCol, $agreement->id)
                ->where('status', '!=', BillingCycleStatus::Cancelled)
                ->where('period_from', '<=', $periodUntil)
                ->where('period_until', '>=', $periodFrom)
                ->exists();

            if ($overlapExists) {
                throw ValidationException::withMessages(['period' => ['A billing cycle already covers an overlapping period for this agreement.']]);
            }

            $rawBillingMode = (string) ($input['billing_mode'] ?? 'without_running_chart');
            $billingMode = match ($rawBillingMode) {
                'with_running_chart' => BillingCycleMode::WithRunningChart,
                default => BillingCycleMode::WithoutRunningChart,
            };
            if ($customer && $billingMode === BillingCycleMode::WithRunningChart) {
                $this->chargeDocuments->assertCustomerMileageDocumentsAvailable($context, $agreementId, $periodFrom, $periodUntil);
            }

            $rawFinalMode = (string) ($input['finalization_mode'] ?? 'supplementary_invoice');
            $finalizationMode = match ($rawFinalMode) {
                'consolidated', 'consolidated_revision' => BillingFinalizationMode::ConsolidatedRevision,
                default => BillingFinalizationMode::SupplementaryInvoice,
            };

            if ($priorInvoice !== null) {
                if (! empty($input['issue_initial_invoice']) || $finalizationMode === BillingFinalizationMode::ConsolidatedRevision) {
                    throw ValidationException::withMessages(['use_existing_base_invoice' => ['Keep the existing base rent invoice and select supplementary finalization.']]);
                }
                $baseRent = (string) $baseCharge->amount;
                $exchangeRate = (string) $priorInvoice->exchange_rate;
            } else {
                $preview = $this->baseRentPreview->calculate(
                    $kind,
                    $context,
                    $agreement->id,
                    [
                        'policy' => BaseRentPolicy::ActualCalendarDays->value,
                        'expected_version' => (int) $agreement->row_version,
                        'from' => $periodFrom,
                        'until' => $periodUntil,
                    ]
                );

                $baseRent = (string) ($preview['base_rent'] ?? $preview['amount'] ?? '0.000000');
                $exchangeRate = (string) ($input['exchange_rate'] ?? '1.000000');
            }
            $cycleNumber = $this->cycleNumberService->next($context, $periodFrom);

            $cycle = new BillingCycle;
            $cycle->tenant_id = $context->tenantId;
            $cycle->organization_unit_id = $context->organizationUnitId;
            $cycle->cycle_number = $cycleNumber;
            if ($customer) {
                $cycle->customer_agreement_id = $agreement->id;
            } else {
                $cycle->owner_agreement_id = $agreement->id;
            }
            if ($priorInvoice !== null) {
                $cycle->customer_base_charge_id = $baseCharge->id;
                $cycle->initial_invoice_id = $priorInvoice->id;
            }
            $cycle->period_from = $periodFrom;
            $cycle->period_until = $periodUntil;
            $cycle->status = $priorInvoice === null ? BillingCycleStatus::Draft : BillingCycleStatus::Stage1Generated;
            $cycle->billing_mode = $billingMode;
            $cycle->finalization_mode = $finalizationMode;
            $cycle->base_rent_amount = $baseRent;
            $cycle->excess_km_amount = '0.000000';
            $cycle->overtime_amount = '0.000000';
            $cycle->night_out_amount = '0.000000';
            $cycle->tolls_amount = '0.000000';
            $cycle->additions_amount = '0.000000';
            $cycle->deductions_amount = '0.000000';
            $cycle->net_subtotal = $baseRent;
            $cycle->tax_amount = '0.000000';
            $cycle->total_billed_amount = '0.000000';
            $cycle->total_paid_amount = '0.000000';
            $cycle->currency_id = $agreement->currency_id;
            $cycle->exchange_rate = $exchangeRate;
            $cycle->notes = $input['notes'] ?? null;
            $cycle->created_by = $context->actorId;
            $cycle->row_version = AgreementFields::INITIAL_VERSION;
            if ($priorInvoice !== null) {
                $cycle->tax_amount = $priorInvoice->tax_total;
                $cycle->total_billed_amount = $priorInvoice->grand_total;
                $cycle->total_paid_amount = $priorInvoice->paid_total;
            }
            $cycle->save();

            if ($billingMode === BillingCycleMode::WithoutRunningChart) {
                $this->addAgreedDriverCharge($cycle, $agreement, $from, $until);
                $this->syncAgreementAdjustmentsToCycle($cycle);
                $cycle->save();
            }

            $issueInitial = ! empty($input['issue_initial_invoice']);
            if ($issueInitial && $this->math->compare($baseRent, '0.000000') > 0) {
                $sourceType = 'vehicle_rental_billing_cycle';
                $itemization = $this->buildStage1Lines($context, $agreement, $cycle, $baseRent, $sourceType, $cycle->id);
                $itemization['referenceFields'][] = ['label' => 'Invoice Mode', 'value' => 'Provisional base rent'];
                $source = $this->prepareCycleDocument(
                    $kind, $context, $agreement, $cycle, $input, $sourceType, $baseRent, $itemization,
                    'Provisional base rent for '.$cycle->cycle_number, false, new Collection, includeCharts: false,
                );
                $invoice = $this->invoiceService->create($source);
                $cycle->initial_invoice_id = $invoice->id;
                $cycle->status = BillingCycleStatus::Stage1Generated;
                $cycle->tax_amount = $invoice->tax_total;
                $cycle->total_billed_amount = $invoice->grand_total;
                $cycle->save();
            }

            return $cycle->load(['customerAgreement', 'ownerAgreement', 'initialInvoice']);
        });
    }

    public function getCandidateRunningCharts(AgreementContext $context, int $cycleId): array
    {
        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['charts'])
            ->findOrFail($cycleId);

        $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
        $this->authorization->assertBilling($context, $kind);

        $attachedChartIds = $cycle->charts->pluck('running_chart_id')->all();
        $charts = $this->periodRunningCharts($context, $cycle)
            ->with(['vehicleUse.vehicle.make', 'vehicleUse.vehicle.model'])
            ->orderBy('starts_at')->orderBy('id')->get();
        if ($charts->isEmpty()) {
            return [];
        }
        $chartIds = $charts->modelKeys();
        $charges = $this->cycleChartUsageCharges($kind, $context, $cycle, $chartIds)->get(['id', 'running_chart_id']);
        $billedChargeIds = $this->chargeDocuments->liveChargeIds($context, UsageChargeSource::forKind($kind)->value, $charges->modelKeys());
        $chartsWithBilledUsage = $charges->whereIn('id', $billedChargeIds)->pluck('running_chart_id')->flip();
        $mileagePoolBilled = $kind === AgreementKind::Customer && $this->chargeDocuments->hasLiveCustomerMileageDocument(
            $context, $cycle->customer_agreement_id, $cycle->period_from->toDateString(), $cycle->period_until->toDateString(),
        );

        $finalizedInOtherCycles = BillingCycleChart::query()
            ->where('tenant_id', $context->tenantId)
            ->where('billing_cycle_id', '!=', $cycle->id)
            ->whereIn('running_chart_id', $chartIds)
            ->whereHas('billingCycle', function ($q) use ($cycle) {
                $q->where('status', BillingCycleStatus::Finalized);
                if ($cycle->customer_agreement_id !== null) {
                    $q->whereNotNull('customer_agreement_id');
                } else {
                    $q->whereNotNull('owner_agreement_id');
                }
            })
            ->pluck('running_chart_id')
            ->flip()
            ->all();

        $attachedInThisCycle = array_flip($attachedChartIds);

        return $charts->map(function (RunningChart $chart) use ($attachedInThisCycle, $finalizedInOtherCycles, $chartsWithBilledUsage, $mileagePoolBilled) {
            $vehicle = $chart->vehicleUse?->vehicle;
            $regNo = $vehicle?->registration_number ?? $vehicle?->vehicle_number ?? 'Unknown';
            $label = $this->vehicleBillingLabel($regNo, $vehicle);

            return [
                'id' => $chart->id,
                'reference' => $chart->reference,
                'starts_at' => $chart->starts_at?->toIso8601String(),
                'ends_at' => $chart->ends_at?->toIso8601String(),
                'commercial_km' => (string) ($chart->commercial_km ?? '0.000000'),
                'normal_ot_minutes' => (int) ($chart->normal_ot_minutes ?? 0),
                'double_ot_minutes' => (int) ($chart->double_ot_minutes ?? 0),
                'triple_ot_minutes' => (int) ($chart->triple_ot_minutes ?? 0),
                'night_outs' => (int) ($chart->night_outs ?? 0),
                'driver_name' => $chart->driver_name_snapshot ?? 'Assigned Driver',
                'driver_reference' => $chart->driver_reference_snapshot ?? '',
                'vehicle_id' => $chart->vehicleUse?->vehicle_id,
                'vehicle_number' => $regNo,
                'vehicle_label' => $label,
                'is_replacement' => $chart->vehicleUse?->replaces_use_id !== null,
                'is_attached' => isset($attachedInThisCycle[$chart->id]),
                'is_already_finalized' => isset($finalizedInOtherCycles[$chart->id]),
                'billing_blocker' => match (true) {
                    isset($finalizedInOtherCycles[$chart->id]) => 'Billed in another cycle',
                    $mileagePoolBilled => 'Mileage period billed separately',
                    $chartsWithBilledUsage->has($chart->id) => 'Usage billed separately',
                    default => null,
                },
            ];
        })->all();
    }

    /** @return Builder<RunningChart> */
    private function periodRunningCharts(AgreementContext $context, BillingCycle $cycle): Builder
    {
        $customer = $cycle->customer_agreement_id !== null;
        $agreementId = $cycle->customer_agreement_id ?? $cycle->owner_agreement_id;
        $foreignKey = $customer ? 'customer_agreement_id' : 'owner_agreement_id';
        [$start, $exclusiveEnd] = $this->chartWindow($context, $cycle);

        return RunningChart::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('status', RunningChartStatus::Finalized)
            ->whereHas('vehicleUse', fn (Builder $query) => $query->where($foreignKey, $agreementId))
            ->whereIn('entry_type', [$customer ? RunningChartEntryType::Customer : RunningChartEntryType::Owner, RunningChartEntryType::Combined])
            ->where('starts_at', '>=', $start)
            ->where('ends_at', '<=', $exclusiveEnd);
    }

    private function addAgreedDriverCharge(
        BillingCycle $cycle,
        Agreement $agreement,
        CarbonImmutable $from,
        CarbonImmutable $until,
        ?int $driverId = null,
    ): void {
        $driver = $this->driverPricing->forPeriod($agreement, $from, $until);
        if (! $this->math->isPositive($driver['amount'])) {
            return;
        }

        $item = new BillingCycleItem;
        $item->tenant_id = $cycle->tenant_id;
        $item->billing_cycle_id = $cycle->id;
        $item->item_type = BillingCycleItemType::Addition;
        $item->category = BillingCycleItemCategory::DriverSalary;
        $item->description = Str::limit('Agreed Driver Rate · '.$driver['formula'], 255, '');
        $item->quantity = isset($driver['days']) ? (string) $driver['days'] : self::WHOLE_CHARGE;
        $item->unit_rate = $driver['daily_rate'] ?? $driver['amount'];
        $item->amount = $driver['amount'];
        $item->driver_employee_id = $driverId;
        $item->save();
    }

    private function vehicleBillingLabel(string $registration, ?Vehicle $vehicle): string
    {
        $makeModel = trim(($vehicle?->make?->name ?? '').' '.($vehicle?->model?->name ?? ''));

        return $makeModel === '' ? $registration : $registration.' · '.$makeModel;
    }

    public function attachRunningCharts(
        AgreementContext $context,
        int $cycleId,
        array $chartIds,
        int $expectedVersion
    ): BillingCycle {
        return DB::transaction(function () use ($context, $cycleId, $chartIds, $expectedVersion): BillingCycle {
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($cycleId);

            $this->assertCycleVersion($cycle, $expectedVersion);

            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            if ($kind === AgreementKind::Customer) {
                // Lock the agreement before reads establish a snapshot that could miss a concurrent standalone invoice.
                $customer = $cycle->customerAgreement()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->firstOrFail();
                $cycle->setRelation('customerAgreement', $customer);
            }
            $this->authorization->assertBilling($context, $kind);

            if ($cycle->status === BillingCycleStatus::Finalized || $cycle->status === BillingCycleStatus::Cancelled) {
                throw ValidationException::withMessages(['cycle' => ['Cannot attach running charts to a finalized or cancelled cycle.']]);
            }

            $agreement = $cycle->customerAgreement ?? $cycle->ownerAgreement;
            $terms = $agreement?->terms ?? [];
            $agreementId = $cycle->customer_agreement_id ?? $cycle->owner_agreement_id;
            $foreignKey = $cycle->customer_agreement_id !== null ? 'customer_agreement_id' : 'owner_agreement_id';
            if ($cycle->items()->where('description', 'like', self::OVERRIDE_PREFIX.'%')->exists()) {
                throw ValidationException::withMessages(['chart_ids' => ['Remove the draft charge overrides before recalculating chart charges.']]);
            }

            $charts = RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $chartIds)
                ->with(['vehicleUse.vehicle'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (count($chartIds) !== $charts->count()) {
                throw ValidationException::withMessages(['chart_ids' => ['One or more running charts could not be found.']]);
            }

            [$start, $exclusiveEnd] = $this->chartWindow($context, $cycle);
            foreach ($charts as $chart) {
                if ((int) ($chart->vehicleUse?->$foreignKey ?? 0) !== (int) $agreementId) {
                    throw ValidationException::withMessages(['chart_ids' => ['One or more running charts do not belong to this agreement.']]);
                }
                if ($chart->status !== RunningChartStatus::Finalized) {
                    throw ValidationException::withMessages(['chart_ids' => ["Running chart {$chart->reference} must be finalized before attaching to a billing cycle."]]);
                }
                if (OperationalTime::database($chart->starts_at) < $start || OperationalTime::database($chart->ends_at) > $exclusiveEnd) {
                    throw ValidationException::withMessages(['chart_ids' => ["Running chart {$chart->reference} must fall entirely within the billing cycle period."]]);
                }
                if ($cycle->customer_agreement_id !== null && $chart->entry_type === RunningChartEntryType::Owner) {
                    throw ValidationException::withMessages(['chart_ids' => ["Running chart {$chart->reference} is an owner-specific entry and cannot be attached to a customer billing cycle."]]);
                }
                if ($cycle->owner_agreement_id !== null && $chart->entry_type === RunningChartEntryType::Customer) {
                    throw ValidationException::withMessages(['chart_ids' => ["Running chart {$chart->reference} is a customer-specific entry and cannot be attached to an owner billing cycle."]]);
                }
            }

            // Assert none are already finalized in another billing cycle of the same commercial kind
            $alreadyFinalized = BillingCycleChart::query()
                ->where('tenant_id', $context->tenantId)
                ->where('billing_cycle_id', '!=', $cycle->id)
                ->whereIn('running_chart_id', $chartIds)
                ->whereHas('billingCycle', function ($q) use ($cycle) {
                    $q->where('status', BillingCycleStatus::Finalized);
                    if ($cycle->customer_agreement_id !== null) {
                        $q->whereNotNull('customer_agreement_id');
                    } else {
                        $q->whereNotNull('owner_agreement_id');
                    }
                })
                ->exists();

            if ($alreadyFinalized) {
                throw ValidationException::withMessages(['chart_ids' => ['One or more running charts are already finalized in another billing cycle.']]);
            }
            if ($chartIds !== []) {
                $this->assertUsageAvailableForCycle($kind, $context, $cycle, $chartIds);
            }
            $cycle->charts()->delete();

            // Defect 4: Toll expenses aggregation
            $chartIds = $charts->pluck('id')->all();
            $totalCommercialKm = '0.000000';
            $totalNormalOtMinutes = 0;
            $totalDoubleOtMinutes = 0;
            $totalTripleOtMinutes = 0;
            $totalNightOuts = 0;

            foreach ($charts as $chart) {
                $commercialKm = (string) ($chart->commercial_km ?? '0.000000');
                $normalOt = (int) ($chart->normal_ot_minutes ?? 0);
                $doubleOt = (int) ($chart->double_ot_minutes ?? 0);
                $tripleOt = (int) ($chart->triple_ot_minutes ?? 0);
                $nightOuts = (int) ($chart->night_outs ?? 0);
                $vehicleId = (int) ($chart->vehicleUse?->vehicle_id ?? 0);

                $chartAttachment = new BillingCycleChart;
                $chartAttachment->tenant_id = $context->tenantId;
                $chartAttachment->billing_cycle_id = $cycle->id;
                $chartAttachment->running_chart_id = $chart->id;
                $chartAttachment->vehicle_id = $vehicleId;
                $chartAttachment->driver_name_snapshot = $chart->driver_name_snapshot;
                $chartAttachment->starts_at = $chart->starts_at;
                $chartAttachment->ends_at = $chart->ends_at;
                $chartAttachment->commercial_km = $commercialKm;
                $chartAttachment->normal_ot_minutes = $normalOt;
                $chartAttachment->double_ot_minutes = $doubleOt;
                $chartAttachment->triple_ot_minutes = $tripleOt;
                $chartAttachment->night_outs = $nightOuts;
                $chartAttachment->tolls_amount = '0.000000';
                $chartAttachment->is_replacement = (bool) ($chart->vehicleUse?->replaces_use_id !== null);
                $chartAttachment->save();

                $totalCommercialKm = $this->math->add($totalCommercialKm, $commercialKm, 6);
                $totalNormalOtMinutes += $normalOt;
                $totalDoubleOtMinutes += $doubleOt;
                $totalTripleOtMinutes += $tripleOt;
                $totalNightOuts += $nightOuts;
            }

            // Rates from agreement terms (unconfigured terms resolve to no automatic charge: '0.000000')
            $freeKmAllowance = (string) ($terms['included_km'] ?? $terms['free_km_allowance'] ?? '0.000000');
            $excessKmRate = (string) ($terms['excess_km_rate'] ?? '0.000000');
            $normalOtRatePerHour = (string) ($terms['normal_ot_rate'] ?? '0.000000');
            $doubleOtRatePerHour = (string) ($terms['double_ot_rate'] ?? '0.000000');
            $tripleOtRatePerHour = (string) ($terms['triple_ot_rate'] ?? '0.000000');
            $nightOutRate = (string) ($terms['night_out_rate'] ?? '0.000000');

            // Replace generated charges when the chart selection changes.
            $cycle->items()
                ->where('category', BillingCycleItemCategory::Other)
                ->where('description', 'like', 'Air Conditioning Differential%')
                ->delete();

            $cycle->items()
                ->where('category', BillingCycleItemCategory::DriverSalary)
                ->where('description', 'like', 'Agreed Driver Rate%')
                ->delete();

            foreach ($charts as $chart) {
                $ac = $this->airConditioningPricing->forChart($chart, $terms);
                if ($ac === null) {
                    continue;
                }

                $acItem = new BillingCycleItem;
                $acItem->tenant_id = $context->tenantId;
                $acItem->billing_cycle_id = $cycle->id;
                $acItem->item_type = BillingCycleItemType::Addition;
                $acItem->category = BillingCycleItemCategory::Other;
                $acItem->description = Str::limit($ac['label'].' · '.$ac['formula'], 255, '');
                $acItem->quantity = $ac['distance'];
                $acItem->unit_rate = $ac['rate'];
                $acItem->amount = $ac['amount'];
                $acItem->vehicle_id = $chart->vehicleUse?->vehicle_id;
                $acItem->driver_employee_id = $chart->driver_employee_id;
                $acItem->save();
            }

            $driverIds = $charts->pluck('driver_employee_id')->filter()->unique();
            $this->addAgreedDriverCharge($cycle, $agreement, $cycle->period_from, $cycle->period_until,
                $driverIds->count() === 1 ? (int) $driverIds->first() : null);

            // Sync authorized agreement adjustments to cycle
            $this->syncAgreementAdjustmentsToCycle($cycle);

            // Excess KM calculation
            $excessKm = '0.000000';
            if ($this->math->compare($totalCommercialKm, $freeKmAllowance) > 0) {
                $excessKm = $this->math->sub($totalCommercialKm, $freeKmAllowance, 6);
            }
            $excessKmAmount = $this->math->mul($excessKm, $excessKmRate, 6);

            // OT calculation
            $normalOtAmount = OvertimeCalculator::price($this->math, $totalNormalOtMinutes, $normalOtRatePerHour);

            $doubleOtAmount = OvertimeCalculator::price($this->math, $totalDoubleOtMinutes, $doubleOtRatePerHour);

            $tripleOtAmount = OvertimeCalculator::price($this->math, $totalTripleOtMinutes, $tripleOtRatePerHour);

            $overtimeAmount = $this->math->add($normalOtAmount, $doubleOtAmount, 6);
            $overtimeAmount = $this->math->add($overtimeAmount, $tripleOtAmount, 6);
            $nightOutAmount = $this->math->mul((string) $totalNightOuts, $nightOutRate, 6);

            $cycle->excess_km_amount = $excessKmAmount;
            $cycle->overtime_amount = $overtimeAmount;
            $cycle->night_out_amount = $nightOutAmount;
            $cycle->tolls_amount = '0.000000';

            $this->recalculateCycleTotals($cycle);

            $cycle->status = BillingCycleStatus::Stage2Attached;
            $cycle->billing_mode = BillingCycleMode::WithRunningChart;
            $cycle->row_version += 1;
            $cycle->save();

            return $cycle->load(['charts.runningChart', 'charts.vehicle', 'items']);
        });
    }

    private function assertUsageAvailableForCycle(AgreementKind $kind, AgreementContext $context, BillingCycle $cycle, array $chartIds): void
    {
        $chargeIds = $this->cycleChartUsageCharges($kind, $context, $cycle, $chartIds)->pluck('id')->all();
        $this->chargeDocuments->assertChargesHaveNoLiveDocuments($context, UsageChargeSource::forKind($kind)->value, $chargeIds);
        if ($kind === AgreementKind::Customer) {
            $this->chargeDocuments->assertCustomerMileageDocumentsAvailable($context, $cycle->customer_agreement_id, $cycle->period_from->toDateString(), $cycle->period_until->toDateString());
        }
    }

    private function cycleChartUsageCharges(AgreementKind $kind, AgreementContext $context, BillingCycle $cycle, array $chartIds): Builder
    {
        $customer = $kind === AgreementKind::Customer;
        $usageCharge = $customer ? CustomerUsageCharge::class : OwnerUsageCharge::class;

        return $usageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $customer ? $cycle->customer_agreement_id : $cycle->owner_agreement_id)
            ->whereNull('voided_at')
            ->whereIn('running_chart_id', $chartIds)
            ->when($customer, fn (Builder $query) => $query->where('component', '!=', MileagePolicy::COMPONENT));
    }

    public function addItem(
        AgreementContext $context,
        int $cycleId,
        array $data,
        int $expectedVersion
    ): BillingCycleItem {
        return DB::transaction(function () use ($context, $cycleId, $data, $expectedVersion): BillingCycleItem {
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($cycleId);

            $this->assertCycleVersion($cycle, $expectedVersion);

            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);

            if ($cycle->status === BillingCycleStatus::Finalized || $cycle->status === BillingCycleStatus::Cancelled) {
                throw ValidationException::withMessages(['cycle' => ['Cannot add items to a finalized or cancelled cycle.']]);
            }

            if (isset($data['adjustment_target'])) {
                $data = $this->replacementChargeItem($cycle, $data);
            }
            $itemType = BillingCycleItemType::from((string) $data['item_type']);
            $category = BillingCycleItemCategory::from((string) $data['category']);
            $quantity = (string) ($data['quantity'] ?? self::WHOLE_CHARGE);
            $unitRate = (string) $data['unit_rate'];
            $amount = $this->math->mul($quantity, $unitRate, 6);
            if (! preg_match(AgreementFields::DECIMAL_PATTERN, $amount)) {
                throw ValidationException::withMessages(['unit_rate' => ['Quantity multiplied by unit rate is outside the supported amount range.']]);
            }
            $vehicleId = ! empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : null;
            $driverEmployeeId = ! empty($data['driver_employee_id']) ? (int) $data['driver_employee_id'] : null;
            if ($vehicleId !== null && ! Vehicle::query()->forTenant($context->tenantId, $context->organizationUnitId)->whereKey($vehicleId)->exists()) {
                throw ValidationException::withMessages(['vehicle_id' => ['Select a vehicle available to this organization.']]);
            }
            if ($driverEmployeeId !== null) {
                try {
                    $this->employees->employee($driverEmployeeId, $context->tenantId, $context->organizationUnitId);
                } catch (ModelNotFoundException) {
                    throw ValidationException::withMessages(['driver_employee_id' => ['Select an employee available to this organization.']]);
                }
            }

            $item = new BillingCycleItem;
            $item->tenant_id = $context->tenantId;
            $item->billing_cycle_id = $cycle->id;
            $item->item_type = $itemType;
            $item->category = $category;
            $item->description = (string) ($data['description'] ?? $category->value);
            $item->quantity = $quantity;
            $item->unit_rate = $unitRate;
            $item->amount = $amount;
            $item->vehicle_id = $vehicleId;
            $item->driver_employee_id = $driverEmployeeId;
            $item->save();

            $this->recalculateCycleTotals($cycle);
            $cycle->row_version += 1;
            $cycle->save();

            return $item->load(['vehicle', 'driver']);
        });
    }

    private function replacementChargeItem(BillingCycle $cycle, array $data): array
    {
        $target = $data['adjustment_target'];
        $label = self::OVERRIDABLE_CHARGES[$target];
        $prefix = self::OVERRIDE_PREFIX.$label.']';
        if ($cycle->items()->where('description', 'like', $prefix.'%')->exists()) {
            throw ValidationException::withMessages(['adjustment_target' => ['Remove the existing override for this charge before adding a replacement.']]);
        }
        $original = (string) $cycle->{$target};
        $replacement = $this->math->normalize((string) $data['replacement_amount']);
        $difference = $this->math->sub($replacement, $original);
        if ($this->math->isZero($difference)) {
            throw ValidationException::withMessages(['replacement_amount' => ['Enter a different amount to change the calculated charge.']]);
        }

        return [
            'item_type' => $this->math->isNegative($difference) ? BillingCycleItemType::Deduction->value : BillingCycleItemType::Addition->value,
            'category' => BillingCycleItemCategory::Other->value,
            'unit_rate' => $this->math->abs($difference),
            'description' => Str::limit($prefix.' '.$original.' to '.$replacement.' - '.$data['description'], 255),
        ];
    }

    public function removeItem(
        AgreementContext $context,
        int $cycleId,
        int $itemId,
        int $expectedVersion
    ): void {
        DB::transaction(function () use ($context, $cycleId, $itemId, $expectedVersion): void {
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($cycleId);

            $this->assertCycleVersion($cycle, $expectedVersion);

            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);

            if ($cycle->status === BillingCycleStatus::Finalized || $cycle->status === BillingCycleStatus::Cancelled) {
                throw ValidationException::withMessages(['cycle' => ['Cannot remove items from a finalized or cancelled cycle.']]);
            }

            $item = BillingCycleItem::query()
                ->where('tenant_id', $context->tenantId)
                ->where('billing_cycle_id', $cycle->id)
                ->findOrFail($itemId);

            if (str_starts_with($item->description, 'Adjustment [ADJ-')) {
                throw ValidationException::withMessages(['item' => ['Exclude this authorized adjustment in the billing review to leave it pending.']]);
            }

            $item->delete();

            $this->recalculateCycleTotals($cycle);
            $cycle->row_version += 1;
            $cycle->save();
        });
    }

    public function previewFinalStage(AgreementContext $context, int $cycleId, array $choices = [], array $documentOptions = []): array
    {
        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['charts.runningChart', 'charts.vehicle.make', 'charts.vehicle.model', 'items.vehicle', 'items.driver', 'initialInvoice.balance'])
            ->findOrFail($cycleId);

        if ($cycle->status === BillingCycleStatus::Cancelled) {
            throw ValidationException::withMessages(['cycle' => ['Cannot preview final stage of a cancelled billing cycle.']]);
        }

        $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
        $this->authorization->assertBilling($context, $kind);

        $review = null;
        $documentReview = [];
        $unattachedChartCount = 0;
        $agreement = $cycle->customerAgreement ?? $cycle->ownerAgreement;
        if ($cycle->status !== BillingCycleStatus::Finalized) {
            if ($kind === AgreementKind::Customer) {
                $unattachedChartCount = $this->periodRunningCharts($context, $cycle)
                    ->whereKeyNot($cycle->charts->pluck('running_chart_id')->all())->count();
            }
            [$review, $adjustments, $overtime, $recoveries] = $this->reviewCycle($cycle, $this->openAgreementAdjustments($cycle)->get(), $choices,
                $this->customerRecoveries($context, $cycle, (string) ($documentOptions['invoice_date'] ?? $this->calendar->today($context)->toDateString())));
            if ($documentOptions !== []) {
                try {
                    $source = $this->prepareFinalDocument($kind, $context, $agreement, $cycle, $documentOptions + ['line_choices' => $choices], $review, $overtime, $adjustments, $recoveries);
                    $documentReview = [
                        'document_preview' => $source === null ? null : $this->documentPreview($source),
                        'document_preview_token' => $this->documentPreviewToken($cycle, $this->finalizationMode($cycle, $documentOptions), $documentOptions, $source),
                    ];
                } catch (ValidationException $exception) {
                    $documentReview = ['document_preview_errors' => $exception->errors()];
                }
            }
        } elseif ($choices !== []) {
            throw ValidationException::withMessages(['line_choices' => ['This billing cycle has already been finalized.']]);
        }

        $terms = $agreement?->terms ?? [];
        $grossDelta = $cycle->initial_invoice_id === null
            ? (string) $cycle->net_subtotal
            : $this->math->sub((string) $cycle->net_subtotal, (string) $cycle->base_rent_amount, 6);
        $cycleDays = max(1, $cycle->period_from->diffInDays($cycle->period_until) + 1);

        $normalOtRate = (string) ($terms['normal_ot_rate'] ?? '0.000000');
        $doubleOtRate = (string) ($terms['double_ot_rate'] ?? '0.000000');
        $tripleOtRate = (string) ($terms['triple_ot_rate'] ?? '0.000000');
        $nightOutRate = (string) ($terms['night_out_rate'] ?? '0.000000');

        // Physical custody calculation derived from VehicleUse handover/return boundaries
        $foreignKey = $cycle->customer_agreement_id !== null ? 'customer_agreement_id' : 'owner_agreement_id';
        $agreementId = $cycle->customer_agreement_id ?? $cycle->owner_agreement_id;
        $timezone = $this->calendar->timezone($context);
        [$fromInstant, $untilInstant] = $this->chartWindow($context, $cycle);

        $uses = VehicleUse::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where($foreignKey, $agreementId)
            ->where('starts_at', '<', $untilInstant)
            ->where(function ($q) use ($fromInstant) {
                $q->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $fromInstant)
                    ->orWhere('returned_at', '>=', $fromInstant);
            })
            ->where('status', '!=', VehicleUseStatus::Cancelled->value)
            ->with(['vehicle.make', 'vehicle.model'])
            ->orderBy('starts_at')
            ->get();

        $totalCustodyDays = 0;
        $custodyMap = [];
        $useCount = $uses->count();
        foreach ($uses as $index => $use) {
            $handoverTime = $use->handed_over_at ?? $use->starts_at;
            $returnTime = $use->returned_at ?? $use->ends_at;

            $startStr = $handoverTime?->setTimezone($timezone)->toDateString() ?? $cycle->period_from->toDateString();
            $endStr = $returnTime?->setTimezone($timezone)->toDateString() ?? $cycle->period_until->toDateString();

            $uStartDay = CarbonImmutable::parse(max($startStr, $cycle->period_from->toDateString()))->startOfDay();
            $uEndDay = CarbonImmutable::parse(min($endStr, $cycle->period_until->toDateString()))->startOfDay();

            if ($uStartDay->greaterThan($uEndDay)) {
                $days = 0;
            } else {
                $hasNextConsecutive = false;
                if ($index < $useCount - 1) {
                    $nextUse = $uses[$index + 1];
                    $nextHandover = ($nextUse->handed_over_at ?? $nextUse->starts_at)?->setTimezone($timezone)->toDateString() ?? $cycle->period_from->toDateString();
                    $nextStartDay = CarbonImmutable::parse(max($nextHandover, $cycle->period_from->toDateString()))->startOfDay();
                    if (($nextStartDay->equalTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))
                        || ($nextUse->replaces_use_id === $use->id && $nextStartDay->lessThanOrEqualTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))) {
                        $hasNextConsecutive = true;
                    }
                }

                if ($hasNextConsecutive) {
                    $days = (int) min($cycleDays, $uStartDay->diffInDays($uEndDay));
                } else {
                    $days = (int) min($cycleDays, $uStartDay->diffInDays($uEndDay) + 1);
                }
            }

            if ($days > 0) {
                $custodyMap[$use->vehicle_id] = ($custodyMap[$use->vehicle_id] ?? 0) + $days;
                $totalCustodyDays += $days;
            }
        }

        // 1. Vehicle Attributions (handles both with and without running charts)
        $vehicleAttributions = [];
        $chartsByVehicle = $cycle->charts->groupBy('vehicle_id');
        $totalCycleCommercialKm = '0.000000';
        foreach ($cycle->charts as $c) {
            $totalCycleCommercialKm = $this->math->add($totalCycleCommercialKm, (string) ($c->commercial_km ?? '0.000000'), 6);
        }

        if ($chartsByVehicle->isNotEmpty()) {
            foreach ($chartsByVehicle as $vehicleId => $vCharts) {
                $vehicle = $vCharts->first()->vehicle ?? Vehicle::query()->with(['make', 'model'])->forTenant($context->tenantId)->find($vehicleId);
                $regNo = $vehicle?->registration_number ?? $vehicle?->vehicle_number ?? "Vehicle #{$vehicleId}";
                $label = $this->vehicleBillingLabel($regNo, $vehicle);
                $isReplacement = (bool) $vCharts->first()->is_replacement;

                $vKm = '0.000000';
                $vNormalOt = 0;
                $vDoubleOt = 0;
                $vTripleOt = 0;
                $vNightOuts = 0;
                foreach ($vCharts as $vc) {
                    $vKm = $this->math->add($vKm, (string) $vc->commercial_km, 6);
                    $vNormalOt += (int) $vc->normal_ot_minutes;
                    $vDoubleOt += (int) $vc->double_ot_minutes;
                    $vTripleOt += (int) ($vc->triple_ot_minutes ?? 0);
                    $vNightOuts += (int) $vc->night_outs;
                }

                // Custody days derived from VehicleUse handover/return boundaries
                $custodyDays = $custodyMap[$vehicleId] ?? $cycleDays;

                $vBaseRent = ($chartsByVehicle->count() > 1 && $totalCustodyDays > 0)
                    ? $this->math->div($this->math->mul((string) $cycle->base_rent_amount, (string) $custodyDays, 6), (string) $totalCustodyDays, 6)
                    : (string) $cycle->base_rent_amount;

                // Excess KM and Tolls attribution
                $vExcessKm = '0.000000';
                $vTolls = '0.000000';
                if ($this->math->compare($totalCycleCommercialKm, '0.000000') > 0) {
                    if ($this->math->compare((string) $cycle->excess_km_amount, '0.000000') > 0) {
                        $vExcessKm = $this->math->div($this->math->mul((string) $cycle->excess_km_amount, $vKm, 6), $totalCycleCommercialKm, 6);
                    }
                    if ($this->math->compare((string) $cycle->tolls_amount, '0.000000') > 0) {
                        $vTolls = $this->math->div($this->math->mul((string) $cycle->tolls_amount, $vKm, 6), $totalCycleCommercialKm, 6);
                    }
                } elseif ($chartsByVehicle->count() === 1) {
                    $vExcessKm = (string) $cycle->excess_km_amount;
                    $vTolls = (string) $cycle->tolls_amount;
                } elseif ($chartsByVehicle->count() > 1 && $totalCustodyDays > 0) {
                    $vExcessKm = $this->math->div($this->math->mul((string) $cycle->excess_km_amount, (string) $custodyDays, 6), (string) $totalCustodyDays, 6);
                    $vTolls = $this->math->div($this->math->mul((string) $cycle->tolls_amount, (string) $custodyDays, 6), (string) $totalCustodyDays, 6);
                }

                $vNormalOtHours = $this->math->div((string) $vNormalOt, '60', 6);
                $vDoubleOtHours = $this->math->div((string) $vDoubleOt, '60', 6);
                $vTripleOtHours = $this->math->div((string) $vTripleOt, '60', 6);

                $vNormalOtAmt = OvertimeCalculator::price($this->math, $vNormalOt, $normalOtRate);
                $vDoubleOtAmt = OvertimeCalculator::price($this->math, $vDoubleOt, $doubleOtRate);
                $vTripleOtAmt = OvertimeCalculator::price($this->math, $vTripleOt, $tripleOtRate);
                $vOtAmt = $this->math->add($vNormalOtAmt, $vDoubleOtAmt, 6);
                $vOtAmt = $this->math->add($vOtAmt, $vTripleOtAmt, 6);
                $vNightOutAmt = $this->math->mul((string) $vNightOuts, $nightOutRate, 6);

                // Attributed ad-hoc additions & deductions for this vehicle
                $vAdditions = '0.000000';
                $vDeductions = '0.000000';
                foreach ($cycle->items as $item) {
                    $matches = ((int) $item->vehicle_id === (int) $vehicleId)
                        || ($item->vehicle_id === null && $item->driver_employee_id === null && $chartsByVehicle->count() === 1);
                    if ($matches) {
                        if ($item->item_type === BillingCycleItemType::Addition) {
                            $vAdditions = $this->math->add($vAdditions, (string) $item->amount, 6);
                        } else {
                            $vDeductions = $this->math->add($vDeductions, (string) $item->amount, 6);
                        }
                    }
                }

                $vSubtotal = $this->math->add($vBaseRent, $vExcessKm, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vOtAmt, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vNightOutAmt, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vTolls, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vAdditions, 6);
                $vSubtotal = $this->math->compare($vSubtotal, $vDeductions) > 0
                    ? $this->math->sub($vSubtotal, $vDeductions, 6)
                    : '0.000000';

                $vehicleAttributions[] = [
                    'vehicle_id' => (int) $vehicleId,
                    'vehicle_number' => $regNo,
                    'vehicle_label' => $label,
                    'is_replacement' => $isReplacement,
                    'charts_count' => $vCharts->count(),
                    'custody_days' => $custodyDays,
                    'total_km' => $vKm,
                    'normal_ot_minutes' => $vNormalOt,
                    'double_ot_minutes' => $vDoubleOt,
                    'triple_ot_minutes' => $vTripleOt,
                    'normal_ot_hours' => $vNormalOtHours,
                    'double_ot_hours' => $vDoubleOtHours,
                    'triple_ot_hours' => $vTripleOtHours,
                    'night_outs' => $vNightOuts,
                    'allocated_base_rent' => $vBaseRent,
                    'allocated_excess_km_amount' => $vExcessKm,
                    'allocated_tolls_amount' => $vTolls,
                    'allocated_ot_amount' => $vOtAmt,
                    'allocated_night_out_amount' => $vNightOutAmt,
                    'attributed_additions' => $vAdditions,
                    'attributed_deductions' => $vDeductions,
                    'subtotal' => $vSubtotal,
                ];
            }
        } else {
            // Non-Running Chart mode: derive vehicle attributions from VehicleUse custody periods grouped by vehicle
            $usesByVehicle = $uses->groupBy('vehicle_id');
            foreach ($usesByVehicle as $vehicleId => $vUses) {
                $firstUse = $vUses->first();
                $vehicle = $firstUse->vehicle ?? Vehicle::query()->with(['make', 'model'])->forTenant($context->tenantId)->find($vehicleId);
                $vehicleId = (int) $vehicleId;
                $regNo = $vehicle?->registration_number ?? $vehicle?->vehicle_number ?? "Vehicle #{$vehicleId}";
                $label = $this->vehicleBillingLabel($regNo, $vehicle);
                $days = $custodyMap[$vehicleId] ?? 0;
                if ($days === 0 && $usesByVehicle->count() > 1 && $totalCustodyDays > 0) {
                    continue;
                }
                if ($days === 0) {
                    $days = $cycleDays;
                }

                $vBaseRent = ($usesByVehicle->count() > 1 && $totalCustodyDays > 0)
                    ? $this->math->div($this->math->mul((string) $cycle->base_rent_amount, (string) $days, 6), (string) $totalCustodyDays, 6)
                    : (string) $cycle->base_rent_amount;

                // Excess KM and Tolls attribution in Non-Running Chart mode
                $vExcessKm = '0.000000';
                $vTolls = '0.000000';
                if ($usesByVehicle->count() > 1 && $totalCustodyDays > 0) {
                    $vExcessKm = $this->math->div($this->math->mul((string) $cycle->excess_km_amount, (string) $days, 6), (string) $totalCustodyDays, 6);
                    $vTolls = $this->math->div($this->math->mul((string) $cycle->tolls_amount, (string) $days, 6), (string) $totalCustodyDays, 6);
                } else {
                    $vExcessKm = (string) $cycle->excess_km_amount;
                    $vTolls = (string) $cycle->tolls_amount;
                }

                $vAdditions = '0.000000';
                $vDeductions = '0.000000';
                foreach ($cycle->items as $item) {
                    $matches = ((int) $item->vehicle_id === $vehicleId)
                        || ($item->vehicle_id === null && $item->driver_employee_id === null && $usesByVehicle->count() === 1);
                    if ($matches) {
                        if ($item->item_type === BillingCycleItemType::Addition) {
                            $vAdditions = $this->math->add($vAdditions, (string) $item->amount, 6);
                        } else {
                            $vDeductions = $this->math->add($vDeductions, (string) $item->amount, 6);
                        }
                    }
                }

                $vSubtotal = $this->math->add($vBaseRent, $vExcessKm, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vTolls, 6);
                $vSubtotal = $this->math->add($vSubtotal, $vAdditions, 6);
                $vSubtotal = $this->math->compare($vSubtotal, $vDeductions) > 0
                    ? $this->math->sub($vSubtotal, $vDeductions, 6)
                    : '0.000000';

                $vehicleAttributions[] = [
                    'vehicle_id' => $vehicleId,
                    'vehicle_number' => $regNo,
                    'vehicle_label' => $label,
                    'is_replacement' => $vUses->contains(fn ($u) => $u->replaces_use_id !== null),
                    'charts_count' => 0,
                    'custody_days' => $days,
                    'total_km' => '0.000000',
                    'normal_ot_minutes' => 0,
                    'double_ot_minutes' => 0,
                    'triple_ot_minutes' => 0,
                    'normal_ot_hours' => '0.000000',
                    'double_ot_hours' => '0.000000',
                    'triple_ot_hours' => '0.000000',
                    'night_outs' => 0,
                    'allocated_base_rent' => $vBaseRent,
                    'allocated_excess_km_amount' => $vExcessKm,
                    'allocated_tolls_amount' => $vTolls,
                    'allocated_ot_amount' => '0.000000',
                    'allocated_night_out_amount' => '0.000000',
                    'attributed_additions' => $vAdditions,
                    'attributed_deductions' => $vDeductions,
                    'subtotal' => $vSubtotal,
                ];
            }
        }

        // 2. Driver Attributions
        $driverAttributions = [];
        $chartsByDriver = $cycle->charts->groupBy(fn (BillingCycleChart $chart) => $chart->runningChart?->driver_name_snapshot ?? 'Assigned Driver');
        $handledDriverIds = [];

        foreach ($chartsByDriver as $driverName => $dCharts) {
            $dKm = '0.000000';
            $dNormalOt = 0;
            $dDoubleOt = 0;
            $dTripleOt = 0;
            $dNightOuts = 0;
            $driverRef = '';
            $driverEmployeeId = null;

            foreach ($dCharts as $dc) {
                $dKm = $this->math->add($dKm, (string) $dc->commercial_km, 6);
                $dNormalOt += (int) $dc->normal_ot_minutes;
                $dDoubleOt += (int) $dc->double_ot_minutes;
                $dTripleOt += (int) ($dc->triple_ot_minutes ?? 0);
                $dNightOuts += (int) $dc->night_outs;
                if ($dc->runningChart?->driver_reference_snapshot) {
                    $driverRef = $dc->runningChart->driver_reference_snapshot;
                }
                if ($dc->runningChart?->driver_employee_id) {
                    $driverEmployeeId = $dc->runningChart->driver_employee_id;
                    $handledDriverIds[$driverEmployeeId] = true;
                }
            }

            $dNormalOtHours = $this->math->div((string) $dNormalOt, '60', 6);
            $dNormalOtAmt = OvertimeCalculator::price($this->math, $dNormalOt, $normalOtRate);

            $dDoubleOtHours = $this->math->div((string) $dDoubleOt, '60', 6);
            $dDoubleOtAmt = OvertimeCalculator::price($this->math, $dDoubleOt, $doubleOtRate);

            $dTripleOtHours = $this->math->div((string) $dTripleOt, '60', 6);
            $dTripleOtAmt = OvertimeCalculator::price($this->math, $dTripleOt, $tripleOtRate);

            $dOtAmt = $this->math->add($dNormalOtAmt, $dDoubleOtAmt, 6);
            $dOtAmt = $this->math->add($dOtAmt, $dTripleOtAmt, 6);
            $dNightOutAmt = $this->math->mul((string) $dNightOuts, $nightOutRate, 6);

            // Attributed driver ad-hoc items
            $dAdditions = '0.000000';
            $dDeductions = '0.000000';
            foreach ($cycle->items as $item) {
                $matches = false;
                if ($driverEmployeeId !== null && (int) $item->driver_employee_id === (int) $driverEmployeeId) {
                    $matches = true;
                } elseif ($item->driver_employee_id === null && ! empty(trim((string) $driverName)) && str_contains(strtolower($item->description), strtolower(trim((string) $driverName)))) {
                    $matches = true;
                }
                if ($matches) {
                    if ($item->item_type === BillingCycleItemType::Addition) {
                        $dAdditions = $this->math->add($dAdditions, (string) $item->amount, 6);
                    } else {
                        $dDeductions = $this->math->add($dDeductions, (string) $item->amount, 6);
                    }
                }
            }

            $dEarnings = $this->math->add($dOtAmt, $dNightOutAmt, 6);
            $dEarnings = $this->math->add($dEarnings, $dAdditions, 6);
            $dEarnings = $this->math->compare($dEarnings, $dDeductions) > 0
                ? $this->math->sub($dEarnings, $dDeductions, 6)
                : '0.000000';

            $driverAttributions[] = [
                'driver_employee_id' => $driverEmployeeId,
                'driver_name' => (string) $driverName,
                'driver_reference' => $driverRef,
                'charts_count' => $dCharts->count(),
                'total_km' => $dKm,
                'normal_ot_hours' => $dNormalOtHours,
                'normal_ot_amount' => $dNormalOtAmt,
                'double_ot_hours' => $dDoubleOtHours,
                'double_ot_amount' => $dDoubleOtAmt,
                'triple_ot_hours' => $dTripleOtHours,
                'triple_ot_amount' => $dTripleOtAmt,
                'night_outs' => $dNightOuts,
                'night_out_amount' => $dNightOutAmt,
                'attributed_additions' => $dAdditions,
                'attributed_deductions' => $dDeductions,
                'total_earnings' => $dEarnings,
            ];
        }

        // Include drivers who have attributed line items but no running charts
        $itemsWithDriver = $cycle->items->whereNotNull('driver_employee_id');
        foreach ($itemsWithDriver as $item) {
            $drvId = (int) $item->driver_employee_id;
            if (isset($handledDriverIds[$drvId])) {
                continue;
            }
            $handledDriverIds[$drvId] = true;
            $driver = $item->driver ?? HrEmployee::query()->forTenant($context->tenantId)->find($drvId);
            $dName = $driver?->display_name ?? "Employee #{$drvId}";
            $dRef = $driver?->employee_number ?? $driver?->code ?? '';

            $dAdditions = '0.000000';
            $dDeductions = '0.000000';
            foreach ($cycle->items->where('driver_employee_id', $drvId) as $dItem) {
                if ($dItem->item_type === BillingCycleItemType::Addition) {
                    $dAdditions = $this->math->add($dAdditions, (string) $dItem->amount, 6);
                } else {
                    $dDeductions = $this->math->add($dDeductions, (string) $dItem->amount, 6);
                }
            }
            $dEarnings = $this->math->compare($dAdditions, $dDeductions) > 0
                ? $this->math->sub($dAdditions, $dDeductions, 6)
                : '0.000000';

            $driverAttributions[] = [
                'driver_employee_id' => $drvId,
                'driver_name' => $dName,
                'driver_reference' => $dRef,
                'charts_count' => 0,
                'total_km' => '0.000000',
                'normal_ot_hours' => '0.000000',
                'normal_ot_amount' => '0.000000',
                'double_ot_hours' => '0.000000',
                'double_ot_amount' => '0.000000',
                'triple_ot_hours' => '0.000000',
                'triple_ot_amount' => '0.000000',
                'night_outs' => 0,
                'night_out_amount' => '0.000000',
                'attributed_additions' => $dAdditions,
                'attributed_deductions' => $dDeductions,
                'total_earnings' => $dEarnings,
            ];
        }

        // 3. Line Items
        $lineItems = $cycle->items->map(function (BillingCycleItem $item) {
            $vehicle = $item->vehicle;
            $driver = $item->driver;

            return [
                'id' => $item->id,
                'item_type' => $item->item_type->value,
                'category' => $item->category->value,
                'description' => $item->description,
                'quantity' => (string) $item->quantity,
                'unit_rate' => (string) $item->unit_rate,
                'amount' => (string) $item->amount,
                'vehicle_id' => $item->vehicle_id,
                'vehicle_number' => $vehicle?->registration_number ?? $vehicle?->vehicle_number,
                'driver_employee_id' => $item->driver_employee_id,
                'driver_name' => $driver?->display_name,
            ];
        })->all();

        // 4. Reassignments in this period
        $reassignments = VehicleRentalReassignment::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where(function ($q) use ($cycle) {
                if ($cycle->customer_agreement_id !== null) {
                    $q->where('customer_agreement_id', $cycle->customer_agreement_id);
                } else {
                    $q->where('previous_owner_agreement_id', $cycle->owner_agreement_id)
                        ->orWhere('new_owner_agreement_id', $cycle->owner_agreement_id);
                }
            })
            ->where('occurred_at', '>=', $fromInstant)
            ->where('occurred_at', '<', $untilInstant)
            ->with(['previousVehicle', 'newVehicle', 'previousDriver', 'newDriver'])
            ->orderBy('occurred_at')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'type' => $r->reassignment_type->value,
                'occurred_at' => $r->occurred_at?->toIso8601String(),
                'reason' => $r->reason,
                'previous_vehicle' => $r->previousVehicle?->registration_number ?? $r->previousVehicle?->vehicle_number,
                'new_vehicle' => $r->newVehicle?->registration_number ?? $r->newVehicle?->vehicle_number,
                'previous_driver' => $r->previousDriver?->display_name,
                'new_driver' => $r->newDriver?->display_name,
                'financial_status' => $r->financial_status->value,
                'financial_delta' => (string) $r->financial_delta_amount,
            ])
            ->all();

        return [
            'cycle_id' => $cycle->id,
            'cycle_number' => $cycle->cycle_number,
            ...$documentReview,
            'preview_token' => $this->financialReviewToken($cycle, $cycle->items, $review),
            'review_lines' => $review?->lines ?? [],
            'status' => $cycle->status->value,
            'period_from' => $cycle->period_from?->format('Y-m-d'),
            'period_until' => $cycle->period_until?->format('Y-m-d'),
            'billing_mode' => $cycle->billing_mode->value,
            'finalization_mode' => $cycle->finalization_mode->value,
            'base_rent_amount' => $cycle->base_rent_amount,
            'excess_km_amount' => $cycle->excess_km_amount,
            'overtime_amount' => $cycle->overtime_amount,
            'night_out_amount' => $cycle->night_out_amount,
            'tolls_amount' => $cycle->tolls_amount,
            'additions_amount' => $cycle->additions_amount,
            'deductions_amount' => $cycle->deductions_amount,
            'net_subtotal' => $cycle->net_subtotal,
            'tax_amount' => $cycle->tax_amount,
            'total_billed_amount' => $cycle->status === BillingCycleStatus::Finalized
                ? $cycle->total_billed_amount : (string) ($cycle->initialInvoice?->grand_total ?? '0.000000'),
            'initial_invoice' => $cycle->initialInvoice ? [
                'id' => $cycle->initialInvoice->id,
                'invoice_number' => $cycle->initialInvoice->invoice_number,
                'invoice_date' => $cycle->initialInvoice->invoice_date->toDateString(),
                'status' => $cycle->initialInvoice->status->value,
                'grand_total' => (string) $cycle->initialInvoice->grand_total,
                'paid_total' => (string) $cycle->initialInvoice->paid_total,
                'credit_total' => (string) $cycle->initialInvoice->credit_total,
                'balance_due' => (string) $cycle->initialInvoice->balance_due,
            ] : null,
            'gross_delta_amount' => $grossDelta,
            'has_running_charts' => $cycle->charts->isNotEmpty(),
            'charts_count' => $cycle->charts->count(),
            'unattached_chart_count' => $unattachedChartCount,
            'items_count' => $cycle->items->count(),
            'vehicle_attributions' => $vehicleAttributions,
            'driver_attributions' => $driverAttributions,
            'line_items' => $lineItems,
            'reassignments' => $reassignments,
        ];
    }

    public function previewQuotationDocument(AgreementContext $context, int $cycleId): array
    {
        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['charts.runningChart', 'charts.vehicle', 'items.vehicle', 'items.driver', 'initialInvoice.balance', 'customerAgreement.party', 'customerAgreement.vehicleUses.vehicle', 'ownerAgreement.party', 'ownerAgreement.vehicle'])
            ->whereNotNull('customer_agreement_id')
            ->findOrFail($cycleId);

        $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
        $this->authorization->assertBilling($context, $kind);

        $preview = $this->previewFinalStage($context, $cycleId);
        $agreement = $cycle->customerAgreement ?? $cycle->ownerAgreement;

        $review = $overtime = null;
        if ($cycle->status !== BillingCycleStatus::Finalized) {
            [$review, , $overtime] = $this->reviewCycle($cycle, $this->openAgreementAdjustments($cycle)->get(), [],
                $this->customerRecoveries($context, $cycle, $this->calendar->today($context)->toDateString()));
        }
        $charges = $this->buildFinalChargeLines($context, $agreement, $cycle, 'vehicle_rental_billing_cycle',
            $cycle->id, $review, $overtime, consolidated: true);
        $consolidated = $this->applyDeductionsAsDiscounts($charges['lines'], $charges['sourceLines'],
            $cycle->items->where('item_type', BillingCycleItemType::Deduction), $review);

        $linesArray = [];
        foreach ($consolidated['lines'] as $line) {
            $discount = isset($line->discountAmount) && is_numeric($line->discountAmount) ? (string) $line->discountAmount : '0.000000';
            $lineTotal = $this->math->sub(
                $this->math->mul((string) $line->quantity, (string) $line->unitPrice, 6),
                $discount,
                6
            );
            $linesArray[] = [
                'line_number' => $line->lineNumber,
                'description' => $line->description,
                'quantity' => (string) $line->quantity,
                'unit_price' => (string) $line->unitPrice,
                'discount_amount' => $discount,
                'line_total' => $lineTotal,
            ];
        }

        $party = $agreement?->party;
        $tripsCount = $cycle->charts->count();
        $commercialKm = $this->math->sum($cycle->charts->pluck('commercial_km')->map(fn ($amount): string => (string) ($amount ?? '0')));
        $normalOtMinutes = (int) $cycle->charts->sum('normal_ot_minutes');
        $doubleOtMinutes = (int) $cycle->charts->sum('double_ot_minutes');
        $tripleOtMinutes = (int) $cycle->charts->sum('triple_ot_minutes');
        $nightOuts = (int) $cycle->charts->sum('night_outs');

        $normalOtHours = $this->math->div((string) $normalOtMinutes, '60', 6);
        $doubleOtHours = $this->math->div((string) $doubleOtMinutes, '60', 6);
        $tripleOtHours = $this->math->div((string) $tripleOtMinutes, '60', 6);

        $assignedVehicles = $cycle->charts->map(fn ($c) => $c->vehicle?->registration_number ?? $c->vehicle?->vehicle_number)->filter()->unique()->values()->all();
        $assignedDrivers = $cycle->charts->pluck('runningChart.driver_name_snapshot')->filter()->unique()->values()->all();

        $grossSubtotal = $this->math->add(
            (string) $cycle->base_rent_amount,
            $this->math->add(
                (string) $cycle->excess_km_amount,
                $this->math->add(
                    (string) $cycle->overtime_amount,
                    $this->math->add(
                        (string) $cycle->night_out_amount,
                        $this->math->add((string) $cycle->tolls_amount, (string) $cycle->additions_amount, 6),
                        6
                    ),
                    6
                ),
                6
            ),
            6
        );

        $discountTotal = (string) $cycle->deductions_amount;
        $netSubtotal = (string) $cycle->net_subtotal;
        $taxAmount = (string) $cycle->tax_amount;
        $grandTotal = $this->math->compare((string) $cycle->total_billed_amount, '0.000000') > 0
            ? (string) $cycle->total_billed_amount
            : $this->math->add($netSubtotal, $taxAmount, 6);

        return [
            'quotation_number' => 'QUOT-'.($agreement?->reference ?? 'DRAFT')."-C{$cycle->cycle_number}",
            'quotation_date' => $this->calendar->today($context)->toDateString(),
            'currency_code' => $agreement?->currency_code_snapshot,
            'direction' => $kind === AgreementKind::Customer ? 'outbound' : 'inbound',
            'customer' => $party ? [
                'id' => $party->id,
                'name' => $party->display_name ?? $party->name,
                'email' => $party->email ?? null,
                'phone' => $party->phone ?? null,
            ] : null,
            'agreement' => [
                'id' => $agreement?->id,
                'reference' => $agreement?->reference,
                'billing_basis' => $agreement?->basis?->value ?? RentalBasis::Monthly->value,
                'starts_on' => $agreement?->starts_on?->toDateString(),
                'ends_on' => $agreement?->ends_on?->toDateString(),
            ],
            'billing_cycle' => [
                'id' => $cycle->id,
                'cycle_number' => $cycle->cycle_number,
                'period_from' => $cycle->period_from?->toDateString(),
                'period_until' => $cycle->period_until?->toDateString(),
                'status' => $cycle->status->value,
                'finalization_mode' => $cycle->finalization_mode->value,
            ],
            'period' => [
                'from' => $cycle->period_from?->toDateString(),
                'until' => $cycle->period_until?->toDateString(),
            ],
            'lines' => $linesArray,
            'telematics' => [
                'trips_count' => $tripsCount,
                'commercial_km' => $commercialKm,
                'normal_ot_hours' => $normalOtHours,
                'double_ot_hours' => $doubleOtHours,
                'triple_ot_hours' => $tripleOtHours,
                'night_outs' => $nightOuts,
                'assigned_vehicles' => $assignedVehicles,
                'assigned_drivers' => $assignedDrivers,
            ],
            'vehicle_attributions' => $preview['vehicle_attributions'] ?? [],
            'driver_attributions' => $preview['driver_attributions'] ?? [],
            'line_items' => $preview['line_items'] ?? [],
            'financial_breakdown' => [
                'base_rent' => (string) $cycle->base_rent_amount,
                'excess_km' => (string) $cycle->excess_km_amount,
                'overtime' => (string) $cycle->overtime_amount,
                'night_out' => (string) $cycle->night_out_amount,
                'tolls' => (string) $cycle->tolls_amount,
                'additions' => (string) $cycle->additions_amount,
                'deductions' => (string) $cycle->deductions_amount,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'net_subtotal' => $netSubtotal,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'net_payable' => $grandTotal,
            ],
        ];
    }

    public function finalize(
        AgreementContext $context,
        int $cycleId,
        array $data,
        int $expectedVersion
    ): BillingCycle {
        return DB::transaction(function () use ($context, $cycleId, $data, $expectedVersion): BillingCycle {
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($cycleId);

            $this->assertCycleVersion($cycle, $expectedVersion);

            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            if ($kind === AgreementKind::Customer) {
                $customer = $cycle->customerAgreement()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->firstOrFail();
                $cycle->setRelation('customerAgreement', $customer);
            }
            $this->authorization->assertBilling($context, $kind);

            if ($cycle->status === BillingCycleStatus::Cancelled) {
                throw ValidationException::withMessages(['cycle' => ['Cannot finalize a cancelled billing cycle.']]);
            }

            if ($cycle->status === BillingCycleStatus::Finalized) {
                throw ValidationException::withMessages(['cycle' => ['Billing cycle is already finalized.']]);
            }

            // Assert none of the attached charts have already been finalized in another cycle.
            $attachedChartIds = $cycle->charts()->pluck('running_chart_id')->all();
            if ($cycle->billing_mode === BillingCycleMode::WithRunningChart && $attachedChartIds === []) {
                throw ValidationException::withMessages(['chart_ids' => ['Attach at least one finalized running chart before finalizing a chart-based billing cycle.']]);
            }
            if (! empty($attachedChartIds)) {
                $alreadyFinalized = BillingCycleChart::query()
                    ->where('tenant_id', $context->tenantId)
                    ->where('billing_cycle_id', '!=', $cycle->id)
                    ->whereIn('running_chart_id', $attachedChartIds)
                    ->whereHas('billingCycle', function ($q) use ($cycle) {
                        $q->where('status', BillingCycleStatus::Finalized);
                        if ($cycle->customer_agreement_id !== null) {
                            $q->whereNotNull('customer_agreement_id');
                        } else {
                            $q->whereNotNull('owner_agreement_id');
                        }
                    })
                    ->exists();

                if ($alreadyFinalized) {
                    throw ValidationException::withMessages(['cycle' => ['One or more running charts attached to this billing cycle have already been finalized in another billing cycle.']]);
                }

                $finalizedCharts = RunningChart::query()
                    ->forContext($context->tenantId, $context->organizationUnitId)
                    ->whereIn('id', $attachedChartIds)
                    ->where('status', RunningChartStatus::Finalized)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                if ($finalizedCharts->count() !== count($attachedChartIds)) {
                    throw ValidationException::withMessages(['cycle' => ['One or more running charts attached to this billing cycle are reversed or no longer finalized. Update attached charts before finalizing.']]);
                }
                if ($kind === AgreementKind::Customer) {
                    $this->assertUsageAvailableForCycle($kind, $context, $cycle, $attachedChartIds);
                }
            }

            $finalizationMode = $this->finalizationMode($cycle, $data);
            $agreement = $cycle->customerAgreement ?? $cycle->ownerAgreement;

            $cycle->loadMissing(['items.vehicle', 'items.driver', 'charts.vehicle', 'charts.runningChart']);
            if ($cycle->initial_invoice_id !== null) {
                $initial = $cycle->initialInvoice()->where('tenant_id', $context->tenantId)
                    ->where('organization_unit_id', $context->organizationUnitId)->lockForUpdate()->firstOrFail();
                $cycle->setRelation('initialInvoice', $initial);
            }
            $adjustments = $this->openAgreementAdjustments($cycle)->lockForUpdate()->get();
            [$review, $openAdjustments, $overtime, $recoveries] = $this->reviewCycle($cycle, $adjustments, $data['line_choices'] ?? [],
                $this->customerRecoveries($context, $cycle, (string) ($data['invoice_date'] ?? $this->calendar->today($context)->toDateString()), lock: true));
            if (isset($data['preview_token']) && ! hash_equals($this->financialReviewToken($cycle, $cycle->items, $review), $data['preview_token'])) {
                throw new ConflictHttpException('The billing calculation changed. Refresh the preview before finalizing.');
            }
            $source = $this->prepareFinalDocument($kind, $context, $agreement, $cycle, $data, $review, $overtime, $openAdjustments, $recoveries);
            if (isset($data['document_preview_token'])
                && ! hash_equals($this->documentPreviewToken($cycle, $finalizationMode, $data, $source), $data['document_preview_token'])) {
                throw new ConflictHttpException('The invoice review changed. Review the latest document totals before finalizing.');
            }

            $notes = $review->auditNotes();
            if ($notes !== '') {
                $cycle->notes = trim(($cycle->notes ?? '')."\n".$notes);
            }

            $initial = $cycle->initialInvoice;
            $document = $source === null ? null : $this->invoiceService->create($source);
            if ($finalizationMode === BillingFinalizationMode::ConsolidatedRevision) {
                $cycle->final_invoice_id = $document->id;
                $cycle->tax_amount = (string) $document->tax_total;
                $cycle->total_billed_amount = (string) $document->grand_total;
                if ($initial !== null) {
                    $this->voidInitialInvoiceAndReallocate($context, $agreement, $cycle, $document);
                }
            } else {
                $cycle->supplementary_invoice_id = $document?->id;
                $initialTotal = (string) ($initial?->grand_total ?? '0');
                $initialTax = (string) ($initial?->tax_total ?? '0');
                if ($document?->invoice_type === InvoiceType::Credit) {
                    $net = $this->math->sub($initialTotal, (string) $document->grand_total);
                    $cycle->total_billed_amount = $this->math->isNegative($net) ? '0.000000' : $net;
                    $cycle->tax_amount = $this->math->sub($initialTax, (string) $document->tax_total);
                    if ($initial !== null && in_array($initial->status->value, $this->invoiceStatusService->settlementStatuses(), true)) {
                        $document = $this->postBillingInvoice($context, $document, 'Supplementary rental credit');
                        $remaining = (string) $initial->refresh()->balance_due;
                        if ($this->math->isPositive($remaining)) {
                            $credit = (string) $document->grand_total;
                            $this->balanceUpdater->allocateCredit($initial, 'invoice', $document->id,
                                $this->math->compare($credit, $remaining) > 0 ? $remaining : $credit);
                        }
                    }
                } else {
                    $cycle->total_billed_amount = $this->math->add($initialTotal, (string) ($document?->grand_total ?? '0'));
                    $cycle->tax_amount = $this->math->add($initialTax, (string) ($document?->tax_total ?? '0'));
                }
            }

            $this->persistReviewedItems($cycle);

            // Link any pre-existing authorized agreement adjustments to the finalized billing invoice
            $targetInvoiceId = $cycle->final_invoice_id ?? $cycle->supplementary_invoice_id;
            if ($targetInvoiceId === null && $openAdjustments->isNotEmpty()) {
                throw ValidationException::withMessages(['cycle' => ['The adjustments result in no supplementary document. Use a consolidated invoice to record the adjustment breakdown.']]);
            }
            if ($targetInvoiceId !== null) {
                foreach ($recoveries as $allocation) {
                    $allocation->invoice_id = $targetInvoiceId;
                    $allocation->status = RentalExpenseAllocationStatus::Invoiced;
                    $allocation->row_version += 1;
                    $allocation->updated_by = $context->actorId;
                    $allocation->save();
                }
                foreach ($openAdjustments as $adj) {
                    $adj->invoice_id = $targetInvoiceId;
                    $adj->status = AgreementAdjustmentStatus::Applied;
                    $adj->row_version += 1;
                    $adj->save();

                    $history = new AgreementAdjustmentHistory;
                    $history->tenant_id = $context->tenantId;
                    $history->adjustment_id = $adj->id;
                    $history->from_status = AgreementAdjustmentStatus::Authorized;
                    $history->to_status = AgreementAdjustmentStatus::Applied;
                    $history->reason = 'Applied on Billing Cycle '.$cycle->cycle_number.' finalization';
                    $history->user_id = $context->actorId;
                    $history->save();
                }
            }

            $cycle->finalization_mode = $finalizationMode;
            $cycle->status = BillingCycleStatus::Finalized;
            $cycle->finalized_by = $context->actorId;
            $cycle->finalized_at = now();
            $cycle->row_version += 1;
            $cycle->save();

            return $cycle->load(['customerAgreement', 'ownerAgreement', 'initialInvoice', 'finalInvoice', 'supplementaryInvoice']);
        });
    }

    public function cancelCycle(
        AgreementContext $context,
        int $cycleId,
        int $expectedVersion,
        ?string $reason = null
    ): BillingCycle {
        return DB::transaction(function () use ($context, $cycleId, $expectedVersion, $reason): BillingCycle {
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($cycleId);

            $this->assertCycleVersion($cycle, $expectedVersion);

            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);

            if ($cycle->status === BillingCycleStatus::Cancelled) {
                return $cycle;
            }

            if ($cycle->status === BillingCycleStatus::Finalized) {
                throw ValidationException::withMessages(['cycle' => ['Finalized billing cycles cannot be cancelled directly. Cancel the generated billing document instead.']]);
            }

            if ($cycle->initial_invoice_id !== null && $cycle->customer_base_charge_id === null) {
                $initInvoice = Invoice::query()->where('tenant_id', $context->tenantId)->find($cycle->initial_invoice_id);
                if ($initInvoice && ! in_array($initInvoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                    throw ValidationException::withMessages(['cycle' => ["This billing cycle has an active initial invoice ({$initInvoice->invoice_number}). Cancel the invoice instead."]]);
                }
            }

            if ($cycle->supplementary_invoice_id !== null) {
                $suppInvoice = Invoice::query()->where('tenant_id', $context->tenantId)->find($cycle->supplementary_invoice_id);
                if ($suppInvoice && ! in_array($suppInvoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                    throw ValidationException::withMessages(['cycle' => ["This billing cycle has an active supplementary invoice ({$suppInvoice->invoice_number}). Cancel the invoice instead."]]);
                }
            }

            if ($cycle->final_invoice_id !== null) {
                $finalInvoice = Invoice::query()->where('tenant_id', $context->tenantId)->find($cycle->final_invoice_id);
                if ($finalInvoice && ! in_array($finalInvoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                    throw ValidationException::withMessages(['cycle' => ["This billing cycle has an active final invoice ({$finalInvoice->invoice_number}). Cancel the invoice instead."]]);
                }
            }

            $cycle->charts()->delete();
            $cycle->status = BillingCycleStatus::Cancelled;
            if ($reason) {
                $cycle->notes = trim(($cycle->notes ?? '')."\n[Cancelled]: {$reason}");
            }
            $cycle->row_version += 1;
            $cycle->save();

            return $cycle->load(['customerAgreement', 'ownerAgreement']);
        });
    }

    public function getCycleStatementData(AgreementContext $context, int $cycleId): array
    {
        $preview = $this->previewFinalStage($context, $cycleId);
        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with([
                'charts.runningChart',
                'charts.vehicle',
                'items',
                'initialInvoice',
                'finalInvoice',
                'supplementaryInvoice',
                'customerAgreement.customer',
                'customerAgreement.currency',
                'ownerAgreement.supplier',
                'ownerAgreement.currency',
            ])
            ->findOrFail($cycleId);

        $agreement = $cycle->customerAgreement ?? $cycle->ownerAgreement;
        $party = $cycle->customerAgreement?->customer ?? $cycle->ownerAgreement?->supplier;
        $currencyCode = $agreement?->currency_code_snapshot ?? $agreement?->currency?->code ?? '';
        $timezone = $this->calendar->timezone($context);

        $driverAmount = $this->math->sum($cycle->items
            ->filter(fn ($it) => in_array($it->category, [BillingCycleItemCategory::DriverSalary, BillingCycleItemCategory::DriverAllowance], true))
            ->pluck('amount'));
        $documents = collect($cycle->finalInvoice !== null
            ? [$cycle->finalInvoice]
            : array_filter([$cycle->initialInvoice, $cycle->supplementaryInvoice]))
            ->unique('id')
            ->filter(fn (Invoice $invoice): bool => $invoice->invoice_type !== InvoiceType::Credit);
        $posted = $documents->filter(fn (Invoice $invoice): bool => in_array($invoice->status->value, $this->invoiceStatusService->settlementStatuses(), true));
        $unposted = $documents->filter(fn (Invoice $invoice): bool => in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true));
        $supplementaryCredit = $cycle->supplementaryInvoice;
        $isPostedCredit = $supplementaryCredit?->invoice_type === InvoiceType::Credit
            && in_array($supplementaryCredit->status->value, $this->invoiceStatusService->settlementStatuses(), true);
        $availableCredit = $isPostedCredit
            ? (string) $supplementaryCredit->balance_due : '0.000000';
        $hasCreditDocument = $isPostedCredit || ($supplementaryCredit?->invoice_type === InvoiceType::Credit
            && in_array($supplementaryCredit->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true));
        $billedTotal = $this->math->sub(
            $this->math->sum($posted->concat($unposted)->pluck('grand_total')),
            $hasCreditDocument ? (string) $supplementaryCredit->grand_total : '0',
        );
        $rawAdditions = (string) ($cycle->additions_amount ?? '0.000000');
        $netAdditions = $this->math->compare($rawAdditions, $driverAmount) >= 0
            ? $this->math->sub($rawAdditions, $driverAmount, 6)
            : $rawAdditions;
        $generated = $this->calendar->now($context);

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? 'Vehicle Rental Operations',
                'report_title' => 'Vehicle Rental Billing Statement & Invoicing Reconciliation',
                'is_owner_statement' => $cycle->owner_agreement_id !== null,
                'cycle_number' => $cycle->cycle_number,
                'as_of_date' => $generated->toDateString(),
                'generated_at' => $generated->format('d/m/Y H:i:s T'),
                'status' => strtoupper($cycle->status->value),
                'mode' => $cycle->billing_mode->value,
                'finalization_mode' => $cycle->finalization_mode->value,
            ],
            'agreement' => [
                'id' => $agreement?->id,
                'reference' => $agreement?->reference ?? '—',
                'starts_on' => $agreement?->starts_on?->format('d/m/Y') ?? '—',
                'ends_on' => $agreement?->ends_on?->format('d/m/Y') ?? 'Open-ended',
                'period_from' => $cycle->period_from?->format('d/m/Y'),
                'period_until' => $cycle->period_until?->format('d/m/Y'),
                'currency' => $currencyCode,
                'currency_precision' => $agreement?->currency?->decimal_places ?? 2,
            ],
            'party' => [
                'name' => $agreement?->party_name_snapshot ?: ($party?->display_name ?? $party?->name ?? 'Commercial Client'),
                'code' => $agreement?->party_code_snapshot ?? $party?->code ?? $party?->customer_number ?? '—',
                'phone' => $party?->phone ?? '—',
                'address' => $party?->billing_address ?? $party?->address ?? '—',
            ],
            'financials' => [
                'base_rent_amount' => $cycle->base_rent_amount,
                'driver_amount' => $driverAmount,
                'excess_km_amount' => $cycle->excess_km_amount,
                'overtime_amount' => $cycle->overtime_amount,
                'night_out_amount' => $cycle->night_out_amount,
                'tolls_amount' => $cycle->tolls_amount,
                'additions_amount' => $netAdditions,
                'deductions_amount' => $cycle->deductions_amount,
                'net_subtotal' => $cycle->net_subtotal,
                'tax_amount' => $cycle->tax_amount,
                'total_billed_amount' => $this->math->isNegative($billedTotal) ? '0.000000' : $billedTotal,
                'total_paid_amount' => $this->math->sum($posted->pluck('paid_total')),
                'total_credit_amount' => $this->math->sum($posted->pluck('credit_total')),
                'available_credit_amount' => $availableCredit,
                'unposted_amount' => $this->math->sum($unposted->pluck('balance_due')),
                'balance_due' => $this->math->sum($posted->pluck('balance_due')),
            ],
            'invoices' => [
                'initial' => $cycle->initialInvoice ? [
                    'number' => $cycle->initialInvoice->invoice_number,
                    'date' => $cycle->initialInvoice->invoice_date->format('d/m/Y'),
                    'total' => (string) $cycle->initialInvoice->grand_total,
                    'paid' => (string) $cycle->initialInvoice->paid_total,
                    'status' => $cycle->initialInvoice->status?->value ?? (string) $cycle->initialInvoice->status,
                ] : null,
                'supplementary' => $cycle->supplementaryInvoice ? [
                    'number' => $cycle->supplementaryInvoice->invoice_number,
                    'date' => $cycle->supplementaryInvoice->invoice_date->format('d/m/Y'),
                    'total' => (string) $cycle->supplementaryInvoice->grand_total,
                    'paid' => (string) $cycle->supplementaryInvoice->paid_total,
                    'status' => $cycle->supplementaryInvoice->status?->value ?? (string) $cycle->supplementaryInvoice->status,
                ] : null,
                'final' => $cycle->finalInvoice ? [
                    'number' => $cycle->finalInvoice->invoice_number,
                    'date' => $cycle->finalInvoice->invoice_date->format('d/m/Y'),
                    'total' => (string) $cycle->finalInvoice->grand_total,
                    'paid' => (string) $cycle->finalInvoice->paid_total,
                    'status' => $cycle->finalInvoice->status?->value ?? (string) $cycle->finalInvoice->status,
                ] : null,
            ],
            'vehicle_attributions' => $preview['vehicle_attributions'] ?? [],
            'driver_attributions' => $preview['driver_attributions'] ?? [],
            'charts' => $cycle->charts->map(fn (BillingCycleChart $c) => [
                'reference' => $c->runningChart?->reference ?? 'Chart unavailable',
                'starts_at' => $c->starts_at?->setTimezone($timezone)->format('d/m/Y H:i'),
                'ends_at' => $c->ends_at?->setTimezone($timezone)->format('d/m/Y H:i'),
                'commercial_km' => $c->commercial_km,
                'normal_ot_minutes' => $c->normal_ot_minutes,
                'double_ot_minutes' => $c->double_ot_minutes,
                'triple_ot_minutes' => $c->triple_ot_minutes,
                'night_outs' => $c->night_outs,
                'driver_name' => $c->runningChart?->driver_name_snapshot,
                'vehicle_number' => $c->vehicle?->registration_number ?? $c->vehicle?->vehicle_number ?? 'Vehicle unavailable',
                'is_replacement' => (bool) $c->is_replacement,
            ])->all(),
            'items' => $preview['line_items'] ?? [],
            'reassignments' => $preview['reassignments'] ?? [],
        ];
    }

    private function reviewCycle(BillingCycle $cycle, Collection $adjustments, array $choices, ?Collection $recoveries = null): array
    {
        $review = new RentalLineReview($this->math, 'billing-cycle:'.$cycle->tenant_id.':'.$cycle->id, $choices);
        $terms = ($cycle->customerAgreement ?? $cycle->ownerAgreement)->terms ?? [];
        $items = $cycle->items->reject(fn (BillingCycleItem $item): bool => Str::startsWith($item->description, ['Adjustment [ADJ-', self::RECOVERY_PREFIX]))->sortBy('id');
        $km = $this->math->sum($cycle->charts->pluck('commercial_km')->map(fn ($amount): string => (string) ($amount ?? '0')));
        $includedKm = $terms['included_km'] ?? $terms['free_km_allowance'] ?? '0';
        $kmRate = $terms['excess_km_rate'] ?? '0';
        $nights = $cycle->charts->sum('night_outs');
        $nightRate = $terms['night_out_rate'] ?? '0';
        $components = [
            'base_rent_amount' => 'Based on the agreement rate and covered rental period.',
            'excess_km_amount' => "max(0, {$km} km − {$includedKm} included km) × {$kmRate}/km",
            'night_out_amount' => "{$nights} × {$nightRate}/night",
            'tolls_amount' => 'Previously pooled tolls. Exclude this line and record any authorized recovery separately.',
        ];
        foreach ($components as $field => $formula) {
            $label = self::OVERRIDABLE_CHARGES[$field];
            $protected = ($field === 'base_rent_amount' && ($cycle->initial_invoice_id !== null
                || $cycle->customer_base_charge_id !== null || $cycle->owner_base_charge_id !== null))
                || $this->hasLegacyOverride($items, $label);
            $cycle->{$field} = $review->amount($field, $label, (string) $cycle->{$field}, $formula,
                ! $protected, ! $protected && $field !== 'tolls_amount') ?? '0.000000';
        }

        $overtime = $this->cycleOvertimeCharges($cycle, $terms);
        $protectedOvertime = $this->hasLegacyOverride($items, self::OVERRIDABLE_CHARGES['overtime_amount']);
        foreach ($overtime as $key => &$charge) {
            $charge['amount'] = $review->amount($key, $charge['label'], $charge['amount'], $charge['formula'],
                ! $protectedOvertime, ! $protectedOvertime) ?? '0.000000';
        }
        unset($charge);
        $cycle->overtime_amount = $this->math->sum(array_column($overtime, 'amount'));

        $selected = new Collection;
        foreach ($items as $item) {
            $deduction = $item->item_type === BillingCycleItemType::Deduction;
            $isLegacyOverride = str_starts_with($item->description, self::OVERRIDE_PREFIX);
            $original = (string) $item->amount;
            $amount = $review->amount('item:'.$item->id, $item->description, $original,
                'Recorded quantity × rate, or the assessed amount on the billing cycle.', canOverride: ! $isLegacyOverride, deduction: $deduction);
            if ($amount === null) {
                continue;
            }
            if ($this->math->compare($amount, $original) !== 0) {
                $item->quantity = self::WHOLE_CHARGE;
                $item->unit_rate = $amount;
                $item->amount = $amount;
            }
            $selected->push($item);
        }

        $selectedAdjustments = new Collection;
        foreach ($adjustments as $adjustment) {
            $item = $this->adjustmentItem($cycle, $adjustment);
            $amount = $review->amount('adjustment:'.$adjustment->id, $item->description, (string) $item->amount,
                'Authorized agreement adjustment. Excluding it leaves it available for a later bill.',
                canOverride: false, deduction: $item->item_type === BillingCycleItemType::Deduction);
            if ($amount !== null && $this->math->isPositive($amount)) {
                $selectedAdjustments->push($adjustment);
                $selected->push($item->setRelation('vehicle', null)->setRelation('driver', null));
            }
        }

        $selectedRecoveries = new Collection;
        foreach ($recoveries ?? [] as $recovery) {
            $expense = $recovery->expense;
            $label = self::RECOVERY_PREFIX.$expense->expense_number.'] · '.$expense->expense_type->label().' · '.$expense->expense_date->toDateString();
            $amount = $review->amount('recovery:'.$recovery->id, $label, (string) $recovery->net_amount,
                'Confirmed customer expense recovery. Excluding it leaves it available for separate billing.', canOverride: false);
            if ($amount === null) {
                continue;
            }
            $item = new BillingCycleItem;
            $item->tenant_id = $cycle->tenant_id;
            $item->billing_cycle_id = $cycle->id;
            $item->item_type = BillingCycleItemType::Addition;
            $item->category = match ($expense->expense_type) {
                RentalExpenseType::Fuel => BillingCycleItemCategory::FuelCharge,
                RentalExpenseType::Toll => BillingCycleItemCategory::TollCharge,
                default => BillingCycleItemCategory::Other,
            };
            $item->description = $label;
            $item->quantity = self::WHOLE_CHARGE;
            $item->unit_rate = $amount;
            $item->amount = $amount;
            $selected->push($item->setRelation('vehicle', null)->setRelation('driver', null));
            $selectedRecoveries->push($recovery);
        }

        $review->assertCurrent();
        $cycle->setRelation('items', $selected);
        $this->recalculateCycleTotals($cycle, $selected);

        return [$review, $selectedAdjustments, $overtime, $selectedRecoveries];
    }

    private function hasLegacyOverride(Collection $items, string $label): bool
    {
        return $items->contains(fn (BillingCycleItem $item): bool => str_starts_with($item->description, self::OVERRIDE_PREFIX.$label.']'));
    }

    private function persistReviewedItems(BillingCycle $cycle): void
    {
        $keptIds = $cycle->items->modelKeys();
        foreach ($cycle->items()->whereNotIn('id', array_filter($keptIds))->get() as $item) {
            $item->setRelation('billingCycle', $cycle)->delete();
        }
        foreach ($cycle->items as $item) {
            if ($item->isDirty()) {
                $item->setRelation('billingCycle', $cycle)->save();
            }
        }
    }

    private function cycleOvertimeCharges(BillingCycle $cycle, array $terms): array
    {
        $charges = [];
        foreach (['normal' => 'Normal', 'double' => 'Double', 'triple' => 'Triple'] as $tier => $label) {
            $minutes = (int) $cycle->charts->sum($tier.'_ot_minutes');
            $rate = (string) ($terms[$tier.'_ot_rate'] ?? '0.000000');
            $amount = OvertimeCalculator::price($this->math, $minutes, $rate);
            $charges['overtime:'.$tier] = [
                ...$this->usagePricing->overtime($minutes, $rate, $amount),
                'label' => 'Driver Overtime · '.$label,
                'amount' => $amount,
            ];
        }
        if ($this->math->compare($this->math->sum(array_column($charges, 'amount')), (string) $cycle->overtime_amount) !== 0) {
            return ['overtime:assessed' => [
                'label' => 'Driver Overtime',
                'amount' => (string) $cycle->overtime_amount,
                'formula' => 'Overtime amount already assessed on this billing cycle.',
            ]];
        }

        return $charges;
    }

    private function customerRecoveries(AgreementContext $context, BillingCycle $cycle, string $invoiceDate, bool $lock = false): Collection
    {
        if ($cycle->customer_agreement_id === null || ! $this->access->can($context->actorId, $context->tenantId, RentalAuthorization::EXPENSE_MANAGE)) {
            return new Collection;
        }
        $cutoff = min($cycle->period_until->toDateString(), $invoiceDate);

        return RentalExpenseAllocation::query()
            ->where('tenant_id', $cycle->tenant_id)
            ->where('organization_unit_id', $cycle->organization_unit_id)
            ->where('target_customer_agreement_id', $cycle->customer_agreement_id)
            ->where('allocation_type', RentalExpenseAllocationType::CustomerRecovery)
            ->where('status', RentalExpenseAllocationStatus::Confirmed)
            ->whereNull('invoice_id')
            ->where('net_amount', '>', '0')
            ->where('markup_amount', '0')
            ->where('withholding_amount', '0')
            ->whereHas('expense', fn (Builder $query) => $query
                ->where('organization_unit_id', $cycle->organization_unit_id)
                ->where('status', RentalExpenseStatus::Allocated)
                ->where('currency_id', $cycle->currency_id)
                ->where('expense_date', '<=', $cutoff))
            ->with('expense')
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get();
    }

    private function openAgreementAdjustments(BillingCycle $cycle): Builder
    {
        return AgreementAdjustment::query()
            ->where('tenant_id', $cycle->tenant_id)
            ->where('organization_unit_id', $cycle->organization_unit_id)
            ->where($cycle->customer_agreement_id !== null ? 'customer_agreement_id' : 'owner_agreement_id', $cycle->customer_agreement_id ?? $cycle->owner_agreement_id)
            ->where('status', AgreementAdjustmentStatus::Authorized->value)
            ->whereNull('invoice_id')
            ->orderBy('id');
    }

    /** @return Collection<int, AgreementAdjustment> */
    private function syncAgreementAdjustmentsToCycle(BillingCycle $cycle, bool $lock = false): Collection
    {
        $openAdjustments = $this->openAgreementAdjustments($cycle)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        $cycle->items()->where('description', 'like', 'Adjustment [ADJ-%')->delete();
        foreach ($openAdjustments as $adjustment) {
            $this->adjustmentItem($cycle, $adjustment)->save();
        }
        $this->recalculateCycleTotals($cycle);

        return $openAdjustments;
    }

    private function adjustmentItem(BillingCycle $cycle, AgreementAdjustment $adjustment): BillingCycleItem
    {
        $itemType = $adjustment->adjustment_type === AgreementAdjustmentType::DebitNote
            ? BillingCycleItemType::Addition
            : BillingCycleItemType::Deduction;
        $category = match ($adjustment->category) {
            AgreementAdjustmentCategory::CommercialRebate => BillingCycleItemCategory::GoodwillDiscount,
            AgreementAdjustmentCategory::DowntimeCompensation => BillingCycleItemCategory::DowntimeRebate,
            AgreementAdjustmentCategory::DamageChargeback => BillingCycleItemCategory::DamageRecharge,
            default => $itemType === BillingCycleItemType::Addition ? BillingCycleItemCategory::Other : BillingCycleItemCategory::Deduction,
        };

        $item = new BillingCycleItem;
        $item->tenant_id = $cycle->tenant_id;
        $item->billing_cycle_id = $cycle->id;
        $item->item_type = $itemType;
        $item->category = $category;
        $item->description = Str::limit("Adjustment [{$adjustment->reference}] - {$adjustment->category->label()}: {$adjustment->reason}", 255);
        $item->quantity = self::WHOLE_CHARGE;
        $item->unit_rate = (string) $adjustment->amount;
        $item->amount = (string) $adjustment->amount;

        return $item;
    }

    private function recalculateCycleTotals(BillingCycle $cycle, ?iterable $items = null): void
    {
        $additions = '0.000000';
        $deductions = '0.000000';
        foreach ($items ?? $cycle->items()->get() as $item) {
            if ($item->item_type === BillingCycleItemType::Addition) {
                $additions = $this->math->add($additions, (string) $item->amount, 6);
            } else {
                $deductions = $this->math->add($deductions, (string) $item->amount, 6);
            }
        }

        $baseRent = (string) ($cycle->base_rent_amount ?? '0.000000');
        $excessKm = (string) ($cycle->excess_km_amount ?? '0.000000');
        $overtime = (string) ($cycle->overtime_amount ?? '0.000000');
        $nightOut = (string) ($cycle->night_out_amount ?? '0.000000');
        $tolls = (string) ($cycle->tolls_amount ?? '0.000000');

        $gross = $this->math->add($baseRent, $excessKm, 6);
        $gross = $this->math->add($gross, $overtime, 6);
        $gross = $this->math->add($gross, $nightOut, 6);
        $gross = $this->math->add($gross, $tolls, 6);
        $gross = $this->math->add($gross, $additions, 6);

        $net = $this->math->sub($gross, $deductions, 6);

        $cycle->additions_amount = $additions;
        $cycle->deductions_amount = $deductions;
        $cycle->net_subtotal = $net;
    }

    /** @return array{0: string, 1: ?string} */
    private function resolveInvoiceAndDueDate(AgreementContext $context, array $input): array
    {
        $invoiceDate = (string) ($input['invoice_date'] ?? $this->calendar->today($context)->toDateString());
        $dueDate = ! empty($input['due_date']) ? (string) $input['due_date'] : null;
        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw ValidationException::withMessages([
                'due_date' => ['The due date cannot be earlier than the invoice date.'],
            ]);
        }

        return [$invoiceDate, $dueDate];
    }

    private function finalizationMode(BillingCycle $cycle, array $input): BillingFinalizationMode
    {
        return match ($input['finalization_mode'] ?? $cycle->finalization_mode->value) {
            'consolidated', BillingFinalizationMode::ConsolidatedRevision->value => BillingFinalizationMode::ConsolidatedRevision,
            default => BillingFinalizationMode::SupplementaryInvoice,
        };
    }

    private function prepareFinalDocument(
        AgreementKind $kind,
        AgreementContext $context,
        Agreement $agreement,
        BillingCycle $cycle,
        array $input,
        RentalLineReview $review,
        array $overtime,
        Collection $adjustments,
        Collection $recoveries,
    ): ?CreateInvoiceData {
        if ($cycle->billing_mode === BillingCycleMode::WithRunningChart && $cycle->charts->isEmpty()) {
            throw ValidationException::withMessages(['chart_ids' => ['Attach at least one finalized running chart before finalizing a chart-based billing cycle.']]);
        }
        $coverageEnd = $this->calendar->coverageEnd($agreement, $context);
        if ($cycle->period_from->toDateString() < $agreement->starts_on->toDateString()
            || ($coverageEnd !== null && $cycle->period_until->toDateString() > $coverageEnd)) {
            throw ValidationException::withMessages(['period' => ['The billing cycle must be fully covered by the current agreement dates.']]);
        }
        if ($this->math->isPositive((string) $cycle->tolls_amount)) {
            throw ValidationException::withMessages(['line_choices' => ['Exclude the previously pooled tolls and record any authorized recovery against the appropriate agreement.']]);
        }

        $mode = $this->finalizationMode($cycle, $input);
        $consolidated = $mode === BillingFinalizationMode::ConsolidatedRevision;
        if ($consolidated && $cycle->customer_base_charge_id !== null && $cycle->initial_invoice_id !== null) {
            throw ValidationException::withMessages(['finalization_mode' => ['Use supplementary finalization for this cycle to retain its existing base rent invoice.']]);
        }
        $initial = $cycle->initialInvoice;
        $amount = $this->math->sub((string) $cycle->net_subtotal, $consolidated || $initial === null ? '0' : (string) $cycle->base_rent_amount);
        $isCredit = $this->math->isNegative($amount);
        if ($consolidated && $isCredit) {
            throw ValidationException::withMessages(['finalization_mode' => ['The selected deductions exceed the charges. Use supplementary finalization to issue a credit note.']]);
        }
        if ($this->math->isZero($amount)) {
            $hasDeductions = $this->math->isPositive((string) $cycle->deductions_amount);
            if ($hasDeductions && $initial !== null && ! $consolidated) {
                throw ValidationException::withMessages(['finalization_mode' => ['The new charges and deductions cancel each other out. Use a consolidated invoice to record both.']]);
            }
            if (! $hasDeductions) {
                if ($consolidated || ($initial === null && ($input['line_choices'] ?? []) !== []) || $adjustments->isNotEmpty()) {
                    throw ValidationException::withMessages(['line_choices' => ['Include at least one billable amount to issue a document.']]);
                }

                return null;
            }
        }

        [$invoiceDate] = $this->resolveInvoiceAndDueDate($context, $input);
        if ($initial !== null && ($kind === AgreementKind::Customer || $consolidated) && $invoiceDate < $initial->invoice_date->toDateString()) {
            throw ValidationException::withMessages(['invoice_date' => ['The new document date cannot precede the provisional invoice date.']]);
        }
        if ($initial !== null && $kind === AgreementKind::Customer && $isCredit
            && ! in_array($initial->status->value, $this->invoiceStatusService->settlementStatuses(), true)) {
            throw ValidationException::withMessages(['finalization_mode' => ['Post the provisional invoice before issuing a supplementary credit, or use a consolidated invoice.']]);
        }

        $sourceType = match (true) {
            $isCredit => 'vehicle_rental_billing_cycle_credit_note',
            $consolidated => 'vehicle_rental_billing_cycle_consolidated',
            default => 'vehicle_rental_billing_cycle_supplementary',
        };
        $sourceId = (int) $cycle->id;
        $itemization = $this->buildFinalChargeLines($context, $agreement, $cycle, $sourceType, $sourceId, $review, $overtime, $consolidated);
        if ($isCredit) {
            $amount = $this->math->sub('0', $amount);
            $itemization = $this->buildCreditNoteLines($context, $cycle, $sourceType, $itemization, $review);
        } else {
            $itemization = array_replace($itemization, $this->applyDeductionsAsDiscounts(
                $itemization['lines'], $itemization['sourceLines'], $cycle->items->where('item_type', BillingCycleItemType::Deduction), $review,
            ));
        }
        $documentMode = match (true) {
            $isCredit => 'Supplementary credit',
            $consolidated && $initial !== null => 'Consolidated final revision',
            $consolidated => 'Consolidated rental invoice',
            $initial !== null => 'Supplementary charges',
            default => 'Rental invoice',
        };
        $itemization['referenceFields'][] = ['label' => 'Invoice Mode', 'value' => $documentMode];
        $notes = match (true) {
            $isCredit => 'Supplementary Rental Credit · '.$cycle->cycle_number,
            $consolidated => 'Consolidated Rental Invoice · '.$cycle->cycle_number,
            $initial !== null => 'Supplementary Rental Invoice · '.$cycle->cycle_number,
            default => 'Rental Invoice · '.$cycle->cycle_number,
        };

        return $this->prepareCycleDocument($kind, $context, $agreement, $cycle, $input, $sourceType, $amount, $itemization, $notes, $isCredit, $adjustments, $recoveries);
    }

    private function documentPreview(CreateInvoiceData $source): array
    {
        $calculation = $this->invoiceService->preview($source);
        $tax = $source->taxCalculation;
        $ordinaryTax = $this->math->sub($tax->taxAmount, $tax->withholdingAmount);
        $includedTax = $this->math->sum(collect($tax->lineResults)
            ->flatMap(fn ($line): array => $line->taxes)
            ->filter(fn (TaxAmountData $amount): bool => ! $amount->isWithholding
                && $amount->calculationMethod === InvoiceTaxMetadata::CALCULATION_METHOD_INCLUSIVE)
            ->pluck('taxAmount'));

        return [
            'kind' => $source->invoiceType->value,
            'invoice_date' => $source->invoiceDate,
            'due_date' => $source->dueDate,
            'period_from' => $source->supplyPeriodStart,
            'period_until' => $source->supplyPeriodEnd,
            'references' => $source->purchaserReferenceFields,
            'charges' => $this->math->sum(array_map(fn (InvoiceLineData $line): string => $this->math->mul($line->quantity, $line->unitPrice), $source->lines)),
            'line_allowances' => $this->math->sum(array_column($source->lines, 'discountAmount')),
            'included_tax' => $includedTax,
            'subtotal_before_tax' => $this->math->sub($this->math->add($tax->totalAmount, $tax->withholdingAmount), $ordinaryTax),
            'ordinary_tax' => $ordinaryTax,
            'withholding' => $tax->withholdingAmount,
            'grand_total' => $calculation->grandTotal,
            'lines' => array_map(fn (InvoiceLineData $line): array => [
                'line_number' => $line->lineNumber,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit' => $line->metadata['rental_unit'] ?? null,
                'unit_price' => $line->unitPrice,
                'formula' => $line->metadata['rental_formula'] ?? null,
                'original_amount' => $line->metadata['rental_original_amount'] ?? null,
                'override_reason' => $line->metadata['rental_override_reason'] ?? null,
                'discount_amount' => $line->discountAmount,
                'allowances' => $line->metadata['rental_line_deductions'] ?? [],
                'ordinary_tax' => $this->math->sub($line->taxAmount, $line->metadata[InvoiceTaxMetadata::WITHHOLDING_AMOUNT]),
                'line_total' => $line->lineTotal,
            ], $source->lines),
        ];
    }

    private function documentPreviewToken(BillingCycle $cycle, BillingFinalizationMode $mode, array $input, ?CreateInvoiceData $source): string
    {
        $initial = $cycle->initialInvoice;

        return hash('sha256', json_encode([
            $cycle->id,
            $cycle->row_version,
            $mode->value,
            $input['invoice_date'] ?? null,
            $input['due_date'] ?? null,
            $initial?->id,
            $initial?->row_version,
            $initial?->status->value,
            $initial?->balance_due,
            $initial?->paid_total,
            $initial?->credit_total,
            $source,
        ], JSON_THROW_ON_ERROR));
    }

    private function prepareCycleDocument(
        AgreementKind $kind,
        AgreementContext $context,
        Agreement $agreement,
        BillingCycle $cycle,
        array $input,
        string $sourceType,
        string $amount,
        array $itemization,
        string $notes,
        bool $isCredit,
        Collection $adjustments,
        ?Collection $recoveries = null,
        bool $includeCharts = true,
    ): CreateInvoiceData {
        $lines = $itemization['lines'];
        $extension = $this->math->sum(array_map(fn (InvoiceLineData $line): string => $this->math->sub(
            $this->math->add($this->math->mul($line->quantity, $line->unitPrice), $line->chargeAmount),
            $line->discountAmount,
        ), $lines));
        if ($lines === [] || $this->math->compare($extension, $amount) !== 0) {
            throw ValidationException::withMessages(['cycle' => ['The itemized lines do not reconcile to the reviewed billing amount. Review the source charges before issuing a document.']]);
        }

        $customer = $kind === AgreementKind::Customer;
        [$invoiceDate, $dueDate] = $this->resolveInvoiceAndDueDate($context, $input);
        $sources = [];
        if ($includeCharts) {
            foreach ($cycle->charts as $attachment) {
                $sources[] = new InvoiceSourceData(
                    tenantId: $context->tenantId,
                    organizationUnitId: $context->organizationUnitId,
                    sourceType: $customer ? RentalInvoiceQuery::CUSTOMER_CYCLE_CHART : RentalInvoiceQuery::OWNER_CYCLE_CHART,
                    sourceId: $attachment->running_chart_id,
                    sourceDocumentNumber: $attachment->runningChart?->reference,
                );
            }
        }
        foreach ($adjustments as $adjustment) {
            $sources[] = new InvoiceSourceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: RentalInvoiceQuery::ADJUSTMENT,
                sourceId: $adjustment->id,
                sourceDocumentNumber: $adjustment->reference,
                sourceSubtotal: (string) $adjustment->amount,
            );
        }

        foreach ($recoveries ?? [] as $recovery) {
            $sources[] = new InvoiceSourceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: RentalInvoiceQuery::CUSTOMER_RECOVERY,
                sourceId: $recovery->id,
                sourceDocumentNumber: $recovery->expense->expense_number,
                sourceDocumentDate: $recovery->expense->expense_date->toDateString(),
                sourceSubtotal: (string) $recovery->net_amount,
            );
        }

        $prepared = $this->invoiceFactory->prepare(new CreateInvoiceData(
            tenantId: $context->tenantId,
            organizationUnitId: $context->organizationUnitId,
            invoiceType: $isCredit ? InvoiceType::Credit : ($customer ? InvoiceType::Sales : InvoiceType::Purchase),
            direction: $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound,
            invoiceDate: $invoiceDate,
            dueDate: $dueDate,
            currencyId: $cycle->currency_id,
            exchangeRate: (string) $cycle->exchange_rate,
            partyType: $customer ? InvoicePartyType::Customer->value : InvoicePartyType::Supplier->value,
            partyId: $customer ? $agreement->customer_id : $agreement->supplier_id,
            createdBy: $context->actorId,
            notes: $notes,
            supplyPeriodStart: $cycle->period_from->toDateString(),
            supplyPeriodEnd: $cycle->period_until->toDateString(),
            lines: $lines,
            sourceLines: $itemization['sourceLines'],
            purchaserReferenceFields: $itemization['referenceFields'],
        ), $customer ? FinancePostingProfileCode::CustomerRentalInvoice : FinancePostingProfileCode::SupplierRentalInvoice,
            $customer ? FinanceAccountRoleCode::RentalRevenue : FinanceAccountRoleCode::RentalExpense);

        $allowances = $this->math->sum(array_column($lines, 'discountAmount'));
        $primarySource = new InvoiceSourceData(
            tenantId: $context->tenantId,
            organizationUnitId: $context->organizationUnitId,
            sourceType: $sourceType,
            sourceId: $cycle->id,
            sourceDocumentNumber: $agreement->reference,
            sourceDocumentDate: $invoiceDate,
            sourceSubtotal: $this->math->add($amount, $allowances),
            sourceAdjustmentTotal: $this->math->add($allowances, $prepared->taxCalculation->withholdingAmount),
            sourceGrandTotal: $prepared->taxCalculation->totalAmount,
        );

        return new CreateInvoiceData(...array_replace(get_object_vars($prepared), ['sources' => [$primarySource, ...$sources]]));
    }

    private function voidInitialInvoiceAndReallocate(
        AgreementContext $context,
        $agreement,
        BillingCycle $cycle,
        Invoice $finalInvoice
    ): void {
        $initialInvoice = Invoice::query()
            ->forTenant($context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->with('balance')
            ->lockForUpdate()
            ->findOrFail($cycle->initial_invoice_id);
        $correctionDate = $finalInvoice->invoice_date->toDateString();
        if ($correctionDate < $initialInvoice->invoice_date->toDateString()) {
            throw ValidationException::withMessages(['invoice_date' => ['The revision date cannot precede the provisional invoice date.']]);
        }

        $initialAllocations = PaymentAllocation::query()
            ->forTenant($context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('invoice_id', $initialInvoice->id)
            ->where('status', AllocationStatus::Active)
            ->orderBy('payment_id')
            ->orderBy('id')
            ->get();
        $unposted = in_array($initialInvoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);
        if (! $unposted) {
            if (! in_array($initialInvoice->status->value, $this->invoiceStatusService->settlementStatuses(), true)
                || ! $this->math->isZero((string) $initialInvoice->credit_total)
                || $this->math->compare($this->math->sum($initialAllocations->pluck('allocated_amount')), (string) $initialInvoice->paid_total) !== 0) {
                throw ValidationException::withMessages(['cycle' => ['The provisional invoice has credits or settlements outside this revision. Reconcile them before consolidating.']]);
            }
            if ($initialAllocations->isNotEmpty() && ! $this->access->can($context->actorId, $context->tenantId, PaymentPermission::PAYMENTS_ALLOCATE)) {
                throw new AuthorizationException('Transferring payments to a consolidated invoice requires payment allocation permission.');
            }
            $finalInvoice = $this->postBillingInvoice($context, $finalInvoice, 'Consolidated rental invoice');
        }

        $finalInvoice->refresh();
        $finalInvoice->load('balance');
        $remainingToAllocate = (string) ($finalInvoice->balance?->remaining_amount ?? $finalInvoice->balance_due);
        $transferredPaymentTotal = '0.000000';

        foreach ($initialAllocations as $alloc) {
            $payment = Payment::query()->forTenant($context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)->lockForUpdate()->findOrFail($alloc->payment_id);
            $reversalDate = $correctionDate;
            if ($alloc->allocation_date && $reversalDate < $alloc->allocation_date->toDateString()) {
                $reversalDate = $alloc->allocation_date->toDateString();
            }

            // 1. Reverse the allocation from initial invoice back to payment
            $payment = $this->allocationReversalService->reverse(
                $payment,
                $alloc->id,
                (int) $payment->row_version,
                (int) $alloc->row_version,
                $reversalDate,
                'Payment transferred from provisional invoice '.$initialInvoice->invoice_number.' to consolidated revision '.$finalInvoice->invoice_number,
                $context->actorId,
            );

            $reallocationDate = $reversalDate;
            if ($payment->payment_date && $reallocationDate < $payment->payment_date->toDateString()) {
                $reallocationDate = $payment->payment_date->toDateString();
            }

            // 2. Bound allocation by available balance on final invoice
            if ($this->math->compare($remainingToAllocate, '0.000000') > 0) {
                $amountToApply = $this->math->compare((string) $alloc->allocated_amount, $remainingToAllocate) > 0
                    ? $remainingToAllocate
                    : (string) $alloc->allocated_amount;

                $this->allocationService->allocate(
                    $payment,
                    [
                        new PaymentAllocationData(
                            invoiceId: $finalInvoice->id,
                            allocatedAmount: $amountToApply,
                            allocationDate: $reallocationDate,
                            metadata: [
                                'transferred_from_invoice_id' => $initialInvoice->id,
                                'cycle_number' => $cycle->cycle_number,
                            ],
                        ),
                    ],
                    (int) $payment->row_version,
                    $context->actorId,
                );

                $transferredPaymentTotal = $this->math->add($transferredPaymentTotal, $amountToApply, 6);
                $remainingToAllocate = $this->math->sub($remainingToAllocate, $amountToApply, 6);
            }
        }

        $cycle->total_paid_amount = $transferredPaymentTotal;

        if ($unposted) {
            $this->invoiceStatusService->transition(
                $initialInvoice,
                InvoiceStatus::Void,
                $context->actorId,
                'Provisional invoice superseded by consolidated revision invoice '.$finalInvoice->invoice_number,
            );

            return;
        }

        $initialInvoice->refresh();
        $remaining = (string) $initialInvoice->balance_due;
        if ($this->math->isPositive($remaining)) {
            $kind = $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner;
            $creditBase = $this->math->add($this->math->sub((string) $initialInvoice->subtotal, (string) $initialInvoice->discount_total), (string) $initialInvoice->charge_total);
            $creditNote = $this->issueProvisionalCredit($kind, $context, $agreement, $cycle, $initialInvoice, $finalInvoice, $creditBase, $correctionDate);
            if ($this->math->compare((string) $creditNote->grand_total, $remaining) !== 0
                || $this->math->compare((string) $creditNote->tax_total, (string) $initialInvoice->tax_total) !== 0
                || $this->math->compare((string) $creditNote->exchange_rate, (string) $initialInvoice->exchange_rate) !== 0) {
                throw ValidationException::withMessages(['cycle' => ['The credit differs from the provisional invoice tax, exchange rate, or remaining balance. Use the governed invoice correction workflow.']]);
            }
            $creditNote = $this->postBillingInvoice($context, $creditNote, 'Consolidated rental credit');
            $this->balanceUpdater->allocateCredit($initialInvoice, 'invoice', $creditNote->id, $remaining);
        }
    }

    private function issueProvisionalCredit(
        AgreementKind $kind,
        AgreementContext $context,
        Agreement $agreement,
        BillingCycle $cycle,
        Invoice $initial,
        Invoice $replacement,
        string $amount,
        string $date,
    ): Invoice {
        $sourceType = 'vehicle_rental_billing_cycle_credit_note';
        $lines = [];
        $sourceLines = [];
        foreach ($initial->lines()->orderBy('line_number')->get() as $line) {
            $number = count($lines) + 1;
            $sourceLineId = ($cycle->id * 1000) + $number;
            $lines[] = new InvoiceLineData(
                lineNumber: $number,
                description: $line->description,
                quantity: (string) $line->quantity,
                unitPrice: (string) $line->unit_price,
                lineType: $line->line_type,
                itemId: $line->item_id,
                uomId: $line->uom_id,
                discountAmount: (string) $line->discount_amount,
                chargeAmount: (string) $line->charge_amount,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                metadata: $line->metadata,
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $cycle->id,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                sourceQuantity: (string) $line->quantity,
                invoicedQuantity: (string) $line->quantity,
                sourceUnitPrice: (string) $line->unit_price,
                sourceLineTotal: $this->math->mul($line->quantity, $line->unit_price),
                invoicedLineTotal: $this->math->sub($this->math->add($this->math->mul($line->quantity, $line->unit_price), $line->charge_amount), $line->discount_amount),
            );
        }
        $notes = 'Credit note for provisional invoice '.$initial->invoice_number.' superseded by '.$replacement->invoice_number;
        $itemization = [
            'lines' => $lines,
            'sourceLines' => $sourceLines,
            'referenceFields' => [
                ['label' => 'Agreement Reference', 'value' => $agreement->reference],
                ['label' => 'Cycle Number', 'value' => $cycle->cycle_number],
                ['label' => 'Provisional document', 'value' => $initial->invoice_number],
                ['label' => 'Replacement invoice', 'value' => $replacement->invoice_number],
                ['label' => 'Invoice Mode', 'value' => 'Provisional invoice reversal'],
                ['label' => 'Credit reason', 'value' => 'Provisional invoice replaced by a consolidated rental invoice'],
            ],
        ];

        return $this->invoiceService->create($this->prepareCycleDocument($kind, $context, $agreement, $cycle,
            ['invoice_date' => $date], $sourceType, $amount, $itemization, $notes, true, new Collection, includeCharts: false));
    }

    private function postBillingInvoice(AgreementContext $context, Invoice $invoice, string $reason): Invoice
    {
        $this->authorization->assertInvoicePosting($context);
        $invoice = $this->invoiceStatusService->transition($invoice, InvoiceStatus::Approved, $context->actorId, $reason);

        return $this->invoiceStatusService->transition($invoice, InvoiceStatus::Posted, $context->actorId, $reason);
    }

    /**
     * @return array{
     *     lines: list<InvoiceLineData>,
     *     sourceLines: list<InvoiceSourceLineData>,
     *     referenceFields: list<array{label: string, value: string}>
     * }
     */
    private function buildStage1Lines(
        AgreementContext $context,
        Agreement $agreement,
        BillingCycle $cycle,
        string $amount,
        string $sourceType,
        int $sourceId,
        array $metadata = [],
    ): array {
        if (isset($agreement->terms['base_rate']) && ! isset($metadata['rental_original_amount'])) {
            $calculation = $this->baseRentPreview->calculate(
                $cycle->customer_agreement_id !== null ? AgreementKind::Customer : AgreementKind::Owner,
                $context, $agreement->id, [
                    'policy' => BaseRentPolicy::ActualCalendarDays->value,
                    'expected_version' => $agreement->row_version,
                    'from' => $cycle->period_from->toDateString(),
                    'until' => $cycle->period_until->toDateString(),
                ],
            );
            if ($this->math->compare($calculation['base_rent'], $amount) === 0) {
                $metadata['rental_formula'] = $this->baseRentPreview->describe($calculation);
            }
        }
        $cycleDays = max(1, $cycle->period_from->diffInDays($cycle->period_until) + 1);
        $foreignKey = $cycle->customer_agreement_id !== null ? 'customer_agreement_id' : 'owner_agreement_id';
        $agreementId = $cycle->customer_agreement_id ?? $cycle->owner_agreement_id;
        $timezone = $this->calendar->timezone($context);
        [$fromInstant, $untilInstant] = $this->chartWindow($context, $cycle);

        $uses = VehicleUse::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where($foreignKey, $agreementId)
            ->where('starts_at', '<', $untilInstant)
            ->where(function ($q) use ($fromInstant) {
                $q->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $fromInstant)
                    ->orWhere('returned_at', '>=', $fromInstant);
            })
            ->where('status', '!=', VehicleUseStatus::Cancelled->value)
            ->with(['vehicle.make', 'vehicle.model'])
            ->orderBy('starts_at')
            ->get();

        $custodyMap = [];
        $totalCustodyDays = 0;
        $useCount = $uses->count();
        foreach ($uses as $index => $use) {
            $handoverTime = $use->handed_over_at ?? $use->starts_at;
            $returnTime = $use->returned_at ?? $use->ends_at;

            $startStr = $handoverTime?->setTimezone($timezone)->toDateString() ?? $cycle->period_from->toDateString();
            $endStr = $returnTime?->setTimezone($timezone)->toDateString() ?? $cycle->period_until->toDateString();

            $uStartDay = CarbonImmutable::parse(max($startStr, $cycle->period_from->toDateString()))->startOfDay();
            $uEndDay = CarbonImmutable::parse(min($endStr, $cycle->period_until->toDateString()))->startOfDay();

            if ($uStartDay->greaterThan($uEndDay)) {
                $days = 0;
            } else {
                $hasNextConsecutive = false;
                if ($index < $useCount - 1) {
                    $nextUse = $uses[$index + 1];
                    $nextHandover = ($nextUse->handed_over_at ?? $nextUse->starts_at)?->setTimezone($timezone)->toDateString() ?? $cycle->period_from->toDateString();
                    $nextStartDay = CarbonImmutable::parse(max($nextHandover, $cycle->period_from->toDateString()))->startOfDay();
                    if (($nextStartDay->equalTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))
                        || ($nextUse->replaces_use_id === $use->id && $nextStartDay->lessThanOrEqualTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))) {
                        $hasNextConsecutive = true;
                    }
                }

                if ($hasNextConsecutive) {
                    $days = (int) min($cycleDays, $uStartDay->diffInDays($uEndDay));
                } else {
                    $days = (int) min($cycleDays, $uStartDay->diffInDays($uEndDay) + 1);
                }
            }

            if ($days > 0) {
                $custodyMap[$use->vehicle_id] = ($custodyMap[$use->vehicle_id] ?? 0) + $days;
                $totalCustodyDays += $days;
            }
        }

        $lines = [];
        $sourceLines = [];
        $vehicleNumbers = [];
        $periodLabel = $cycle->period_from?->format('Y-m-d').' To '.$cycle->period_until?->format('Y-m-d');

        if ($uses->isNotEmpty() && count($custodyMap) > 1 && $totalCustodyDays > 0) {
            $allocatedSoFar = '0.000000';
            $vehicles = $uses->filter(fn (VehicleUse $use): bool => isset($custodyMap[$use->vehicle_id]))->unique('vehicle_id')->values();
            $count = $vehicles->count();

            foreach ($vehicles as $index => $u) {
                $v = $u->vehicle;
                $vId = (int) $u->vehicle_id;
                $vDays = $custodyMap[$vId] ?? 0;
                $regNo = $v?->registration_number ?? $v?->vehicle_number ?? "Vehicle #{$vId}";
                $vehicleNumbers[] = $regNo;

                if ($index === $count - 1) {
                    $vAmount = $this->math->sub($amount, $allocatedSoFar, 6);
                } else {
                    $vAmount = $this->math->div($this->math->mul($amount, (string) $vDays, 6), (string) $totalCustodyDays, 6);
                    $allocatedSoFar = $this->math->add($allocatedSoFar, $vAmount, 6);
                }

                $lineNumber = $index + 1;
                $lineDesc = "Base Rental Fee · {$regNo} · {$vDays} Days ({$periodLabel})";
                $srcLineId = ($sourceId * 1000) + $lineNumber;

                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNumber,
                    description: $lineDesc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $vAmount,
                    lineType: InvoiceLineType::Charge,
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
                    metadata: [...$metadata, 'rental_category' => 'base', 'rental_formula' => "{$vDays} of {$totalCustodyDays} custody days"],
                );

                $sourceLines[] = new InvoiceSourceLineData(
                    tenantId: $context->tenantId,
                    organizationUnitId: $context->organizationUnitId,
                    sourceType: $sourceType,
                    sourceId: $sourceId,
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
                    sourceQuantity: self::WHOLE_CHARGE,
                    invoicedQuantity: self::WHOLE_CHARGE,
                    sourceUnitPrice: $vAmount,
                    sourceLineTotal: $vAmount,
                    invoicedLineTotal: $vAmount,
                );
            }
        } else {
            $regNo = null;
            if ($custodyMap !== []) {
                $v = $uses->firstWhere('vehicle_id', array_key_first($custodyMap))->vehicle;
                $regNo = $v?->registration_number ?? $v?->vehicle_number;
                if ($regNo) {
                    $vehicleNumbers[] = $regNo;
                }
            }
            $targetLabel = $regNo ?: $agreement->reference;
            $lineDesc = "Base Rental Fee · {$targetLabel} · ({$periodLabel})";
            $srcLineId = ($sourceId * 1000) + 1;
            $dailyRate = (string) ($agreement->terms['base_rate'] ?? '0');
            $measured = $agreement->basis === RentalBasis::Daily
                && $this->math->compare($this->math->mul($dailyRate, (int) $cycleDays), $amount) === 0;
            $quantity = $measured ? (string) (int) $cycleDays : self::WHOLE_CHARGE;
            $rate = $measured ? $dailyRate : $amount;

            $lines[] = new InvoiceLineData(
                lineNumber: 1,
                description: $lineDesc,
                quantity: $quantity,
                unitPrice: $rate,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: ['rental_category' => 'base', ...$metadata, 'rental_unit' => $measured ? 'days' : null],
            );

            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $rate,
                sourceLineTotal: $amount,
                invoicedLineTotal: $amount,
            );
        }

        $referenceFields = [
            ['label' => 'Agreement Reference', 'value' => (string) $agreement->reference],
            ['label' => 'Cycle Number', 'value' => (string) $cycle->cycle_number],
            ['label' => 'Billing Period', 'value' => $periodLabel],
        ];
        if (! empty($vehicleNumbers)) {
            $referenceFields[] = ['label' => 'Assigned Vehicle(s)', 'value' => implode(', ', array_unique($vehicleNumbers))];
        }

        return [
            'lines' => $lines,
            'sourceLines' => $sourceLines,
            'referenceFields' => $referenceFields,
        ];
    }

    /**
     * @return array{
     *     lines: list<InvoiceLineData>,
     *     sourceLines: list<InvoiceSourceLineData>,
     *     referenceFields: list<array{label: string, value: string}>
     * }
     */
    private function buildFinalChargeLines(
        AgreementContext $context,
        Agreement $agreement,
        BillingCycle $cycle,
        string $sourceType,
        int $sourceId,
        ?RentalLineReview $review = null,
        ?array $overtime = null,
        bool $consolidated = false,
    ): array {
        $cycle->loadMissing(['charts.vehicle', 'charts.runningChart', 'items.vehicle', 'items.driver']);
        $terms = $agreement?->terms ?? [];
        $periodLabel = $cycle->period_from?->format('Y-m-d').' To '.$cycle->period_until?->format('Y-m-d');

        $lines = [];
        $sourceLines = [];
        $vehicleNumbers = [];
        $lineNumber = 1;

        if (($consolidated || $cycle->initial_invoice_id === null) && $this->math->isPositive((string) $cycle->base_rent_amount)) {
            $stage1 = $this->buildStage1Lines($context, $agreement, $cycle, (string) $cycle->base_rent_amount, $sourceType, $sourceId, $review?->metadata('base_rent_amount') ?? []);
            $lines = $stage1['lines'];
            $sourceLines = $stage1['sourceLines'];
            $lineNumber = count($lines) + 1;
            $vehicleReference = collect($stage1['referenceFields'])->firstWhere('label', 'Assigned Vehicle(s)');
            $vehicleNumbers = $vehicleReference === null ? [] : explode(', ', $vehicleReference['value']);
        }

        // 2. Excess Kilometers
        if ($this->math->compare((string) $cycle->excess_km_amount, '0.000000') > 0) {
            $excessKmRate = (string) ($terms['excess_km_rate'] ?? '0.000000');
            $freeKm = (string) ($terms['included_km'] ?? $terms['free_km_allowance'] ?? '0.000000');
            $totalKm = '0.000000';
            foreach ($cycle->charts as $c) {
                $totalKm = $this->math->add($totalKm, (string) ($c->commercial_km ?? '0.000000'), 6);
            }
            $excessKm = $this->math->compare($totalKm, $freeKm) > 0 ? $this->math->sub($totalKm, $freeKm, 6) : '0.000000';
            $srcLineId = ($sourceId * 1000) + $lineNumber;
            $amount = (string) $cycle->excess_km_amount;
            $usesAgreedRate = $this->math->compare($this->math->mul($excessKm, $excessKmRate), $amount) === 0;
            $quantity = $usesAgreedRate ? $excessKm : self::WHOLE_CHARGE;
            $rate = $usesAgreedRate ? $excessKmRate : $amount;

            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: 'Excess Mileage Charge',
                quantity: $quantity,
                unitPrice: $rate,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: [
                    'rental_formula' => "{$totalKm} recorded km − {$freeKm} included km",
                    ...($review?->metadata('excess_km_amount') ?? []),
                    'rental_category' => 'mileage',
                    'rental_unit' => $usesAgreedRate ? 'km' : null,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $rate,
                sourceLineTotal: $amount,
                invoicedLineTotal: $amount,
            );
            $lineNumber++;
        }

        // 3. Overtime Charges (Normal, Double, Triple)
        foreach ($overtime ?? $this->cycleOvertimeCharges($cycle, $terms) as $key => $charge) {
            $amount = $charge['amount'];
            if (! $this->math->isPositive($amount)) {
                continue;
            }

            $srcLineId = ($sourceId * 1000) + $lineNumber;
            $measuredQuantity = $charge['quantity'] ?? '0';
            $rate = $charge['rate'] ?? '0';
            $usesAgreedRate = $this->math->compare($this->math->mul($measuredQuantity, $rate), $amount) === 0;
            $quantity = $usesAgreedRate ? $measuredQuantity : self::WHOLE_CHARGE;
            $unitPrice = $usesAgreedRate ? $rate : $amount;
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: $charge['label'],
                quantity: $quantity,
                unitPrice: $unitPrice,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: [
                    ...($review?->metadata($key, $charge['formula']) ?? ['rental_formula' => $charge['formula']]),
                    'rental_category' => BillingCycleItemCategory::Overtime->value,
                    'rental_unit' => $usesAgreedRate ? $charge['unit'] : null,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $unitPrice,
                sourceLineTotal: $amount,
                invoicedLineTotal: $amount,
            );
            $lineNumber++;
        }

        // 4. Night-Out Allowance
        if ($this->math->compare((string) $cycle->night_out_amount, '0.000000') > 0) {
            $nightOuts = (int) $cycle->charts->sum('night_outs');
            $nightOutRate = (string) ($terms['night_out_rate'] ?? '0.000000');
            $srcLineId = ($sourceId * 1000) + $lineNumber;
            $amount = (string) $cycle->night_out_amount;
            $usesAgreedRate = $this->math->compare($this->math->mul($nightOuts, $nightOutRate), $amount) === 0;
            $quantity = $usesAgreedRate ? (string) $nightOuts : self::WHOLE_CHARGE;
            $rate = $usesAgreedRate ? $nightOutRate : $amount;

            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: 'Driver Night-Out Allowance',
                quantity: $quantity,
                unitPrice: $rate,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: [
                    'rental_formula' => "{$nightOuts} × {$nightOutRate}/night",
                    ...($review?->metadata('night_out_amount') ?? []),
                    'rental_category' => 'night',
                    'rental_unit' => $usesAgreedRate ? 'nights' : null,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $rate,
                sourceLineTotal: $amount,
                invoicedLineTotal: $amount,
            );
            $lineNumber++;
        }

        // 5. Tolls
        if ($this->math->compare((string) $cycle->tolls_amount, '0.000000') > 0) {
            $srcLineId = ($sourceId * 1000) + $lineNumber;
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: 'Tolls and Highway Charges',
                quantity: self::WHOLE_CHARGE,
                unitPrice: (string) $cycle->tolls_amount,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: $review?->metadata('tolls_amount'),
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: self::WHOLE_CHARGE,
                invoicedQuantity: self::WHOLE_CHARGE,
                sourceUnitPrice: (string) $cycle->tolls_amount,
                sourceLineTotal: (string) $cycle->tolls_amount,
                invoicedLineTotal: (string) $cycle->tolls_amount,
            );
            $lineNumber++;
        }

        // 6. Ad-hoc Additions
        foreach ($cycle->items->where('item_type', BillingCycleItemType::Addition) as $item) {
            $desc = Str::limit($this->cycleItemDescription($item), 255, '');
            $srcLineId = ($sourceId * 1000) + $lineNumber;

            [$quantity, $rate] = $this->cycleItemMeasurement($item);
            $metadata = $review?->metadata('item:'.$item->id) ?? [];
            // The printed quantity and rate already show the extension for ordinary manual items.
            unset($metadata['rental_formula']);
            $unit = ! isset($metadata['rental_original_amount']) ? $item->generatedUnit($agreement->basis) : null;
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: $desc,
                quantity: $quantity,
                unitPrice: $rate,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                metadata: [
                    ...$metadata,
                    'rental_category' => $item->category->value,
                    'rental_unit' => $unit,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $rate,
                sourceLineTotal: (string) $item->amount,
                invoicedLineTotal: (string) $item->amount,
            );
            $lineNumber++;
        }

        foreach ($cycle->charts as $c) {
            $vNum = $c->vehicle?->registration_number ?? $c->vehicle?->vehicle_number;
            if ($vNum) {
                $vehicleNumbers[] = $vNum;
            }
        }

        $referenceFields = [
            ['label' => 'Agreement Reference', 'value' => (string) $agreement->reference],
            ['label' => 'Cycle Number', 'value' => (string) $cycle->cycle_number],
            ['label' => 'Billing Period', 'value' => $periodLabel],
        ];
        if ($cycle->initialInvoice !== null) {
            $referenceFields[] = [
                'label' => match (true) {
                    $consolidated => 'Replaces provisional document',
                    $cycle->customer_base_charge_id !== null => 'Base rent invoice',
                    default => 'Provisional document',
                },
                'value' => $cycle->initialInvoice->invoice_number,
            ];
        }
        if (! empty($vehicleNumbers)) {
            $referenceFields[] = ['label' => 'Assigned Vehicle(s)', 'value' => implode(', ', array_unique($vehicleNumbers))];
        }
        $drivers = $cycle->charts->pluck('runningChart.driver_name_snapshot')
            ->concat($cycle->items->pluck('driver.display_name'))->filter()
            ->reject(fn (string $name): bool => $name === 'Assigned Driver')->unique();
        if ($drivers->isNotEmpty()) {
            $referenceFields[] = ['label' => 'Assigned Driver(s)', 'value' => $drivers->implode(', ')];
        }

        return [
            'lines' => $lines,
            'sourceLines' => $sourceLines,
            'referenceFields' => $referenceFields,
        ];
    }

    private function buildCreditNoteLines(
        AgreementContext $context,
        BillingCycle $cycle,
        string $sourceType,
        array $chargeItemization,
        RentalLineReview $review,
    ): array {
        $deductions = $cycle->items->where('item_type', BillingCycleItemType::Deduction);
        $lines = [];
        $sourceLines = [];
        foreach ($deductions as $item) {
            $number = count($lines) + 1;
            $sourceLineId = ($cycle->id * 1000) + $number;
            $description = $this->cycleItemDescription($item);
            [$quantity, $rate] = $this->cycleItemMeasurement($item);
            $lines[] = new InvoiceLineData(
                lineNumber: $number,
                description: Str::limit('Credit Adjustment: '.$description, 255, ''),
                quantity: $quantity,
                unitPrice: $rate,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                metadata: [
                    ...$review->metadata('item:'.$item->id),
                    'rental_category' => $item->category->value,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $cycle->id,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                sourceQuantity: $quantity,
                invoicedQuantity: $quantity,
                sourceUnitPrice: $rate,
                sourceLineTotal: (string) $item->amount,
                invoicedLineTotal: (string) $item->amount,
            );
        }

        // The credit offsets the positive charges from this review before tax is calculated.
        // Keep the measured charge descriptions on the credit so its net value is explainable.
        $offsets = [];
        foreach ($chargeItemization['lines'] as $line) {
            $extension = $this->math->mul($line->quantity, $line->unitPrice);
            if ($this->math->isPositive($extension)) {
                $quantity = trim($line->quantity.' '.($line->metadata['rental_unit'] ?? ''));
                $offsets[] = [
                    'label' => $line->description.' · '.$quantity.' × '.$line->unitPrice,
                    'remaining' => $extension,
                    'offset' => true,
                ];
            }
        }
        $applied = $this->allocateLineAllowances($lines, $sourceLines, $offsets);
        $referenceFields = $chargeItemization['referenceFields'];
        $referenceFields[] = ['label' => 'Credit reason', 'value' => 'Net allowance from the billing cycle'];

        return [...$applied, 'referenceFields' => $referenceFields];
    }

    private function cycleItemDescription(BillingCycleItem $item): string
    {
        $vehicle = $item->vehicle?->registration_number ?? $item->vehicle?->vehicle_number;
        $driver = $item->driver?->display_name;
        $attribution = array_filter([$vehicle ? 'Vehicle: '.$vehicle : null, $driver ? 'Driver: '.$driver : null]);

        return $item->description.($attribution === [] ? '' : ' ['.implode(', ', $attribution).']');
    }

    /** @return array{string, string} */
    private function cycleItemMeasurement(BillingCycleItem $item): array
    {
        $quantity = (string) $item->quantity;
        $rate = (string) $item->unit_rate;

        return $this->math->compare($this->math->mul($quantity, $rate), (string) $item->amount) === 0
            ? [$quantity, $rate]
            : [self::WHOLE_CHARGE, (string) $item->amount];
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     * @param  list<InvoiceSourceLineData>  $sourceLines
     * @param  iterable<BillingCycleItem>  $deductionItems
     * @return array{lines: list<InvoiceLineData>, sourceLines: list<InvoiceSourceLineData>}
     */
    private function applyDeductionsAsDiscounts(array $lines, array $sourceLines, iterable $deductionItems, ?RentalLineReview $review): array
    {
        $deductions = [];
        foreach ($deductionItems as $item) {
            if ($this->math->isPositive($item->amount)) {
                $deductions[] = [
                    'label' => $this->cycleItemDescription($item),
                    'remaining' => $item->amount,
                    'reason' => $review?->decisions['item:'.$item->id]['reason'] ?? null,
                ];
            }
        }

        return $this->allocateLineAllowances($lines, $sourceLines, $deductions);
    }

    private function allocateLineAllowances(array $lines, array $sourceLines, array $deductions): array
    {
        $remainingDeductions = $this->math->sum(array_column($deductions, 'remaining'));
        if ($this->math->isZero($remainingDeductions) || $lines === []) {
            return ['lines' => $lines, 'sourceLines' => $sourceLines];
        }

        $updatedLines = [];
        $updatedSourceLines = [];
        $deductionIndex = 0;

        foreach ($lines as $idx => $line) {
            $sourceLine = $sourceLines[$idx];
            $available = $this->math->sub($this->math->mul($line->quantity, $line->unitPrice), $line->discountAmount);

            if ($this->math->compare($remainingDeductions, '0.000000') > 0 && $this->math->compare($available, '0.000000') > 0) {
                $discountToApply = $this->math->compare($remainingDeductions, $available) >= 0 ? $available : $remainingDeductions;
                $newDiscount = $this->math->add($line->discountAmount, $discountToApply, 6);
                $remainingDeductions = $this->math->sub($remainingDeductions, $discountToApply, 6);

                $lineDeductions = [];
                $leftToAllocate = $discountToApply;
                while ($this->math->isPositive($leftToAllocate)) {
                    $deduction = $deductions[$deductionIndex];
                    $amount = $this->math->compare($deduction['remaining'], $leftToAllocate) > 0 ? $leftToAllocate : $deduction['remaining'];
                    $lineDeductions[] = [
                        'label' => $deduction['label'],
                        'amount' => $amount,
                        'reason' => $deduction['reason'] ?? null,
                        'offset' => $deduction['offset'] ?? false,
                    ];
                    $leftToAllocate = $this->math->sub($leftToAllocate, $amount);
                    $deductions[$deductionIndex]['remaining'] = $this->math->sub($deduction['remaining'], $amount);
                    if ($this->math->isZero($deductions[$deductionIndex]['remaining'])) {
                        $deductionIndex++;
                    }
                }

                $updatedLines[] = new InvoiceLineData(
                    lineNumber: $line->lineNumber,
                    description: $line->description,
                    quantity: $line->quantity,
                    unitPrice: $line->unitPrice,
                    lineType: $line->lineType,
                    itemId: $line->itemId,
                    uomId: $line->uomId,
                    discountAmount: $newDiscount,
                    taxAmount: $line->taxAmount,
                    chargeAmount: $line->chargeAmount,
                    lineTotal: null,
                    sourceLineType: $line->sourceLineType,
                    sourceLineId: $line->sourceLineId,
                    metadata: [...($line->metadata ?? []), 'rental_line_deductions' => $lineDeductions],
                );

                $updatedSourceLines[] = new InvoiceSourceLineData(
                    tenantId: $sourceLine->tenantId,
                    organizationUnitId: $sourceLine->organizationUnitId,
                    sourceType: $sourceLine->sourceType,
                    sourceId: $sourceLine->sourceId,
                    sourceLineType: $sourceLine->sourceLineType,
                    sourceLineId: $sourceLine->sourceLineId,
                    sourceQuantity: $sourceLine->sourceQuantity,
                    invoicedQuantity: $sourceLine->invoicedQuantity,
                    sourceUnitPrice: $sourceLine->sourceUnitPrice,
                    sourceLineTotal: $sourceLine->sourceLineTotal,
                    invoicedLineTotal: $this->math->sub($sourceLine->sourceLineTotal, $discountToApply, 6),
                    previouslyInvoicedQuantity: $sourceLine->previouslyInvoicedQuantity,
                );
            } else {
                $updatedLines[] = $line;
                $updatedSourceLines[] = $sourceLine;
            }
        }

        return ['lines' => $updatedLines, 'sourceLines' => $updatedSourceLines];
    }

    public function previewCustomerQuotation(AgreementContext $context, array $input): array
    {
        $this->authorization->assertBilling($context, AgreementKind::Customer);

        if (! empty($input['billing_cycle_id'])) {
            $cycleId = (int) $input['billing_cycle_id'];
            $cycle = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['customerAgreement.party', 'customerAgreement.vehicle', 'charts.runningChart', 'items'])
                ->whereNotNull('customer_agreement_id')
                ->findOrFail($cycleId);

            $finalStage = $this->previewFinalStage($context, $cycleId);
            $agreement = $cycle->customerAgreement;
            $terms = $agreement?->terms ?? [];
            $taxRate = (string) ($input['tax_rate'] ?? $terms['tax_rate'] ?? '0.000000');
            $taxAmount = '0.000000';
            if ($this->math->compare($taxRate, '0.000000') > 0) {
                $taxAmount = $this->math->div($this->math->mul((string) $cycle->net_subtotal, $taxRate, 6), '100.000000', 6);
            }
            $grandTotal = $this->math->add((string) $cycle->net_subtotal, $taxAmount, 6);

            $lineItems = [];
            $lineItems[] = [
                'line_type' => 'base_rent',
                'category' => 'base_rent',
                'description' => "Base Rental Rate ({$finalStage['period_from']} to {$finalStage['period_until']})",
                'quantity' => '1.000000',
                'unit_rate' => (string) $cycle->base_rent_amount,
                'amount' => (string) $cycle->base_rent_amount,
            ];
            if ($this->math->compare((string) $cycle->excess_km_amount, '0.000000') > 0) {
                $lineItems[] = [
                    'line_type' => 'usage',
                    'category' => 'excess_km',
                    'description' => 'Excess Mileage Charge',
                    'quantity' => '1.000000',
                    'unit_rate' => (string) $cycle->excess_km_amount,
                    'amount' => (string) $cycle->excess_km_amount,
                ];
            }
            if ($this->math->compare((string) $cycle->overtime_amount, '0.000000') > 0) {
                $lineItems[] = [
                    'line_type' => 'usage',
                    'category' => 'overtime',
                    'description' => 'Overtime (Multi-Tier OT)',
                    'quantity' => '1.000000',
                    'unit_rate' => (string) $cycle->overtime_amount,
                    'amount' => (string) $cycle->overtime_amount,
                ];
            }
            if ($this->math->compare((string) $cycle->night_out_amount, '0.000000') > 0) {
                $lineItems[] = [
                    'line_type' => 'usage',
                    'category' => 'night_out',
                    'description' => 'Driver Night Out Allowance',
                    'quantity' => '1.000000',
                    'unit_rate' => (string) $cycle->night_out_amount,
                    'amount' => (string) $cycle->night_out_amount,
                ];
            }
            if ($this->math->compare((string) $cycle->tolls_amount, '0.000000') > 0) {
                $lineItems[] = [
                    'line_type' => 'usage',
                    'category' => 'tolls',
                    'description' => 'Highway Toll Reimbursement',
                    'quantity' => '1.000000',
                    'unit_rate' => (string) $cycle->tolls_amount,
                    'amount' => (string) $cycle->tolls_amount,
                ];
            }
            foreach ($finalStage['line_items'] as $item) {
                $lineItems[] = [
                    'line_type' => $item['item_type'],
                    'category' => $item['category'],
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_rate' => $item['unit_rate'],
                    'amount' => $item['amount'],
                ];
            }

            $totalCustodyDays = 0;
            foreach ($finalStage['vehicle_attributions'] as $va) {
                $totalCustodyDays += (int) ($va['custody_days'] ?? 0);
            }
            if ($totalCustodyDays === 0) {
                $totalCustodyDays = max(1, $cycle->period_from->diffInDays($cycle->period_until) + 1);
            }

            $totalKm = '0.000000';
            $normalOtMins = 0;
            $doubleOtMins = 0;
            $tripleOtMins = 0;
            $nightOuts = 0;
            foreach ($finalStage['vehicle_attributions'] as $va) {
                $totalKm = $this->math->add($totalKm, (string) ($va['total_km'] ?? '0.000000'), 6);
                $normalOtMins += (int) ($va['normal_ot_minutes'] ?? 0);
                $doubleOtMins += (int) ($va['double_ot_minutes'] ?? 0);
                $tripleOtMins += (int) ($va['triple_ot_minutes'] ?? 0);
                $nightOuts += (int) ($va['night_outs'] ?? 0);
            }

            $normalOtHours = $this->math->div((string) $normalOtMins, '60', 6);
            $doubleOtHours = $this->math->div((string) $doubleOtMins, '60', 6);
            $tripleOtHours = $this->math->div((string) $tripleOtMins, '60', 6);

            return [
                'document_type' => 'customer_quotation',
                'is_preview' => true,
                'persisted' => false,
                'quotation_number' => 'QTN-CYCLE-'.$cycle->cycle_number,
                'agreement' => [
                    'id' => $agreement?->id,
                    'reference' => $agreement?->reference ?? 'Customer Agreement',
                    'customer_name' => $agreement?->party?->name ?? 'Customer',
                    'customer_id' => $agreement?->party_id,
                    'vehicle_id' => $agreement?->vehicle_id,
                    'vehicle_number' => $agreement?->vehicle?->registration_number ?? $agreement?->vehicle?->vehicle_number ?? 'Fleet Vehicle',
                    'starts_on' => $agreement?->starts_on?->toDateString(),
                    'ends_on' => $agreement?->ends_on?->toDateString(),
                    'driver_mode' => $agreement?->driver_mode?->value ?? $agreement?->driver_mode,
                ],
                'period_from' => $cycle->period_from?->toDateString(),
                'period_until' => $cycle->period_until?->toDateString(),
                'custody_days' => $totalCustodyDays,
                'rates' => [
                    'base_rate' => (string) ($terms['base_rate'] ?? '0.000000'),
                    'excess_km_rate' => (string) ($terms['excess_km_rate'] ?? '0.000000'),
                    'normal_ot_rate' => (string) ($terms['normal_ot_rate'] ?? '0.000000'),
                    'double_ot_rate' => (string) ($terms['double_ot_rate'] ?? '0.000000'),
                    'triple_ot_rate' => (string) ($terms['triple_ot_rate'] ?? '0.000000'),
                    'night_out_rate' => (string) ($terms['night_out_rate'] ?? '0.000000'),
                    'tax_rate' => $taxRate,
                ],
                'telematics_summary' => [
                    'charts_count' => $finalStage['charts_count'] ?? 0,
                    'total_km' => $totalKm,
                    'excess_km' => (string) $cycle->excess_km_amount,
                    'normal_ot_hours' => $normalOtHours,
                    'double_ot_hours' => $doubleOtHours,
                    'triple_ot_hours' => $tripleOtHours,
                    'night_outs' => $nightOuts,
                    'tolls_amount' => (string) $cycle->tolls_amount,
                ],
                'breakdown' => [
                    'base_rent_amount' => (string) $cycle->base_rent_amount,
                    'excess_km_amount' => (string) $cycle->excess_km_amount,
                    'normal_ot_amount' => (string) $cycle->overtime_amount,
                    'double_ot_amount' => '0.000000',
                    'triple_ot_amount' => '0.000000',
                    'overtime_amount' => (string) $cycle->overtime_amount,
                    'night_out_amount' => (string) $cycle->night_out_amount,
                    'tolls_amount' => (string) $cycle->tolls_amount,
                    'additions_amount' => (string) $cycle->additions_amount,
                    'deductions_amount' => (string) $cycle->deductions_amount,
                    'subtotal' => (string) $cycle->net_subtotal,
                    'tax_amount' => $taxAmount,
                    'grand_total' => $grandTotal,
                ],
                'line_items' => $lineItems,
                'vehicle_attributions' => $finalStage['vehicle_attributions'] ?? [],
                'driver_attributions' => $finalStage['driver_attributions'] ?? [],
            ];
        }

        $agreementId = (int) ($input['agreement_id'] ?? $input['customer_agreement_id'] ?? 0);
        if ($agreementId <= 0) {
            throw ValidationException::withMessages(['agreement_id' => ['Please select a customer agreement.']]);
        }

        $agreement = CustomerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['party', 'vehicle'])
            ->findOrFail($agreementId);

        $periodFrom = (string) ($input['period_from'] ?? $agreement->starts_on?->toDateString() ?? now()->toDateString());
        $periodUntil = (string) ($input['period_until'] ?? now()->toDateString());

        $from = CarbonImmutable::parse($periodFrom)->startOfDay();
        $until = CarbonImmutable::parse($periodUntil)->endOfDay();
        if ($until->lessThan($from)) {
            throw ValidationException::withMessages(['period_until' => ['Period until must be on or after period from.']]);
        }
        $periodDays = max(1, $from->diffInDays($until) + 1);

        $terms = $agreement->terms ?? [];
        $baseRate = (string) ($terms['base_rate'] ?? '0.000000');
        $normalOtRate = (string) ($terms['normal_ot_rate'] ?? $terms['ot_rate'] ?? '0.000000');
        $doubleOtRate = (string) ($terms['double_ot_rate'] ?? '0.000000');
        if ($this->math->compare($doubleOtRate, '0.000000') === 0 && $this->math->compare($normalOtRate, '0.000000') > 0) {
            $doubleOtRate = $this->math->mul($this->math->div($normalOtRate, '1.5', 6), '2.0', 6);
        }
        $tripleOtRate = (string) ($terms['triple_ot_rate'] ?? '0.000000');
        if ($this->math->compare($tripleOtRate, '0.000000') === 0 && $this->math->compare($normalOtRate, '0.000000') > 0) {
            $tripleOtRate = $this->math->mul($this->math->div($normalOtRate, '1.5', 6), '3.0', 6);
        }
        $nightOutRate = (string) ($terms['night_out_rate'] ?? '0.000000');
        $excessKmRate = (string) ($terms['excess_km_rate'] ?? '0.000000');
        $freeKmAllowance = (string) ($terms['included_km'] ?? $terms['free_km_allowance'] ?? '0.000000');
        $taxRate = (string) ($input['tax_rate'] ?? $terms['tax_rate'] ?? '0.000000');

        // Base rent calculation
        $baseRent = '0.000000';
        try {
            $preview = $this->baseRentPreview->calculate(
                AgreementKind::Customer,
                $context,
                $agreement->id,
                [
                    'policy' => BaseRentPolicy::ActualCalendarDays->value,
                    'expected_version' => (int) $agreement->row_version,
                    'from' => $periodFrom,
                    'until' => $periodUntil,
                ]
            );
            $baseRent = (string) ($preview['base_rent'] ?? $preview['total'] ?? $preview['amount'] ?? '0.000000');
        } catch (\Throwable) {
            if ($agreement->basis === RentalBasis::Daily) {
                $baseRent = $this->math->mul($baseRate, (string) $periodDays, 6);
            } else {
                $baseRent = $this->math->div($this->math->mul($baseRate, (string) $periodDays, 6), '30.000000', 6);
            }
        }

        // Custody calculation from VehicleUse
        $uses = VehicleUse::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('customer_agreement_id', $agreement->id)
            ->where('starts_at', '<=', $until)
            ->where(function ($q) use ($from) {
                $q->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $from)
                    ->orWhere('returned_at', '>=', $from);
            })
            ->where('status', '!=', VehicleUseStatus::Cancelled->value)
            ->with(['vehicle.make', 'vehicle.model'])
            ->orderBy('starts_at')
            ->get();

        $totalCustodyDays = 0;
        $custodyMap = [];
        $useCount = $uses->count();
        foreach ($uses as $index => $use) {
            $handoverTime = $use->handed_over_at ?? $use->starts_at;
            $returnTime = $use->returned_at ?? $use->ends_at;

            $startStr = $handoverTime?->toDateString() ?? $periodFrom;
            $endStr = $returnTime?->toDateString() ?? $periodUntil;

            $uStartDay = CarbonImmutable::parse(max($startStr, $periodFrom))->startOfDay();
            $uEndDay = CarbonImmutable::parse(min($endStr, $periodUntil))->startOfDay();

            if ($uStartDay->greaterThan($uEndDay)) {
                $days = 0;
            } else {
                $hasNextConsecutive = false;
                if ($index < $useCount - 1) {
                    $nextUse = $uses[$index + 1];
                    $nextHandover = ($nextUse->handed_over_at ?? $nextUse->starts_at)?->toDateString() ?? $periodFrom;
                    $nextStartDay = CarbonImmutable::parse(max($nextHandover, $periodFrom))->startOfDay();
                    if (($nextStartDay->equalTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))
                        || ($nextUse->replaces_use_id === $use->id && $nextStartDay->lessThanOrEqualTo($uEndDay) && $nextStartDay->greaterThan($uStartDay))) {
                        $hasNextConsecutive = true;
                    }
                }

                if ($hasNextConsecutive) {
                    $days = (int) min($periodDays, $uStartDay->diffInDays($uEndDay));
                } else {
                    $days = (int) min($periodDays, $uStartDay->diffInDays($uEndDay) + 1);
                }
            }

            if ($days > 0) {
                $custodyMap[$use->vehicle_id] = ($custodyMap[$use->vehicle_id] ?? 0) + $days;
                $totalCustodyDays += $days;
            }
        }

        if ($totalCustodyDays === 0) {
            $totalCustodyDays = $periodDays;
            if ($agreement->vehicle_id) {
                $custodyMap[$agreement->vehicle_id] = $periodDays;
            }
        }

        // Running charts
        $includeCharts = (bool) ($input['include_running_charts'] ?? true);
        $charts = collect();
        if ($includeCharts) {
            $chartQuery = RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereHas('vehicleUse', fn ($q) => $q->where('customer_agreement_id', $agreement->id))
                ->whereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value]);

            if (! empty($input['running_chart_ids'])) {
                $chartQuery->whereIn('id', (array) $input['running_chart_ids']);
            } else {
                $chartQuery->where('starts_at', '<=', $until)
                    ->where('ends_at', '>=', $from);
            }
            $charts = $chartQuery->with(['vehicleUse.vehicle'])->get();
        }

        $totalCommercialKm = '0.000000';
        $totalNormalOtMinutes = 0;
        $totalDoubleOtMinutes = 0;
        $totalTripleOtMinutes = 0;
        $totalNightOuts = 0;

        foreach ($charts as $chart) {
            $totalCommercialKm = $this->math->add($totalCommercialKm, (string) ($chart->commercial_km ?? '0.000000'), 6);
            $totalNormalOtMinutes += (int) ($chart->normal_ot_minutes ?? 0);
            $totalDoubleOtMinutes += (int) ($chart->double_ot_minutes ?? 0);
            $totalTripleOtMinutes += (int) ($chart->triple_ot_minutes ?? 0);
            $totalNightOuts += (int) ($chart->night_outs ?? 0);
        }

        // Tolls
        $chartIds = $charts->pluck('id')->all();
        // Excess KM
        $excessKm = '0.000000';
        if ($this->math->compare($totalCommercialKm, $freeKmAllowance) > 0) {
            $excessKm = $this->math->sub($totalCommercialKm, $freeKmAllowance, 6);
        }
        $excessKmAmount = $this->math->mul($excessKm, $excessKmRate, 6);

        // Multi-tier OT
        $normalOtHours = $this->math->div((string) $totalNormalOtMinutes, '60', 6);
        $normalOtAmount = OvertimeCalculator::price($this->math, $totalNormalOtMinutes, $normalOtRate);

        $doubleOtHours = $this->math->div((string) $totalDoubleOtMinutes, '60', 6);
        $doubleOtAmount = OvertimeCalculator::price($this->math, $totalDoubleOtMinutes, $doubleOtRate);

        $tripleOtHours = $this->math->div((string) $totalTripleOtMinutes, '60', 6);
        $tripleOtAmount = OvertimeCalculator::price($this->math, $totalTripleOtMinutes, $tripleOtRate);

        $overtimeAmount = $this->math->add($normalOtAmount, $doubleOtAmount, 6);
        $overtimeAmount = $this->math->add($overtimeAmount, $tripleOtAmount, 6);

        // Night out
        $nightOutAmount = $this->math->mul((string) $totalNightOuts, $nightOutRate, 6);

        // Additions & Deductions
        $additionsAmount = '0.000000';
        $deductionsAmount = '0.000000';
        $lineItems = [];

        $lineItems[] = [
            'line_type' => 'base_rent',
            'category' => 'base_rent',
            'description' => "Base Rental Rate ({$periodFrom} to {$periodUntil})",
            'quantity' => (string) $totalCustodyDays,
            'unit_rate' => $agreement->basis === RentalBasis::Daily ? $baseRate : $baseRent,
            'amount' => $baseRent,
        ];

        if ($this->math->compare($excessKmAmount, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'excess_km',
                'description' => "Excess Mileage ({$excessKm} km @ {$excessKmRate}/km)",
                'quantity' => $excessKm,
                'unit_rate' => $excessKmRate,
                'amount' => $excessKmAmount,
            ];
        }

        if ($this->math->compare($normalOtAmount, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'overtime_normal',
                'description' => "Normal Overtime 1.5x ({$normalOtHours} hrs @ {$normalOtRate}/hr)",
                'quantity' => $normalOtHours,
                'unit_rate' => $normalOtRate,
                'amount' => $normalOtAmount,
            ];
        }

        if ($this->math->compare($doubleOtAmount, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'overtime_double',
                'description' => "Double Overtime 2.0x ({$doubleOtHours} hrs @ {$doubleOtRate}/hr)",
                'quantity' => $doubleOtHours,
                'unit_rate' => $doubleOtRate,
                'amount' => $doubleOtAmount,
            ];
        }

        if ($this->math->compare($tripleOtAmount, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'overtime_triple',
                'description' => "Triple Overtime 3.0x ({$tripleOtHours} hrs @ {$tripleOtRate}/hr)",
                'quantity' => $tripleOtHours,
                'unit_rate' => $tripleOtRate,
                'amount' => $tripleOtAmount,
            ];
        }

        if ($this->math->compare($nightOutAmount, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'night_out',
                'description' => "Driver Night Out Allowance ({$totalNightOuts} nights @ {$nightOutRate})",
                'quantity' => (string) $totalNightOuts,
                'unit_rate' => $nightOutRate,
                'amount' => $nightOutAmount,
            ];
        }

        $totalTolls = (string) ($input['tolls_amount'] ?? '0.000000');
        if ($this->math->compare($totalTolls, '0.000000') > 0) {
            $lineItems[] = [
                'line_type' => 'usage',
                'category' => 'tolls',
                'description' => 'Highway Toll Reimbursement',
                'quantity' => '1.000000',
                'unit_rate' => $totalTolls,
                'amount' => $totalTolls,
            ];
        }

        if (! empty($input['additions']) && is_array($input['additions'])) {
            foreach ($input['additions'] as $add) {
                $amt = (string) ($add['amount'] ?? '0.000000');
                $additionsAmount = $this->math->add($additionsAmount, $amt, 6);
                $lineItems[] = [
                    'line_type' => 'addition',
                    'category' => (string) ($add['category'] ?? 'other'),
                    'description' => (string) ($add['description'] ?? 'Quotation Addition'),
                    'quantity' => (string) ($add['quantity'] ?? '1.000000'),
                    'unit_rate' => (string) ($add['unit_rate'] ?? $amt),
                    'amount' => $amt,
                ];
            }
        }

        if (! empty($input['deductions']) && is_array($input['deductions'])) {
            foreach ($input['deductions'] as $ded) {
                $amt = (string) ($ded['amount'] ?? '0.000000');
                $deductionsAmount = $this->math->add($deductionsAmount, $amt, 6);
                $lineItems[] = [
                    'line_type' => 'deduction',
                    'category' => (string) ($ded['category'] ?? 'discount'),
                    'description' => (string) ($ded['description'] ?? 'Quotation Discount / Deduction'),
                    'quantity' => (string) ($ded['quantity'] ?? '1.000000'),
                    'unit_rate' => (string) ($ded['unit_rate'] ?? $amt),
                    'amount' => $amt,
                ];
            }
        }

        // Agreement adjustments
        $adjustments = AgreementAdjustment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('customer_agreement_id', $agreement->id)
            ->where('status', AgreementAdjustmentStatus::Authorized->value)
            ->whereNull('invoice_id')
            ->get();

        foreach ($adjustments as $adj) {
            $adjAmt = (string) $adj->amount;
            if ($adj->adjustment_type === AgreementAdjustmentType::DebitNote) {
                $additionsAmount = $this->math->add($additionsAmount, $adjAmt, 6);
                $lineItems[] = [
                    'line_type' => 'addition',
                    'category' => 'adjustment',
                    'description' => "Adjustment Debit Note · {$adj->reference}: {$adj->reason}",
                    'quantity' => '1.000000',
                    'unit_rate' => $adjAmt,
                    'amount' => $adjAmt,
                ];
            } else {
                $deductionsAmount = $this->math->add($deductionsAmount, $adjAmt, 6);
                $lineItems[] = [
                    'line_type' => 'deduction',
                    'category' => 'discount',
                    'description' => "Adjustment Credit Note / Discount · {$adj->reference}: {$adj->reason}",
                    'quantity' => '1.000000',
                    'unit_rate' => $adjAmt,
                    'amount' => $adjAmt,
                ];
            }
        }

        $subtotal = $this->math->add($baseRent, $excessKmAmount, 6);
        $subtotal = $this->math->add($subtotal, $overtimeAmount, 6);
        $subtotal = $this->math->add($subtotal, $nightOutAmount, 6);
        $subtotal = $this->math->add($subtotal, $totalTolls, 6);
        $subtotal = $this->math->add($subtotal, $additionsAmount, 6);
        $subtotal = $this->math->compare($subtotal, $deductionsAmount) > 0
            ? $this->math->sub($subtotal, $deductionsAmount, 6)
            : '0.000000';

        $taxAmount = '0.000000';
        if ($this->math->compare($taxRate, '0.000000') > 0) {
            $taxAmount = $this->math->div($this->math->mul($subtotal, $taxRate, 6), '100.000000', 6);
        }
        $grandTotal = $this->math->add($subtotal, $taxAmount, 6);

        // Vehicle attributions
        $vehicleAttributions = [];
        $chartsByVehicle = $charts->groupBy(fn ($c) => $c->vehicleUse?->vehicle_id ?? $agreement->vehicle_id ?? 0);
        if ($chartsByVehicle->isNotEmpty()) {
            foreach ($chartsByVehicle as $vId => $vCharts) {
                $vVehicle = $vCharts->first()->vehicleUse?->vehicle ?? Vehicle::query()->forTenant($context->tenantId)->find($vId);
                $regNo = $vVehicle?->registration_number ?? $vVehicle?->vehicle_number ?? "Vehicle #{$vId}";
                $label = $vVehicle ? trim("{$regNo} · {$vVehicle->make} {$vVehicle->model}") : $regNo;
                $vCustody = $custodyMap[$vId] ?? $totalCustodyDays;

                $vKm = '0.000000';
                $vNormalOt = 0;
                $vDoubleOt = 0;
                $vTripleOt = 0;
                $vNight = 0;
                foreach ($vCharts as $vc) {
                    $vKm = $this->math->add($vKm, (string) ($vc->commercial_km ?? '0.000000'), 6);
                    $vNormalOt += (int) ($vc->normal_ot_minutes ?? 0);
                    $vDoubleOt += (int) ($vc->double_ot_minutes ?? 0);
                    $vTripleOt += (int) ($vc->triple_ot_minutes ?? 0);
                    $vNight += (int) ($vc->night_outs ?? 0);
                }

                $vNormHours = $this->math->div((string) $vNormalOt, '60', 6);
                $vNormAmt = OvertimeCalculator::price($this->math, $vNormalOt, $normalOtRate);
                $vDblHours = $this->math->div((string) $vDoubleOt, '60', 6);
                $vDblAmt = OvertimeCalculator::price($this->math, $vDoubleOt, $doubleOtRate);
                $vTrpHours = $this->math->div((string) $vTripleOt, '60', 6);
                $vTrpAmt = OvertimeCalculator::price($this->math, $vTripleOt, $tripleOtRate);
                $vOt = $this->math->add($vNormAmt, $vDblAmt, 6);
                $vOt = $this->math->add($vOt, $vTrpAmt, 6);
                $vNightAmt = $this->math->mul((string) $vNight, $nightOutRate, 6);

                $vBase = ($chartsByVehicle->count() > 1 && $totalCustodyDays > 0)
                    ? $this->math->div($this->math->mul($baseRent, (string) $vCustody, 6), (string) $totalCustodyDays, 6)
                    : $baseRent;

                $vSub = $this->math->add($vBase, $vOt, 6);
                $vSub = $this->math->add($vSub, $vNightAmt, 6);

                $vehicleAttributions[] = [
                    'vehicle_id' => (int) $vId,
                    'vehicle_number' => $regNo,
                    'vehicle_label' => $label,
                    'custody_days' => $vCustody,
                    'total_km' => $vKm,
                    'normal_ot_hours' => $vNormHours,
                    'double_ot_hours' => $vDblHours,
                    'triple_ot_hours' => $vTrpHours,
                    'night_outs' => $vNight,
                    'allocated_base_rent' => $vBase,
                    'allocated_ot_amount' => $vOt,
                    'allocated_night_out_amount' => $vNightAmt,
                    'subtotal' => $vSub,
                ];
            }
        } else {
            $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';
            $vehicleAttributions[] = [
                'vehicle_id' => $agreement->vehicle_id,
                'vehicle_number' => $vehicleNo,
                'vehicle_label' => $vehicleNo,
                'custody_days' => $totalCustodyDays,
                'total_km' => '0.000000',
                'normal_ot_hours' => '0.000000',
                'double_ot_hours' => '0.000000',
                'triple_ot_hours' => '0.000000',
                'night_outs' => 0,
                'allocated_base_rent' => $baseRent,
                'allocated_ot_amount' => '0.000000',
                'allocated_night_out_amount' => '0.000000',
                'subtotal' => $baseRent,
            ];
        }

        // Driver attributions
        $driverAttributions = [];
        $chartsByDriver = $charts->groupBy(fn ($c) => $c->driver_name_snapshot ?? 'Assigned Driver');
        foreach ($chartsByDriver as $dName => $dCharts) {
            $dKm = '0.000000';
            $dNorm = 0;
            $dDbl = 0;
            $dTrp = 0;
            $dNight = 0;
            $dEmpId = null;
            $dRef = '';
            foreach ($dCharts as $dc) {
                $dKm = $this->math->add($dKm, (string) ($dc->commercial_km ?? '0.000000'), 6);
                $dNorm += (int) ($dc->normal_ot_minutes ?? 0);
                $dDbl += (int) ($dc->double_ot_minutes ?? 0);
                $dTrp += (int) ($dc->triple_ot_minutes ?? 0);
                $dNight += (int) ($dc->night_outs ?? 0);
                if ($dc->driver_employee_id) {
                    $dEmpId = $dc->driver_employee_id;
                }
                if ($dc->driver_reference_snapshot) {
                    $dRef = $dc->driver_reference_snapshot;
                }
            }
            $dNormH = $this->math->div((string) $dNorm, '60', 6);
            $dNormAmt = OvertimeCalculator::price($this->math, $dNorm, $normalOtRate);
            $dDblH = $this->math->div((string) $dDbl, '60', 6);
            $dDblAmt = OvertimeCalculator::price($this->math, $dDbl, $doubleOtRate);
            $dTrpH = $this->math->div((string) $dTrp, '60', 6);
            $dTrpAmt = OvertimeCalculator::price($this->math, $dTrp, $tripleOtRate);
            $dOt = $this->math->add($dNormAmt, $dDblAmt, 6);
            $dOt = $this->math->add($dOt, $dTrpAmt, 6);
            $dNightAmt = $this->math->mul((string) $dNight, $nightOutRate, 6);
            $dEarnings = $this->math->add($dOt, $dNightAmt, 6);

            $driverAttributions[] = [
                'driver_employee_id' => $dEmpId,
                'driver_name' => (string) $dName,
                'driver_reference' => $dRef,
                'charts_count' => $dCharts->count(),
                'total_km' => $dKm,
                'normal_ot_hours' => $dNormH,
                'normal_ot_amount' => $dNormAmt,
                'double_ot_hours' => $dDblH,
                'double_ot_amount' => $dDblAmt,
                'triple_ot_hours' => $dTrpH,
                'triple_ot_amount' => $dTrpAmt,
                'night_outs' => $dNight,
                'night_out_amount' => $dNightAmt,
                'total_earnings' => $dEarnings,
            ];
        }

        return [
            'document_type' => 'customer_quotation',
            'is_preview' => true,
            'persisted' => false,
            'quotation_number' => 'QTN-'.CarbonImmutable::parse($periodFrom)->format('Ymd').'-'.Str::upper(Str::random(4)),
            'agreement' => [
                'id' => $agreement->id,
                'reference' => $agreement->reference,
                'customer_name' => $agreement->party?->name ?? 'Customer',
                'customer_id' => $agreement->party_id,
                'vehicle_id' => $agreement->vehicle_id,
                'vehicle_number' => $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle',
                'starts_on' => $agreement->starts_on?->toDateString(),
                'ends_on' => $agreement->ends_on?->toDateString(),
                'driver_mode' => $agreement->driver_mode?->value ?? $agreement->driver_mode,
            ],
            'period_from' => $periodFrom,
            'period_until' => $periodUntil,
            'custody_days' => $totalCustodyDays,
            'rates' => [
                'base_rate' => $baseRate,
                'excess_km_rate' => $excessKmRate,
                'normal_ot_rate' => $normalOtRate,
                'double_ot_rate' => $doubleOtRate,
                'triple_ot_rate' => $tripleOtRate,
                'night_out_rate' => $nightOutRate,
                'tax_rate' => $taxRate,
            ],
            'telematics_summary' => [
                'charts_count' => $charts->count(),
                'total_km' => $totalCommercialKm,
                'excess_km' => $excessKm,
                'normal_ot_hours' => $normalOtHours,
                'double_ot_hours' => $doubleOtHours,
                'triple_ot_hours' => $tripleOtHours,
                'night_outs' => $totalNightOuts,
                'tolls_amount' => $totalTolls,
            ],
            'breakdown' => [
                'base_rent_amount' => $baseRent,
                'excess_km_amount' => $excessKmAmount,
                'normal_ot_amount' => $normalOtAmount,
                'double_ot_amount' => $doubleOtAmount,
                'triple_ot_amount' => $tripleOtAmount,
                'overtime_amount' => $overtimeAmount,
                'night_out_amount' => $nightOutAmount,
                'tolls_amount' => $totalTolls,
                'additions_amount' => $additionsAmount,
                'deductions_amount' => $deductionsAmount,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
            ],
            'line_items' => $lineItems,
            'vehicle_attributions' => $vehicleAttributions,
            'driver_attributions' => $driverAttributions,
        ];
    }

    /** @return array{string, string} */
    private function chartWindow(AgreementContext $context, BillingCycle $cycle): array
    {
        $timezone = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($cycle->period_from->toDateString(), $timezone);
        $end = CarbonImmutable::parse($cycle->period_until->toDateString(), $timezone)->addDay();

        return [
            $start->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT),
            $end->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT),
        ];
    }

    private function financialReviewToken(BillingCycle $cycle, Collection $items, ?RentalLineReview $review = null): string
    {
        $details = $items->map(fn (BillingCycleItem $item): string => json_encode([
            $item->item_type->value,
            $item->category->value,
            $item->description,
            $item->quantity,
            $item->unit_rate,
            $item->amount,
        ], JSON_THROW_ON_ERROR))->sort()->values()->all();

        return hash('sha256', json_encode([
            $cycle->id,
            $cycle->row_version,
            $cycle->net_subtotal,
            $details,
            $review?->lines,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertCycleVersion(BillingCycle $cycle, int $expectedVersion): void
    {
        if ((int) $cycle->row_version !== $expectedVersion) {
            throw new ConflictHttpException("Cycle version mismatch: expected {$expectedVersion}, currently {$cycle->row_version}.");
        }
    }
}
