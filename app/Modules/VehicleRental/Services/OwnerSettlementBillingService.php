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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceAdjustmentData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoicePostingLineData;
use Modules\Invoice\DTOs\InvoicePostingPlanData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\DTOs\InvoiceSourceLineData;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\VehicleRental\Data\AgreementContext;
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
use Modules\VehicleRental\Enums\MileagePolicy;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\UsageChargeComponent;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OwnerSettlementBillingService
{
    private const WHOLE_CHARGE = '1.000000';

    public const SOURCE_TYPE = 'vehicle_rental_owner_settlement';

    public const CHART_SOURCE_TYPE = 'vehicle_rental_owner_settlement_chart';

    public const EXPENSE_DEDUCTION_SOURCE = 'vehicle_rental_owner_expense_deduction';

    public function __construct(
        private readonly RentalUsagePricing $usagePricing,
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly InvoiceCreationService $invoiceService,
        private readonly TaxedSourceInvoiceFactory $invoiceFactory,
        private readonly RentalCalendar $calendar,
        private readonly BaseRentPreview $baseRentPreview,
        private readonly RentalDriverPricing $driverPricing,
        private readonly RentalAirConditioningPricing $airConditioningPricing,
    ) {}

    public function generateOwnerSettlementBill(
        AgreementContext $context,
        int $ownerAgreementId,
        array $input
    ): Invoice {
        $this->authorization->assertBilling($context, AgreementKind::Owner);

        $startDate = (string) ($input['start_date'] ?? '');
        $endDate = (string) ($input['end_date'] ?? '');
        if ($startDate === '' || $endDate === '') {
            throw ValidationException::withMessages(['dates' => ['Specify both start date and end date for the owner settlement bill.']]);
        }

        $timezone = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($startDate, $timezone)->startOfDay();
        $end = CarbonImmutable::parse($endDate, $timezone)->endOfDay();
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        return DB::transaction(function () use ($context, $ownerAgreementId, $input, $start, $end): Invoice {
            $agreement = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['party', 'vehicle.make', 'vehicle.model', 'currency'])
                ->lockForUpdate()
                ->findOrFail($ownerAgreementId);

            if (isset($input['expected_version']) && (int) $agreement->row_version !== (int) $input['expected_version']) {
                throw new ConflictHttpException('Owner agreement was modified by another request. Reload before generating settlement bill.');
            }

            $invoiceDate = (string) ($input['invoice_date'] ?? $this->calendar->today($context)->toDateString());
            $whtRate = $this->math->normalize((string) ($input['wht_rate'] ?? '0'));

            $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $invoiceDate, $context, lockExpenseAllocations: true, lineOverrides: $input['line_overrides'] ?? [], lineChoices: $input['line_choices'] ?? []);

            if (isset($input['preview_token']) && ! hash_equals($this->previewToken($agreement, $start, $end, $invoiceDate, $facts), $input['preview_token'])) {
                throw new ConflictHttpException('The settlement calculation changed. Refresh the preview before creating a bill.');
            }
            if ($this->math->isPositive($facts['tolls_amount'])) {
                throw ValidationException::withMessages(['line_choices' => ['Exclude the previously pooled tolls and record any authorized recovery against the appropriate agreement.']]);
            }
            if ($this->math->isPositive($facts['unapplied_deductions'])) {
                throw ValidationException::withMessages(['settlement' => ['Confirmed deductions exceed the amount available after withholding. Review the deduction records before creating the bill.']]);
            }
            if ($this->math->compare($facts['gross_payable'], '0.000000') <= 0) {
                throw ValidationException::withMessages(['settlement' => ['No payable rental charges found for the specified settlement period.']]);
            }

            $dueDate = ! empty($input['due_date']) ? (string) $input['due_date'] : null;
            if ($dueDate !== null && $dueDate < $invoiceDate) {
                throw ValidationException::withMessages(['due_date' => ['Due date must be on or after invoice date.']]);
            }
            $exchangeRate = (string) ($input['exchange_rate'] ?? '1.000000');

            $sourceType = self::SOURCE_TYPE;
            $sourceId = (int) $agreement->id;
            $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';
            $description = 'Lessor Settlement · '.$agreement->reference.' · '.$vehicleNo.' ('.$start->format('d/m/Y').' To '.$end->format('d/m/Y').')';

            $grossPayable = $facts['gross_payable'];
            $whtAmount = $facts['wht_amount'];
            $applicableMaintenance = $facts['maintenance_deductions'];
            $applicableAdjDeductions = $facts['adjustment_deductions'];
            $netPayable = $facts['net_payable'];

            $notes = trim('Owner Settlement AP Bill. Gross: '.$grossPayable.', WHT: '.$whtAmount.', Net Payable: '.$netPayable."\n".$facts['review_notes']);

            $hasWht = $this->math->compare($whtAmount, '0.000000') > 0;
            $hasMaintenance = $this->math->compare($applicableMaintenance, '0.000000') > 0;
            $hasAdjDeductions = $this->math->compare($applicableAdjDeductions, '0.000000') > 0;

            $postingLines = [
                new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::RentalExpense,
                    debit: $this->math->sub($grossPayable, $facts['recoverable_tax']),
                    description: 'Gross vehicle lease rent: '.$agreement->reference,
                ),
            ];

            if ($this->math->isPositive($facts['recoverable_tax'])) {
                $postingLines[] = new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::TaxReceivable,
                    debit: $facts['recoverable_tax'],
                    description: 'Input tax receivable',
                );
            }

            if ($hasWht) {
                $postingLines[] = new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::WithholdingPayable,
                    credit: $whtAmount,
                    description: 'Statutory withholding tax payable',
                );
            }

            if ($hasMaintenance) {
                $postingLines[] = new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::RentalExpense,
                    credit: $applicableMaintenance,
                    description: 'Fleet maintenance chargeback recovery',
                );
            }

            if ($hasAdjDeductions) {
                $postingLines[] = new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::RentalExpense,
                    credit: $applicableAdjDeductions,
                    description: 'Contractual agreement deductions recovery',
                );
            }

            if ($this->math->compare($netPayable, '0.000000') > 0) {
                $postingLines[] = new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::Payable,
                    credit: $netPayable,
                    description: 'Net payable to lessor: '.$agreement->reference,
                );
            }

            $postingPlan = new InvoicePostingPlanData(
                profile: FinancePostingProfileCode::SupplierRentalInvoice,
                postingDate: $invoiceDate,
                lines: $postingLines,
                description: $description,
            );

            $referenceFields = [
                ['label' => 'Agreement Reference', 'value' => (string) $agreement->reference],
                ['label' => 'Vehicle Registration', 'value' => (string) $vehicleNo],
                ['label' => 'Settlement Period', 'value' => $start->format('d/m/Y').' To '.$end->format('d/m/Y')],
                ['label' => 'Gross Lease Payable', 'value' => (string) $grossPayable],
            ];
            $drivers = $facts['charts']->pluck('driver_name_snapshot')->filter()->unique();
            if ($drivers->isNotEmpty()) {
                $referenceFields[] = ['label' => 'Assigned Driver(s)', 'value' => $drivers->implode(', ')];
            }
            if ($hasWht) {
                $referenceFields[] = ['label' => 'Withholding deducted', 'value' => '-'.(string) $whtAmount];
            }
            if ($hasMaintenance) {
                $referenceFields[] = ['label' => 'Maintenance Chargeback', 'value' => '-'.(string) $applicableMaintenance];
            }
            if ($hasAdjDeductions) {
                $referenceFields[] = ['label' => 'Agreement Deductions', 'value' => '-'.(string) $applicableAdjDeductions];
            }
            $referenceFields[] = ['label' => 'Net Settlement Payable', 'value' => (string) $netPayable];

            $lines = $facts['lines'];
            if ($facts['review_decisions'] !== []) {
                $lines[0] = new InvoiceLineData(...array_replace(get_object_vars($lines[0]), [
                    'metadata' => [...($lines[0]->metadata ?? []), 'rental_review_decisions' => $facts['review_decisions']],
                ]));
            }
            $source = new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Purchase,
                direction: InvoiceDirection::Inbound,
                invoiceDate: $invoiceDate,
                dueDate: $dueDate,
                currencyId: $agreement->currency_id,
                exchangeRate: $exchangeRate,
                partyType: InvoicePartyType::Supplier->value,
                partyId: $agreement->supplier_id,
                createdBy: $context->actorId,
                notes: $notes,
                supplyPeriodStart: $start->toDateString(),
                supplyPeriodEnd: $end->toDateString(),
                lines: $lines,
                adjustments: $facts['adjustments'],
                taxCalculation: $facts['tax_calculation'],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: $sourceType,
                        sourceId: $sourceId,
                        sourceDocumentNumber: $this->settlementReference($agreement, $start),
                        sourceDocumentDate: $invoiceDate,
                        sourceSubtotal: $facts['charge_subtotal'],
                        sourceAdjustmentTotal: $facts['total_deductions'],
                        sourceGrandTotal: $netPayable,
                    ),
                    ...$facts['base_charges']->map(fn (RentalCharge $charge): InvoiceSourceData => $this->assessedSource($context, $charge, BaseChargeSource::Owner->value))->all(),
                    ...$facts['usage_charges']->map(fn (RentalCharge $charge): InvoiceSourceData => $this->assessedSource($context, $charge, UsageChargeSource::Owner->value))->all(),
                    ...$facts['charts']->map(fn (RunningChart $chart): InvoiceSourceData => new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: self::CHART_SOURCE_TYPE,
                        sourceId: $chart->id,
                        sourceDocumentNumber: $chart->reference,
                    ))->all(),
                ],
                sourceLines: $facts['source_lines'],
                purchaserReferenceFields: $referenceFields,
                postingPlan: $postingPlan,
            );

            $invoice = $this->invoiceService->create($source);

            // Mark unbilled owner cycles as finalized
            foreach ($facts['unbilled_owner_cycles'] as $cycle) {
                $cycle->final_invoice_id = $invoice->id;
                $cycle->status = BillingCycleStatus::Finalized;
                $cycle->tax_amount = $facts['tax_amount'];
                $cycle->total_billed_amount = (string) $invoice->grand_total;
                $cycle->finalized_at = now();
                $cycle->finalized_by = $context->actorId;
                $cycle->row_version += 1;
                $cycle->save();
            }

            // Link expense allocations to this invoice
            foreach ($facts['expense_allocations'] as $alloc) {
                $alloc->invoice_id = $invoice->id;
                $alloc->status = RentalExpenseAllocationStatus::Invoiced;
                $alloc->row_version += 1;
                $alloc->save();
            }

            // Link agreement adjustments to this invoice and transition to Applied
            foreach ($facts['agreement_adjustments'] as $adj) {
                $adj->invoice_id = $invoice->id;
                $adj->status = AgreementAdjustmentStatus::Applied;
                $adj->row_version += 1;
                $adj->save();

                $history = new AgreementAdjustmentHistory;
                $history->tenant_id = $context->tenantId;
                $history->adjustment_id = $adj->id;
                $history->from_status = AgreementAdjustmentStatus::Authorized;
                $history->to_status = AgreementAdjustmentStatus::Applied;
                $history->reason = 'Applied to Owner Settlement Bill '.$invoice->invoice_number;
                $history->user_id = $context->actorId;
                $history->save();
            }

            $agreement->row_version += 1;
            $agreement->save();

            return $invoice;
        });
    }

    private function calculateOwnerSettlementFacts(
        OwnerAgreement $agreement,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $whtRate,
        string $invoiceDate,
        AgreementContext $context,
        bool $lockExpenseAllocations = false,
        array $lineOverrides = [],
        array $lineChoices = [],
    ): array {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $coverageEnd = $this->calendar->coverageEnd($agreement, $context);
        if ($agreement->status === AgreementStatus::Draft || $startDate < $agreement->starts_on->toDateString()
            || ($coverageEnd !== null && $endDate > $coverageEnd)) {
            throw ValidationException::withMessages(['start_date' => ['Select a settlement period fully covered by an active or closed owner agreement.']]);
        }
        $this->assertSettlementAvailable($context, $agreement, $start, $end);
        $review = new RentalLineReview($this->math, self::SOURCE_TYPE.':'.$agreement->tenant_id.':'.$agreement->id.':'.$startDate.':'.$endDate, $lineChoices);
        if ($lineOverrides !== [] && $lineChoices !== []) {
            throw ValidationException::withMessages(['line_choices' => ['Use one line-edit format per review.']]);
        }
        $sourceType = self::SOURCE_TYPE;
        $sourceId = (int) $agreement->id;
        // Source allocations are grouped by agreement and line identity. A later
        // settlement month must have its own set of itemized source lines.
        $periodLineBase = (int) $start->format('Ym') * 1_000_000;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';

        // 1. Fetch base charges for period
        $baseCharges = OwnerBaseCharge::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->whereNull('voided_at')
            ->where('period_from', '<=', $endDate)
            ->where('period_until', '>=', $startDate)
            ->orderBy('id')
            ->get();

        $basePayable = '0.000000';
        foreach ($baseCharges as $charge) {
            $basePayable = $this->math->add($basePayable, (string) $charge->amount, 6);
        }
        if ($baseCharges->isNotEmpty()) {
            $nextUncovered = $startDate;
            foreach ($baseCharges->sortBy('period_from') as $charge) {
                if ($charge->period_from !== $nextUncovered || $charge->period_until > $endDate) {
                    throw ValidationException::withMessages(['settlement' => ['Assessed base charges must cover the settlement period exactly without gaps or overlaps. Review the assessed periods first.']]);
                }
                $nextUncovered = CarbonImmutable::parse($charge->period_until, $start->getTimezone())->addDay()->toDateString();
            }
            if ($nextUncovered <= $endDate) {
                throw ValidationException::withMessages(['settlement' => ['Assessed base charges do not cover the full settlement period. Complete the assessments or select the covered dates.']]);
            }
        }

        // 2. Fetch usage charges for period (OT, mileage)
        $usageCharges = OwnerUsageCharge::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->whereNull('voided_at')
            ->where('period_from', '<=', $endDate)
            ->where('period_until', '>=', $startDate)
            ->orderBy('id')
            ->get();

        foreach ([BaseChargeSource::Owner->value => $baseCharges, UsageChargeSource::Owner->value => $usageCharges] as $type => $charges) {
            if ($charges->contains(fn ($charge): bool => $charge->period_from < $startDate || $charge->period_until > $endDate)) {
                throw ValidationException::withMessages(['settlement' => ['An existing assessed charge crosses the settlement boundary. Select a period that covers the entire charge.']]);
            }
            if ($charges->isNotEmpty() && $this->liveInvoices($context)
                ->whereHas('sources', fn (Builder $source) => $source->where('source_type', $type)->whereIn('source_id', $charges->modelKeys()))
                ->exists()) {
                throw ValidationException::withMessages(['settlement' => ['A live Owner bill already covers an assessed charge for the selected period. Review existing bills before generating a settlement.']]);
            }
        }

        // Also check unbilled owner BillingCycles if no owner base charges exist
        $overlappingCycles = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('owner_agreement_id', $agreement->id)
            ->where('period_from', '<=', $endDate)
            ->where('period_until', '>=', $startDate)
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->with(['items', 'charts.runningChart'])
            ->orderBy('id')
            ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
            ->get();
        if ($overlappingCycles->contains(fn (BillingCycle $cycle): bool => $cycle->initial_invoice_id !== null
            || $cycle->final_invoice_id !== null || $cycle->supplementary_invoice_id !== null
            || $cycle->status === BillingCycleStatus::Finalized)) {
            throw ValidationException::withMessages(['settlement' => ['An Owner billing cycle has already recorded billing for this period. Review its documents first.']]);
        }
        if ($overlappingCycles->isNotEmpty() && ($overlappingCycles->count() !== 1
            || $overlappingCycles->first()->period_from->toDateString() !== $startDate
            || $overlappingCycles->first()->period_until->toDateString() !== $endDate)) {
            throw ValidationException::withMessages(['settlement' => ['Match the dates of one existing Owner billing cycle exactly, or finalize the cycles separately.']]);
        }
        if ($overlappingCycles->contains(fn (BillingCycle $cycle): bool => $cycle->billing_mode === BillingCycleMode::WithRunningChart && $cycle->charts->isEmpty())) {
            throw ValidationException::withMessages(['settlement' => ['Attach finalized running charts to the Owner billing cycle before creating a settlement.']]);
        }
        if ($overlappingCycles->isNotEmpty() && ($baseCharges->isNotEmpty() || $usageCharges->isNotEmpty())) {
            throw ValidationException::withMessages(['settlement' => ['This period has both a billing cycle and assessed charges. Reconcile the overlapping sources before creating one bill.']]);
        }
        $unbilledOwnerCycles = $overlappingCycles;
        $cycleCharges = [];
        $cycleDeductions = [];
        if ($baseCharges->isEmpty()) {
            foreach ($unbilledOwnerCycles as $oCycle) {
                $basePayable = $this->math->add($basePayable, (string) $oCycle->base_rent_amount, 6);
                array_push($cycleCharges, ...$this->cycleChartCharges($oCycle, $agreement->terms ?? []));
                foreach ($oCycle->items as $item) {
                    if (str_starts_with($item->description, 'Adjustment [ADJ-')) {
                        continue;
                    }
                    $component = match ($item->category) {
                        BillingCycleItemCategory::DriverSalary, BillingCycleItemCategory::DriverAllowance => 'driver',
                        BillingCycleItemCategory::ExcessKm => 'mileage',
                        BillingCycleItemCategory::Overtime => 'overtime',
                        BillingCycleItemCategory::NightOut, BillingCycleItemCategory::NightOutAllowance => 'night',
                        default => 'additional',
                    };
                    $adjustedItem = [
                        'key' => 'cycle-item:'.$item->id, 'label' => $item->description,
                        'amount' => (string) $item->amount, 'component' => $component,
                        'quantity' => (string) $item->quantity, 'rate' => (string) $item->unit_rate,
                        'unit' => $item->generatedUnit($agreement->basis),
                    ];
                    if ($item->item_type === BillingCycleItemType::Addition) {
                        $cycleCharges[] = $adjustedItem;
                    } else {
                        $cycleDeductions[] = $adjustedItem;
                    }
                }
            }
        }

        // Pro-rate base rent if terms exist and base charges were empty and unbilled cycles were empty
        if ($baseCharges->isEmpty() && $unbilledOwnerCycles->isEmpty() && isset($agreement->terms['base_rate'])) {
            $basePreview = $this->baseRentPreview->calculate(AgreementKind::Owner, $context, $agreement->id, [
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'expected_version' => $agreement->row_version,
                'from' => $startDate,
                'until' => $endDate,
            ]);
            $basePayable = $basePreview['base_rent'];
        }

        $driver = $unbilledOwnerCycles->isEmpty()
            ? $this->driverPricing->forPeriod($agreement, $start, $end)
            : ['amount' => '0.000000', 'formula' => ''];

        // Telematics / running charts calculation
        $excessKm = '0.000000';
        $excessKmAmount = '0.000000';
        $excessRate = (string) ($agreement->terms['excess_km_rate'] ?? '0.000000');
        $normalOtHours = '0.000000';
        $normalAmt = '0.000000';
        $normalOtRate = (string) ($agreement->terms['normal_ot_rate'] ?? '0.000000');
        $doubleOtHours = '0.000000';
        $doubleAmt = '0.000000';
        $doubleOtRate = (string) ($agreement->terms['double_ot_rate'] ?? '0.000000');
        $tripleOtHours = '0.000000';
        $tripleAmt = '0.000000';
        $tripleOtRate = (string) ($agreement->terms['triple_ot_rate'] ?? '0.000000');
        $nightOutsCount = 0;
        $nightOutAmount = '0.000000';
        $nightOutRate = (string) ($agreement->terms['night_out_rate'] ?? '0.000000');
        $acCharges = [];
        $telematics = null;
        $charts = new Collection($unbilledOwnerCycles->flatMap(fn (BillingCycle $cycle) => $cycle->charts->pluck('runningChart'))->all());
        if ($charts->contains(fn (?RunningChart $chart): bool => $chart?->status !== RunningChartStatus::Finalized)) {
            throw ValidationException::withMessages(['settlement' => ['Refresh the Owner billing cycle. An attached running chart is no longer finalized.']]);
        }

        if ($unbilledOwnerCycles->isEmpty()) {
            $periodStart = OperationalTime::database($start);
            $periodEnd = OperationalTime::database($end->addDay()->startOfDay());

            $charts = RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereHas('vehicleUse', fn ($q) => $q->where('owner_agreement_id', $agreement->id))
                ->whereIn('entry_type', [RunningChartEntryType::Owner->value, RunningChartEntryType::Combined->value])
                ->where('starts_at', '>=', $periodStart)
                ->where('ends_at', '<=', $periodEnd)
                ->where('status', RunningChartStatus::Finalized)
                ->with('vehicleUse.vehicle')
                ->orderBy('id')
                ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
                ->get();

            $assessedByChart = $usageCharges->groupBy('running_chart_id')->map->keyBy('component');
            $mileageCharges = $usageCharges->where('component', MileagePolicy::COMPONENT);
            foreach ($mileageCharges->groupBy('period_from') as $pool) {
                $assessment = $pool->first();
                $coveredCharts = $charts->filter(fn (RunningChart $chart): bool => $chart->starts_at->setTimezone($start->getTimezone())->toDateString() >= $assessment->period_from
                    && $chart->starts_at->setTimezone($start->getTimezone())->toDateString() <= $assessment->period_until);
                if ($coveredCharts->contains(fn (RunningChart $chart): bool => $this->math->isPositive((string) ($chart->commercial_km ?? '0'))
                    && ! isset($assessedByChart[$chart->id][MileagePolicy::COMPONENT]))) {
                    throw ValidationException::withMessages(['settlement' => ['This period mixes assessed and unassessed mileage in the same allowance cycle. Complete the mileage assessments before creating the bill.']]);
                }
            }

            if ($charts->isNotEmpty()) {
                $commercialKm = '0.000000';
                $normalOt = 0;
                $doubleOt = 0;
                $tripleOt = 0;
                $nightOuts = 0;
                $unassessedDistance = '0.000000';
                $unassessedNormal = $unassessedDouble = $unassessedTriple = $unassessedNights = 0;
                $assignedVehicles = [];
                $assignedDrivers = [];

                foreach ($charts as $c) {
                    $ac = $this->airConditioningPricing->forChart($c, $agreement->terms ?? []);
                    if ($ac !== null) {
                        $acCharges[] = [
                            'key' => 'ac:'.$c->id,
                            'component' => 'additional',
                            'label' => $ac['label'],
                            'quantity' => $ac['distance'],
                            'rate' => $ac['rate'],
                            'unit' => 'km',
                            'amount' => $ac['amount'],
                            'formula' => $ac['formula'],
                        ];
                    }
                    $commercialKm = $this->math->add($commercialKm, (string) ($c->commercial_km ?? 0), 6);
                    $normalOt += (int) ($c->normal_ot_minutes ?? 0);
                    $doubleOt += (int) ($c->double_ot_minutes ?? 0);
                    $tripleOt += (int) ($c->triple_ot_minutes ?? 0);
                    $nightOuts += (int) ($c->night_outs ?? 0);
                    $assessed = $assessedByChart[$c->id] ?? [];
                    if (! isset($assessed[MileagePolicy::COMPONENT])) {
                        $unassessedDistance = $this->math->add($unassessedDistance, (string) ($c->commercial_km ?? '0'));
                    }
                    $unassessedNormal += isset($assessed[UsageChargeComponent::NormalOvertime->value]) ? 0 : (int) $c->normal_ot_minutes;
                    $unassessedDouble += isset($assessed[UsageChargeComponent::DoubleOvertime->value]) ? 0 : (int) $c->double_ot_minutes;
                    $unassessedTriple += isset($assessed[UsageChargeComponent::TripleOvertime->value]) ? 0 : (int) $c->triple_ot_minutes;
                    $unassessedNights += isset($assessed[UsageChargeComponent::NightOut->value]) ? 0 : (int) $c->night_outs;
                    $vReg = $c->vehicleUse?->vehicle?->registration_number ?? $c->vehicleUse?->vehicle?->vehicle_number;
                    if ($vReg) {
                        $assignedVehicles[] = $vReg;
                    }
                    if ($c->driver_name_snapshot) {
                        $assignedDrivers[] = $c->driver_name_snapshot;
                    }
                }

                $freeKm = (string) ($agreement->terms['included_km'] ?? $agreement->terms['free_km_allowance'] ?? '0.000000');
                if ($mileageCharges->isNotEmpty() && $this->math->isPositive($unassessedDistance) && $this->math->isPositive($excessRate)) {
                    throw ValidationException::withMessages(['settlement' => ['Complete the mileage assessments for the remaining charts before combining them with assessed mileage on one bill.']]);
                }
                if ($this->math->compare($unassessedDistance, $freeKm) > 0) {
                    $excessKm = $this->math->sub($unassessedDistance, $freeKm, 6);
                    $excessKmAmount = $this->math->mul($excessKm, $excessRate, 6);
                }

                $normalOtHours = $this->math->div((string) $normalOt, '60', 6);
                $doubleOtHours = $this->math->div((string) $doubleOt, '60', 6);
                $tripleOtHours = $this->math->div((string) $tripleOt, '60', 6);

                $normalAmt = OvertimeCalculator::price($this->math, $unassessedNormal, $normalOtRate);
                $doubleAmt = OvertimeCalculator::price($this->math, $unassessedDouble, $doubleOtRate);
                $tripleAmt = OvertimeCalculator::price($this->math, $unassessedTriple, $tripleOtRate);

                $nightOutsCount = $nightOuts;
                $nightOutAmount = $this->math->mul((string) $unassessedNights, $nightOutRate, 6);

                $telematics = [
                    'trips_count' => $charts->count(),
                    'commercial_km' => $commercialKm,
                    'normal_ot_hours' => $normalOtHours,
                    'double_ot_hours' => $doubleOtHours,
                    'triple_ot_hours' => $tripleOtHours,
                    'night_outs' => $nightOutsCount,
                    'assigned_vehicles' => array_values(array_unique($assignedVehicles)),
                    'assigned_drivers' => array_values(array_unique($assignedDrivers)),
                ];
            }
        }

        // Agreement adjustments
        $agreementAdjustments = AgreementAdjustment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('owner_agreement_id', $agreement->id)
            ->where('status', AgreementAdjustmentStatus::Authorized->value)
            ->whereNull('invoice_id')
            ->orderBy('id')
            ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        // Fetch maintenance expense chargebacks
        $expenseAllocations = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('target_owner_agreement_id', $agreement->id)
            ->where('allocation_type', RentalExpenseAllocationType::OwnerDeduction)
            ->where('status', RentalExpenseAllocationStatus::Confirmed->value)
            ->whereNull('invoice_id')
            ->whereHas('expense', fn (Builder $expense) => $expense
                ->where('organization_unit_id', $context->organizationUnitId)
                ->whereIn('status', [RentalExpenseStatus::Approved, RentalExpenseStatus::Allocated])
                ->where('currency_id', $agreement->currency_id)
                ->where('expense_date', '<=', min($endDate, $invoiceDate)))
            ->with('expense')
            ->orderBy('id')
            ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        $deductionLines = [];
        $maintenanceDeductions = '0.000000';
        $expenseAllocations = $expenseAllocations->filter(function (RentalExpenseAllocation $allocation) use ($review, &$deductionLines, &$maintenanceDeductions): bool {
            $label = Str::headline($allocation->expense->expense_type->value).' recovery ('.$allocation->expense->expense_number.')';
            $amount = $review->amount('expense:'.$allocation->id, $label, (string) $allocation->total_amount,
                'Confirmed Owner deduction. Excluding it leaves the allocation pending.', canOverride: false, deduction: true);
            if ($amount === null || ! $this->math->isPositive($amount)) {
                return false;
            }

            $maintenanceDeductions = $this->math->add($maintenanceDeductions, $amount);
            $deductionLines[] = ['label' => $label, 'amount' => $amount,
                'source_type' => self::EXPENSE_DEDUCTION_SOURCE, 'source_id' => $allocation->id];

            return true;
        });

        $periodLabel = $startDate.' to '.$endDate;
        $charges = [];
        foreach ($baseCharges as $charge) {
            $charges[] = [
                'key' => 'base:'.$charge->id,
                'component' => 'base',
                'label' => 'Assessed base lease rent ('.$charge->period_from.' to '.$charge->period_until.')',
                'amount' => (string) $charge->amount,
                'formula' => 'Amount recorded on the agreement base charge for this period.',
                'can_exclude' => false,
            ];
        }
        if ($baseCharges->isEmpty()) {
            $charges[] = [
                'key' => 'rent',
                'component' => 'base',
                'label' => 'Gross Vehicle Lease Rent ('.$periodLabel.')',
                'amount' => $basePayable,
                'quantity' => $agreement->basis === RentalBasis::Daily ? (string) ((int) $start->diffInDays($end->startOfDay()) + 1) : null,
                'rate' => $agreement->basis === RentalBasis::Daily ? ($agreement->terms['base_rate'] ?? null) : null,
                'unit' => 'days',
                'formula' => isset($basePreview) ? $this->baseRentPreview->describe($basePreview) : 'Recorded base lease rent for the covered period.',
                'can_exclude' => $unbilledOwnerCycles->isEmpty(),
            ];
        }
        $charges[] = [
            'key' => 'driver',
            'component' => 'driver',
            'label' => 'Lessor Driver Services & Allowance ('.$periodLabel.')',
            'amount' => $driver['amount'],
            'quantity' => $driver['days'] ?? null,
            'rate' => $driver['daily_rate'] ?? null,
            'unit' => 'days',
            'formula' => $driver['formula'],
        ];
        foreach ($usageCharges as $charge) {
            $measurement = $this->usagePricing->assessed($charge);
            $charges[] = [
                ...$measurement,
                'key' => 'usage:'.$charge->id,
                'component' => match ($charge->component) {
                    MileagePolicy::COMPONENT => 'mileage',
                    UsageChargeComponent::NormalOvertime->value => 'normal',
                    UsageChargeComponent::DoubleOvertime->value => 'double',
                    UsageChargeComponent::TripleOvertime->value => 'triple',
                    UsageChargeComponent::NightOut->value => 'night',
                    default => 'usage',
                },
                'label' => $charge->calculation['description'] ?? 'Assessed usage ('.$charge->period_from.' to '.$charge->period_until.')',
                'amount' => (string) $charge->amount,
                'can_exclude' => false,
            ];
        }
        array_push($charges,
            ['key' => 'mileage', 'component' => 'mileage', 'label' => 'Excess Mileage Charge', 'amount' => $excessKmAmount,
                'quantity' => $excessKm, 'rate' => $excessRate, 'unit' => 'km',
                'formula' => $excessKm.' km above the included allowance × '.$excessRate.'/km'],
            ['key' => 'night-out', 'component' => 'night', 'label' => 'Driver Night-Out Allowance', 'amount' => $nightOutAmount,
                'quantity' => (string) ($unassessedNights ?? 0), 'rate' => $nightOutRate, 'unit' => 'nights',
                'formula' => ($unassessedNights ?? 0).' × '.$nightOutRate.'/night'],
            ...$this->overtimeLines([
                'normal' => [$unassessedNormal ?? 0, $normalOtRate, $normalAmt],
                'double' => [$unassessedDouble ?? 0, $doubleOtRate, $doubleAmt],
                'triple' => [$unassessedTriple ?? 0, $tripleOtRate, $tripleAmt],
            ]),
            ...$acCharges,
            ...$cycleCharges,
        );
        $adjustmentAdditions = '0.000000';
        $adjustmentDeductions = '0.000000';
        $agreementAdjustments = $agreementAdjustments->filter(function (AgreementAdjustment $adjustment) use ($review, &$charges, &$deductionLines, &$adjustmentDeductions): bool {
            $label = $adjustment->reference.' · '.$adjustment->category->label().' · '.$adjustment->reason;
            if ($adjustment->adjustment_type === AgreementAdjustmentType::DebitNote) {
                $charges[] = [
                    'key' => 'adjustment:'.$adjustment->id,
                    'component' => 'adjustment',
                    'label' => $label,
                    'amount' => (string) $adjustment->amount,
                    'formula' => 'Authorized agreement adjustment. Excluding it leaves it available for a later bill.',
                    'can_override' => false,
                ];

                return true;
            }

            $amount = $review->amount('adjustment:'.$adjustment->id, $label, (string) $adjustment->amount,
                'Authorized agreement adjustment. Excluding it leaves it available for a later bill.', canOverride: false, deduction: true);
            if ($amount === null || ! $this->math->isPositive($amount)) {
                return false;
            }

            $adjustmentDeductions = $this->math->add($adjustmentDeductions, $amount);
            $deductionLines[] = ['label' => $label, 'amount' => $amount,
                'source_type' => RentalInvoiceQuery::ADJUSTMENT, 'source_id' => $adjustment->id];

            return true;
        });

        foreach ($cycleDeductions as $deduction) {
            $amount = $review->amount($deduction['key'], $deduction['label'], $deduction['amount'],
                'Deduction from the Owner billing cycle.', deduction: true);
            if ($amount !== null && $this->math->isPositive($amount)) {
                $deductionLines[] = [
                    ...$deduction,
                    'amount' => $amount,
                    'decision' => $review->decisions[$deduction['key']] ?? null,
                ];
                $adjustmentDeductions = $this->math->add($adjustmentDeductions, $amount);
            }
        }

        $lines = [];
        $sourceLines = [];
        $previewLines = [];
        $componentAmounts = [];
        $omittedAdjustments = [];
        foreach ($charges as $charge) {
            $formula = $charge['formula'] ?? null;
            $amount = $review->amount($charge['key'], $charge['label'], $charge['amount'], $formula,
                $charge['can_exclude'] ?? true, $charge['can_override'] ?? true);
            if ($amount === null && ($charge['component'] ?? null) === 'adjustment') {
                $omittedAdjustments[] = (int) substr($charge['key'], strlen('adjustment:'));
            }
            if ($amount === null || ! $this->math->isPositive($amount)) {
                continue;
            }
            $component = $charge['component'] ?? 'usage';
            $componentAmounts[$component] = $this->math->add($componentAmounts[$component] ?? '0', $amount);
            $lineNumber = count($lines) + 1;
            $sourceLineId = $periodLineBase + $lineNumber;
            $description = Str::limit($charge['label'], 255, '');
            $quantity = $charge['quantity'] ?? '0';
            $rate = $charge['rate'] ?? '0';
            $measured = $this->math->compare($this->math->mul($quantity, $rate), $amount) === 0;
            $quantity = $measured ? $quantity : self::WHOLE_CHARGE;
            $unitPrice = $measured ? $rate : $amount;
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: $description,
                quantity: $quantity,
                unitPrice: $unitPrice,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                metadata: [
                    ...$review->metadata($charge['key'], $formula),
                    'rental_category' => $component,
                    'rental_unit' => $measured ? ($charge['unit'] ?? null) : null,
                ],
            );
            $sourceLines[] = new InvoiceSourceLineData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                sourceQuantity: self::WHOLE_CHARGE,
                invoicedQuantity: self::WHOLE_CHARGE,
                sourceUnitPrice: $charge['amount'],
                sourceLineTotal: $charge['amount'],
                invoicedLineTotal: $amount,
            );
            $previewLines[] = [
                'line_number' => $lineNumber,
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'unit' => $measured ? ($charge['unit'] ?? null) : null,
                'discount_amount' => '0.000000',
                'line_total' => $amount,
                'formula' => $charge['formula'] ?? null,
                'can_override' => $charge['can_override'] ?? true,
                'generated_amount' => (string) $charge['amount'],
            ];
        }

        $review->assertCurrent();
        $agreementAdjustments = $agreementAdjustments->reject(fn (AgreementAdjustment $adjustment): bool => in_array($adjustment->id, $omittedAdjustments, true));
        $manualVariance = $this->applyLineOverrides($lines, $sourceLines, $previewLines, $lineOverrides);
        $grossPayable = $this->math->sum(array_column($previewLines, 'line_total'));
        $basePayable = $componentAmounts['base'] ?? '0.000000';
        $driverSalaryAmount = $componentAmounts['driver'] ?? '0.000000';
        $adjustmentAdditions = $componentAmounts['adjustment'] ?? '0.000000';
        $excessKmAmount = $componentAmounts['mileage'] ?? '0.000000';
        $normalAmt = $componentAmounts['normal'] ?? '0.000000';
        $doubleAmt = $componentAmounts['double'] ?? '0.000000';
        $tripleAmt = $componentAmounts['triple'] ?? '0.000000';
        $nightOutAmount = $componentAmounts['night'] ?? '0.000000';
        $usagePayable = $this->math->sub($grossPayable, $this->math->sum([$basePayable, $driverSalaryAmount, $adjustmentAdditions, $manualVariance]));

        $taxAmount = '0.000000';
        $recoverableTax = '0.000000';
        $configuredWithholding = '0.000000';
        $taxCalculation = null;
        if ($lines !== []) {
            $prepared = $this->invoiceFactory->prepareTax(new CreateInvoiceData(
                tenantId: $context->tenantId,
                invoiceType: InvoiceType::Purchase,
                direction: InvoiceDirection::Inbound,
                invoiceDate: $invoiceDate,
                organizationUnitId: $context->organizationUnitId,
                partyType: InvoicePartyType::Supplier->value,
                partyId: $agreement->supplier_id,
                currencyId: $agreement->currency_id,
                lines: $lines,
            ));
            $taxCalculation = $prepared->taxCalculation;
            $configuredWithholding = $taxCalculation->withholdingAmount;
            $taxAmount = $this->math->sub($taxCalculation->taxAmount, $configuredWithholding);
            $recoverableTax = $this->invoiceFactory->recoverableTax($taxCalculation);
            $lines = $prepared->lines;
            foreach ($lines as $index => $line) {
                $previewLines[$index]['tax_amount'] = $this->math->sub(
                    $line->taxAmount,
                    (string) $line->metadata[InvoiceTaxMetadata::WITHHOLDING_AMOUNT],
                );
                $previewLines[$index]['line_total'] = $line->lineTotal;
            }
        }

        $whtBeforeRounding = $this->math->div($this->math->mul($grossPayable, $whtRate, DecimalMath::SCALE * 2), 100, DecimalMath::SCALE + 1);
        $whtAmount = $this->math->normalize($this->math->roundToCurrency($whtBeforeRounding, $agreement->currency->decimal_places));
        if ($this->math->isPositive($configuredWithholding)) {
            if ($this->math->isPositive($whtRate) && $this->math->compare($configuredWithholding, $whtAmount) !== 0) {
                throw ValidationException::withMessages(['wht_rate' => ['The supplier tax profile already calculates withholding. Leave the manual rate blank or zero to use the configured amount.']]);
            }
            $whtAmount = $configuredWithholding;
        }

        $chargeSubtotal = $grossPayable;
        $grossPayable = $this->math->sum(array_column($lines, 'lineTotal'));
        if (! $this->math->isPositive($configuredWithholding) && $this->math->compare($whtAmount, $grossPayable) > 0) {
            $whtAmount = $grossPayable;
        }

        // Non-tax deductions capping: ensure deductions do not exceed max(0, grossPayable - whtAmount)
        $maxDeductionsCapacity = $this->math->compare($grossPayable, $whtAmount) > 0
            ? $this->math->sub($grossPayable, $whtAmount, 6)
            : '0.000000';

        $applicableMaintenance = $this->math->compare($maintenanceDeductions, $maxDeductionsCapacity) > 0
            ? $maxDeductionsCapacity
            : $maintenanceDeductions;

        $remainingCapacityAfterMaint = $this->math->sub($maxDeductionsCapacity, $applicableMaintenance, 6);
        $applicableAdjDeductions = $this->math->compare($adjustmentDeductions, $remainingCapacityAfterMaint) > 0
            ? $remainingCapacityAfterMaint
            : $adjustmentDeductions;
        $unappliedDeductions = $this->math->sub(
            $this->math->add($maintenanceDeductions, $adjustmentDeductions),
            $this->math->add($applicableMaintenance, $applicableAdjDeductions),
        );

        $totalDeductions = $this->math->add($whtAmount, $this->math->add($applicableMaintenance, $applicableAdjDeductions, 6), 6);
        $netPayable = $this->math->sub($grossPayable, $totalDeductions, 6);
        if ($this->math->compare($netPayable, '0.000000') < 0) {
            $netPayable = '0.000000';
        }

        $hasWht = $this->math->compare($whtAmount, '0.000000') > 0;

        $adjustments = [];
        $previewAdjustments = [];

        if ($hasWht) {
            $whtLabel = $this->math->isPositive($configuredWithholding)
                ? 'Withholding from supplier tax profile'
                : 'Statutory Withholding Tax Deduction ('.rtrim(rtrim($whtRate, '0'), '.').'%)';
            $adjustments[] = new InvoiceAdjustmentData(
                name: $whtLabel,
                adjustmentType: AdjustmentType::Withholding,
                effect: AdjustmentEffect::Decrease,
                amount: $whtAmount,
                rate: $this->math->isPositive($configuredWithholding) ? '0.000000' : $whtRate,
                isSystemGenerated: true,
            );
            $previewAdjustments[] = [
                'name' => $whtLabel,
                'type' => 'withholding',
                'effect' => 'decrease',
                'amount' => $whtAmount,
            ];
        }

        if ($this->math->isPositive($unappliedDeductions)) {
            $deductionLines = array_values(array_filter([
                ['label' => 'Fleet maintenance recovery', 'amount' => $applicableMaintenance],
                ['label' => 'Contractual agreement deductions', 'amount' => $applicableAdjDeductions],
            ], fn (array $deduction): bool => $this->math->isPositive($deduction['amount'])));
        }
        foreach ($deductionLines as $deduction) {
            $label = Str::limit($deduction['label'], 120, '');
            $adjustments[] = new InvoiceAdjustmentData(
                name: $label,
                adjustmentType: AdjustmentType::Discount,
                effect: AdjustmentEffect::Decrease,
                amount: $deduction['amount'],
                sourceAdjustmentType: $deduction['source_type'] ?? null,
                sourceAdjustmentId: $deduction['source_id'] ?? null,
                sourceType: isset($deduction['source_id']) ? $sourceType : null,
                sourceId: isset($deduction['source_id']) ? $sourceId : null,
                isSystemGenerated: true,
                description: isset($deduction['decision'])
                    ? 'Original amount '.$deduction['decision']['original'].' · '.$deduction['decision']['reason']
                    : null,
            );
            $previewAdjustments[] = [
                'name' => $label,
                'type' => 'discount',
                'effect' => 'decrease',
                'amount' => $deduction['amount'],
            ];
        }

        return [
            'gross_payable' => $grossPayable,
            'tax_amount' => $taxAmount,
            'recoverable_tax' => $recoverableTax,
            'tax_calculation' => $taxCalculation,
            'charge_subtotal' => $chargeSubtotal,
            'manual_variance' => $manualVariance,
            'base_payable' => $basePayable,
            'driver_amount' => $driverSalaryAmount,
            'usage_payable' => $usagePayable,
            'excess_km' => $excessKm,
            'excess_km_rate' => $excessRate,
            'excess_km_amount' => $excessKmAmount,
            'normal_ot_hours' => $normalOtHours,
            'normal_ot_rate' => $normalOtRate,
            'normal_ot_amount' => $normalAmt,
            'double_ot_hours' => $doubleOtHours,
            'double_ot_rate' => $doubleOtRate,
            'double_ot_amount' => $doubleAmt,
            'triple_ot_hours' => $tripleOtHours,
            'triple_ot_rate' => $tripleOtRate,
            'triple_ot_amount' => $tripleAmt,
            'night_outs_count' => $nightOutsCount,
            'night_out_rate' => $nightOutRate,
            'night_out_amount' => $nightOutAmount,
            'tolls_amount' => $componentAmounts['pooled_toll'] ?? '0.000000',
            'adjustment_additions' => $adjustmentAdditions,
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'uses_configured_withholding' => $this->math->isPositive($configuredWithholding),
            'maintenance_deductions' => $applicableMaintenance,
            'adjustment_deductions' => $applicableAdjDeductions,
            'unapplied_deductions' => $unappliedDeductions,
            'total_deductions' => $totalDeductions,
            'net_payable' => $netPayable,
            'lines' => $lines,
            'preview_lines' => $previewLines,
            'review_lines' => $review->lines,
            'review_notes' => $review->auditNotes(),
            'review_decisions' => array_values($review->decisions),
            'source_lines' => $sourceLines,
            'adjustments' => $adjustments,
            'preview_adjustments' => $previewAdjustments,
            'base_charges' => $baseCharges,
            'usage_charges' => $usageCharges,
            'unbilled_owner_cycles' => $unbilledOwnerCycles,
            'expense_allocations' => $expenseAllocations,
            'agreement_adjustments' => $agreementAdjustments,
            'telematics' => $telematics,
            'charts' => $charts,
        ];
    }

    public function previewOwnerSettlementBill(
        AgreementContext $context,
        int $ownerAgreementId,
        array $input
    ): array {
        $this->authorization->assertBilling($context, AgreementKind::Owner);

        $startDate = (string) ($input['start_date'] ?? $input['period_from'] ?? '');
        $endDate = (string) ($input['end_date'] ?? $input['period_until'] ?? '');
        if ($startDate === '' || $endDate === '') {
            throw ValidationException::withMessages(['dates' => ['Specify both start date and end date for the owner settlement bill preview.']]);
        }

        $timezone = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($startDate, $timezone)->startOfDay();
        $end = CarbonImmutable::parse($endDate, $timezone)->endOfDay();
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        $agreement = OwnerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['party', 'vehicle.make', 'vehicle.model', 'currency'])
            ->findOrFail($ownerAgreementId);

        $whtRate = $this->math->normalize((string) ($input['wht_rate'] ?? '0'));

        $invoiceDate = (string) ($input['invoice_date'] ?? $this->calendar->today($context)->toDateString());
        $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $invoiceDate, $context, lineOverrides: $input['line_overrides'] ?? [], lineChoices: $input['line_choices'] ?? []);

        $partyCode = $agreement->party?->code ?? $agreement->party?->supplier_number ?? '-';
        $partyPhone = $agreement->party?->phone ?? $agreement->party?->mobile ?? null;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';

        $breakdownData = [
            'gross_payable' => $facts['gross_payable'],
            'tax_amount' => $facts['tax_amount'],
            'manual_variance' => $facts['manual_variance'],
            'base_payable' => $facts['base_payable'],
            'base_rent_amount' => $facts['base_payable'],
            'driver_amount' => $facts['driver_amount'],
            'usage_payable' => $facts['usage_payable'],
            'excess_km' => $facts['excess_km'],
            'excess_km_rate' => $facts['excess_km_rate'],
            'excess_km_amount' => $facts['excess_km_amount'],
            'normal_ot_hours' => $facts['normal_ot_hours'],
            'normal_ot_rate' => $facts['normal_ot_rate'],
            'normal_ot_amount' => $facts['normal_ot_amount'],
            'double_ot_hours' => $facts['double_ot_hours'],
            'double_ot_rate' => $facts['double_ot_rate'],
            'double_ot_amount' => $facts['double_ot_amount'],
            'triple_ot_hours' => $facts['triple_ot_hours'],
            'triple_ot_rate' => $facts['triple_ot_rate'],
            'triple_ot_amount' => $facts['triple_ot_amount'],
            'night_outs_count' => $facts['night_outs_count'],
            'night_out_rate' => $facts['night_out_rate'],
            'night_out_amount' => $facts['night_out_amount'],
            'tolls_amount' => $facts['tolls_amount'],
            'adjustment_additions' => $facts['adjustment_additions'],
            'wht_rate' => $facts['wht_rate'],
            'wht_amount' => $facts['wht_amount'],
            'maintenance_deductions' => $facts['maintenance_deductions'],
            'adjustment_deductions' => $facts['adjustment_deductions'],
            'unapplied_deductions' => $facts['unapplied_deductions'],
            'total_deductions' => $facts['total_deductions'],
            'net_payable' => $facts['net_payable'],
        ];

        return [
            'bill_number' => 'PROFORMA-SETTLE-'.$agreement->reference,
            'direction' => 'inbound',
            'is_preview' => true,
            'persisted' => false,
            'document_date' => $invoiceDate,
            'preview_token' => $this->previewToken($agreement, $start, $end, $invoiceDate, $facts),
            'currency_code' => $agreement->currency_code_snapshot,
            'party' => [
                'id' => $agreement->party?->id,
                'type' => 'supplier',
                'name' => $agreement->party?->display_name ?? $agreement->party?->name ?? 'Vehicle Owner',
                'code' => $partyCode,
                'phone' => $partyPhone,
            ],
            'supplier' => $agreement->party ? [
                'id' => $agreement->party->id,
                'name' => $agreement->party->display_name ?? $agreement->party->name,
                'code' => $partyCode,
                'phone' => $partyPhone,
            ] : null,
            'agreement' => [
                'id' => $agreement->id,
                'reference' => $agreement->reference,
                'version' => $agreement->row_version,
                'starts_on' => $agreement->starts_on?->toDateString(),
                'ends_on' => $agreement->ends_on?->toDateString(),
                'vehicle' => $agreement->vehicle ? [
                    'id' => $agreement->vehicle->id,
                    'registration_number' => $vehicleNo,
                    'make' => $agreement->vehicle->make,
                    'model' => $agreement->vehicle->model,
                ] : null,
            ],
            'period' => [
                'from' => $startDate,
                'until' => $endDate,
            ],
            'period_from' => $startDate,
            'period_until' => $endDate,
            'document_type' => 'owner_bill_simulation',
            'wht_rate' => $whtRate,
            'uses_configured_withholding' => $facts['uses_configured_withholding'],
            'lines' => $facts['preview_lines'],
            'review_lines' => $facts['review_lines'],
            'line_items' => $facts['preview_lines'],
            'adjustments' => $facts['preview_adjustments'],
            'telematics' => $facts['telematics'],
            'financial_breakdown' => $breakdownData,
            'breakdown' => $breakdownData,
            'notes' => 'Pro-forma settlement preview. Gross: '.$facts['gross_payable'].', WHT: '.$facts['wht_amount'].', Net Payable: '.$facts['net_payable'],
        ];
    }

    private function cycleChartCharges(BillingCycle $cycle, array $terms): array
    {
        $distance = $this->math->sum($cycle->charts->pluck('commercial_km'));
        $allowance = (string) ($terms['included_km'] ?? $terms['free_km_allowance'] ?? '0');
        $excess = $this->math->compare($distance, $allowance) > 0 ? $this->math->sub($distance, $allowance) : '0';
        $nights = (int) $cycle->charts->sum('night_outs');
        $tiers = [];
        foreach (['normal', 'double', 'triple'] as $tier) {
            $minutes = (int) $cycle->charts->sum($tier.'_ot_minutes');
            $rate = (string) ($terms[$tier.'_ot_rate'] ?? '0');
            $tiers[$tier] = [$minutes, $rate, OvertimeCalculator::price($this->math, $minutes, $rate)];
        }
        $overtime = $this->overtimeLines($tiers);
        if ($this->math->compare($this->math->sum(array_column($overtime, 'amount')), (string) $cycle->overtime_amount) !== 0) {
            $overtime = [[
                'key' => 'cycle:'.$cycle->id.':overtime',
                'label' => 'Assessed Driver Overtime',
                'amount' => (string) $cycle->overtime_amount,
                'component' => 'overtime',
            ]];
        }

        return [
            ['key' => 'cycle:'.$cycle->id.':mileage', 'label' => 'Excess Mileage Charge', 'component' => 'mileage',
                'amount' => (string) $cycle->excess_km_amount, 'quantity' => $excess, 'rate' => (string) ($terms['excess_km_rate'] ?? '0'),
                'unit' => 'km', 'formula' => $distance.' recorded km − '.$allowance.' included km'],
            ...$overtime,
            ['key' => 'cycle:'.$cycle->id.':night', 'label' => 'Driver Night-Out Allowance', 'component' => 'night',
                'amount' => (string) $cycle->night_out_amount, 'quantity' => (string) $nights, 'rate' => (string) ($terms['night_out_rate'] ?? '0'),
                'unit' => 'nights'],
            ['key' => 'cycle:'.$cycle->id.':tolls', 'label' => 'Tolls', 'component' => 'pooled_toll',
                'amount' => (string) $cycle->tolls_amount,
                'formula' => 'Previously pooled tolls. Exclude this line and record any authorized recovery separately.',
                'can_override' => false],
        ];
    }

    private function overtimeLines(array $tiers): array
    {
        $lines = [];
        foreach ($tiers as $tier => [$minutes, $rate, $amount]) {
            $lines[] = [
                ...$this->usagePricing->overtime($minutes, $rate, $amount),
                'key' => 'ot:'.$tier,
                'component' => $tier,
                'label' => 'Driver Overtime - '.ucfirst($tier),
                'amount' => $amount,
            ];
        }

        return $lines;
    }

    /** Preserve the original source amount when a reviewer changes an extension. */
    private function applyLineOverrides(array &$lines, array &$sourceLines, array &$previewLines, array $overrides): string
    {
        $variance = '0.000000';
        foreach ($overrides as $override) {
            $index = (int) $override['line_number'] - 1;
            $line = $lines[$index] ?? null;
            $source = $sourceLines[$index] ?? null;
            $original = $previewLines[$index]['generated_amount'] ?? null;
            if ($line === null || $source === null
                || ! hash_equals(hash('sha256', $line->description.'|'.$original), $override['original_key'])) {
                throw new ConflictHttpException('One of the overridden charges changed. Review the current itemized charges before continuing.');
            }
            if (($previewLines[$index]['can_override'] ?? true) === false) {
                throw ValidationException::withMessages(['line_overrides' => ['Authorized agreement adjustments must be corrected through their own workflow.']]);
            }
            $amount = $this->math->normalize((string) $override['amount']);
            $variance = $this->math->add($variance, $this->math->sub($amount, $previewLines[$index]['line_total']));

            $lines[$index] = new InvoiceLineData(
                lineNumber: $line->lineNumber,
                description: $line->description,
                quantity: self::WHOLE_CHARGE,
                unitPrice: $amount,
                lineType: $line->lineType,
                sourceLineType: $line->sourceLineType,
                sourceLineId: $line->sourceLineId,
                metadata: [
                    ...($line->metadata ?? []),
                    'rental_unit' => null,
                    'rental_original_amount' => $original,
                    'rental_override_reason' => $override['reason'],
                ],
            );
            $sourceLines[$index] = new InvoiceSourceLineData(
                tenantId: $source->tenantId,
                organizationUnitId: $source->organizationUnitId,
                sourceType: $source->sourceType,
                sourceId: $source->sourceId,
                sourceLineType: $source->sourceLineType,
                sourceLineId: $source->sourceLineId,
                sourceQuantity: $source->sourceQuantity,
                invoicedQuantity: $source->invoicedQuantity,
                sourceUnitPrice: $source->sourceUnitPrice,
                sourceLineTotal: $source->sourceLineTotal,
                invoicedLineTotal: $amount,
            );
            $previewLines[$index]['unit_price'] = $amount;
            $previewLines[$index]['quantity'] = self::WHOLE_CHARGE;
            $previewLines[$index]['unit'] = null;
            $previewLines[$index]['line_total'] = $amount;
            $previewLines[$index]['override_reason'] = $override['reason'];
        }

        foreach ($previewLines as $index => &$preview) {
            $preview['can_override'] ??= true;
            $preview['generated_amount'] ??= $sourceLines[$index]->sourceUnitPrice;
            $preview['original_key'] = hash('sha256', $preview['description'].'|'.$preview['generated_amount']);
        }

        return $variance;
    }

    private function previewToken(OwnerAgreement $agreement, CarbonImmutable $start, CarbonImmutable $end, string $invoiceDate, array $facts): string
    {
        return hash('sha256', json_encode([
            $agreement->id,
            $agreement->row_version,
            $start->toDateString(),
            $end->toDateString(),
            $invoiceDate,
            $facts['wht_rate'],
            $facts['tax_calculation'],
            $facts['preview_lines'],
            $facts['review_lines'],
            $facts['preview_adjustments'],
            $facts['unapplied_deductions'],
            $facts['expense_allocations']->modelKeys(),
            $facts['agreement_adjustments']->modelKeys(),
            $facts['base_charges']->modelKeys(),
            $facts['usage_charges']->modelKeys(),
            $facts['unbilled_owner_cycles']->modelKeys(),
            $facts['charts']->modelKeys(),
        ], JSON_THROW_ON_ERROR));
    }

    private function settlementReference(OwnerAgreement $agreement, CarbonImmutable $start): string
    {
        return $agreement->reference.'-SETTLE-'.$start->format('Ym');
    }

    private function assessedSource(AgreementContext $context, RentalCharge $charge, string $type): InvoiceSourceData
    {
        return new InvoiceSourceData(
            tenantId: $context->tenantId,
            organizationUnitId: $context->organizationUnitId,
            sourceType: $type,
            sourceId: $charge->id,
            sourceDocumentNumber: $charge->calculation['chart']['reference'] ?? null,
            sourceDocumentDate: $charge->period_from,
            sourceSubtotal: $charge->amount,
            sourceGrandTotal: $charge->amount,
        );
    }

    private function assertSettlementAvailable(AgreementContext $context, OwnerAgreement $agreement, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $collision = $this->settlements($context, $agreement->id)
            ->whereHas('sources', fn (Builder $source) => $source->where('source_type', self::SOURCE_TYPE)
                ->where('source_document_number', $this->settlementReference($agreement, $start)))
            ->first(['id', 'invoice_number'])
            ?? $this->overlappingSettlement($context, $agreement->id, $start->toDateString(), $end->toDateString());
        if ($collision !== null) {
            throw ValidationException::withMessages(['settlement' => ['An active Owner settlement bill already covers this settlement month or an overlapping period ('.$collision->invoice_number.').']]);
        }
    }

    public function assertNoLiveSettlement(AgreementContext $context, int $agreementId, string $from, string $until): void
    {
        if ($this->overlappingSettlement($context, $agreementId, $from, $until) !== null) {
            throw new ConflictHttpException('An active Owner settlement bill already covers this period.');
        }
    }

    private function overlappingSettlement(AgreementContext $context, int $agreementId, string $from, string $until): ?Invoice
    {
        $settlements = $this->settlements($context, $agreementId);
        $match = (clone $settlements)
            ->whereHas('documentSnapshot', fn (Builder $snapshot) => $snapshot
                ->where('supply_period_start', '<=', $until)
                ->where('supply_period_end', '>=', $from))
            ->first(['id', 'invoice_number']);
        if ($match !== null) {
            return $match;
        }

        // Older bills recorded their period only in the line descriptions.
        $legacy = $settlements->whereDoesntHave('documentSnapshot', fn (Builder $snapshot) => $snapshot
            ->whereNotNull('supply_period_start')->whereNotNull('supply_period_end'))->with('lines')->get(['id', 'tenant_id', 'invoice_number']);
        foreach ($legacy as $invoice) {
            foreach ($invoice->lines as $line) {
                if (preg_match('~(\d{4}-\d{2}-\d{2}|\d{2}[/\-]\d{2}[/\-]\d{4})\s*(?:to|-)\s*(\d{4}-\d{2}-\d{2}|\d{2}[/\-]\d{2}[/\-]\d{4})~i', $line->description, $dates) !== 1) {
                    continue;
                }
                $start = $this->legacyCivilDate($dates[1]);
                $end = $this->legacyCivilDate($dates[2]);
                if ($start !== null && $end !== null && $start <= $until && $end >= $from) {
                    return $invoice;
                }
            }
        }

        return null;
    }

    private function legacyCivilDate(string $date): ?string
    {
        $parts = explode('-', str_replace('/', '-', $date));
        [$year, $month, $day] = strlen($parts[0]) === 4 ? $parts : array_reverse($parts);

        return checkdate((int) $month, (int) $day, (int) $year) ? implode('-', [$year, $month, $day]) : null;
    }

    private function settlements(AgreementContext $context, int $agreementId): Builder
    {
        return $this->liveInvoices($context)->where('direction', InvoiceDirection::Inbound)
            ->where('party_type', InvoicePartyType::Supplier)
            ->whereHas('sources', fn (Builder $source) => $source->where('source_type', self::SOURCE_TYPE)->where('source_id', $agreementId));
    }

    public function assertChartCanReverse(AgreementContext $context, RunningChart $chart): void
    {
        $bill = $this->liveInvoices($context)
            ->whereHas('sources', fn (Builder $source) => $source->where('source_type', self::CHART_SOURCE_TYPE)->where('source_id', $chart->id))
            ->lockForUpdate()
            ->first(['id']);

        if ($bill !== null) {
            throw new ConflictHttpException('Release the Owner settlement bill linked to this chart before reversing it.');
        }
    }

    private function liveInvoices(AgreementContext $context): Builder
    {
        return Invoice::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->whereNotIn('status', [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed]);
    }
}
