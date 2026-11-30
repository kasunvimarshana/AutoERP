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
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\BillingCycleItemType;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OwnerSettlementBillingService
{
    private const WHOLE_CHARGE = '1.000000';

    public const SOURCE_TYPE = 'vehicle_rental_owner_settlement';

    public const CHART_SOURCE_TYPE = 'vehicle_rental_owner_settlement_chart';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly InvoiceCreationService $invoiceService,
        private readonly RentalCalendar $calendar,
        private readonly BaseRentPreview $baseRentPreview,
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

        return DB::transaction(function () use ($context, $ownerAgreementId, $input, $startDate, $start, $end): Invoice {
            $agreement = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['party', 'vehicle.make', 'vehicle.model', 'currency'])
                ->lockForUpdate()
                ->findOrFail($ownerAgreementId);

            if (isset($input['expected_version']) && (int) $agreement->row_version !== (int) $input['expected_version']) {
                throw new ConflictHttpException('Owner agreement was modified by another request. Reload before generating settlement bill.');
            }

            // Guard against duplicate overlapping owner settlements
            $existingSettlements = Invoice::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->whereNotIn('status', [InvoiceStatus::Cancelled->value, InvoiceStatus::Void->value, InvoiceStatus::Reversed->value])
                ->whereHas('sources', fn ($sq) => $sq
                    ->where('source_type', self::SOURCE_TYPE)
                    ->where('source_id', $agreement->id)
                )
                ->with(['sources', 'lines', 'documentSnapshot'])
                ->get();

            $targetSettleKey = $agreement->reference.'-SETTLE-'.CarbonImmutable::parse($startDate)->format('Ym');
            foreach ($existingSettlements as $existingInv) {
                foreach ($existingInv->sources as $src) {
                    if ($src->source_document_number === $targetSettleKey) {
                        throw ValidationException::withMessages(['settlement' => ['An active owner settlement bill already exists for this settlement month ('.$existingInv->invoice_number.').']]);
                    }
                }

                $snapStart = $existingInv->documentSnapshot?->supply_period_start;
                $snapEnd = $existingInv->documentSnapshot?->supply_period_end;
                if ($snapStart !== null && $snapEnd !== null) {
                    $exStart = CarbonImmutable::parse((string) $snapStart)->startOfDay();
                    $exEnd = CarbonImmutable::parse((string) $snapEnd)->endOfDay();
                    if ($exStart->lessThanOrEqualTo($end) && $exEnd->greaterThanOrEqualTo($start)) {
                        throw ValidationException::withMessages(['settlement' => ['An active owner settlement bill already covers an overlapping period ('.$exStart->toDateString().' to '.$exEnd->toDateString().' on invoice '.$existingInv->invoice_number.').']]);
                    }
                }

                foreach ($existingInv->lines as $line) {
                    if (preg_match('/(\d{4}-\d{2}-\d{2}|\d{2}[\/\-]\d{2}[\/\-]\d{4})\s*(?:To|-)\s*(\d{4}-\d{2}-\d{2}|\d{2}[\/\-]\d{2}[\/\-]\d{4})/i', $line->description ?? '', $m)) {
                        $parseDate = static function (string $d): CarbonImmutable {
                            if (str_contains($d, '/')) {
                                return CarbonImmutable::createFromFormat('d/m/Y', $d);
                            }
                            if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $d)) {
                                return CarbonImmutable::createFromFormat('d-m-Y', $d);
                            }

                            return CarbonImmutable::parse($d);
                        };
                        $exStart = $parseDate($m[1])->startOfDay();
                        $exEnd = $parseDate($m[2])->endOfDay();
                        if ($exStart->lessThanOrEqualTo($end) && $exEnd->greaterThanOrEqualTo($start)) {
                            throw ValidationException::withMessages(['settlement' => ['An active owner settlement bill already covers an overlapping period ('.$m[1].' to '.$m[2].' on invoice '.$existingInv->invoice_number.').']]);
                        }
                    }
                }
            }

            $whtRate = $this->math->normalize((string) ($input['wht_rate'] ?? '0'));

            $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $context, lockExpenseAllocations: true, lineOverrides: $input['line_overrides'] ?? []);

            if (isset($input['preview_token']) && ! hash_equals($this->previewToken($agreement, $start, $end, $facts), $input['preview_token'])) {
                throw new ConflictHttpException('The settlement calculation changed. Refresh the preview before creating a bill.');
            }
            if ($this->math->isPositive($facts['unapplied_deductions'])) {
                throw ValidationException::withMessages(['settlement' => ['Confirmed deductions exceed the amount available after withholding. Review the deduction records before creating the bill.']]);
            }
            if ($this->math->compare($facts['gross_payable'], '0.000000') <= 0) {
                throw ValidationException::withMessages(['settlement' => ['No payable rental charges found for the specified settlement period.']]);
            }

            $invoiceDate = (string) ($input['invoice_date'] ?? $this->calendar->today($context)->toDateString());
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

            $notes = 'Owner Settlement AP Bill. Gross: '.$grossPayable.', WHT: '.$whtAmount.', Deductions: '.$applicableMaintenance.', Net Payable: '.$netPayable;

            $hasWht = $this->math->compare($whtAmount, '0.000000') > 0;
            $hasMaintenance = $this->math->compare($applicableMaintenance, '0.000000') > 0;
            $hasAdjDeductions = $this->math->compare($applicableAdjDeductions, '0.000000') > 0;

            $postingLines = [
                new InvoicePostingLineData(
                    role: FinanceAccountRoleCode::RentalExpense,
                    debit: $grossPayable,
                    description: 'Gross vehicle lease rent: '.$agreement->reference,
                ),
            ];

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
            if ($hasWht) {
                $referenceFields[] = ['label' => 'Statutory WHT ('.rtrim(rtrim($whtRate, '0'), '.').'%)', 'value' => '-'.(string) $whtAmount];
            }
            if ($hasMaintenance) {
                $referenceFields[] = ['label' => 'Maintenance Chargeback', 'value' => '-'.(string) $applicableMaintenance];
            }
            if ($hasAdjDeductions) {
                $referenceFields[] = ['label' => 'Agreement Deductions', 'value' => '-'.(string) $applicableAdjDeductions];
            }
            $referenceFields[] = ['label' => 'Net Settlement Payable', 'value' => (string) $netPayable];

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
                lines: $facts['lines'],
                adjustments: $facts['adjustments'],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: $sourceType,
                        sourceId: $sourceId,
                        sourceDocumentNumber: $agreement->reference.'-SETTLE-'.CarbonImmutable::parse($startDate)->format('Ym'),
                        sourceDocumentDate: $invoiceDate,
                        sourceSubtotal: $grossPayable,
                        sourceGrandTotal: $netPayable,
                    ),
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
        AgreementContext $context,
        bool $lockExpenseAllocations = false,
        array $lineOverrides = [],
    ): array {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $coverageEnd = $this->calendar->coverageEnd($agreement, $context);
        if ($agreement->status === AgreementStatus::Draft || $startDate < $agreement->starts_on->toDateString()
            || ($coverageEnd !== null && $endDate > $coverageEnd)) {
            throw ValidationException::withMessages(['start_date' => ['Select a settlement period fully covered by an active or closed owner agreement.']]);
        }
        $sourceType = self::SOURCE_TYPE;
        $sourceId = (int) $agreement->id;
        // Source allocations are grouped by agreement and line identity. A later
        // settlement month must have its own set of itemized source lines.
        $periodLineBase = (int) $start->format('Ym') * 1_000_000;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';
        $daysInPeriod = (int) $start->startOfDay()->diffInDays($end->startOfDay()) + 1;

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

        $usagePayable = '0.000000';
        foreach ($usageCharges as $charge) {
            $usagePayable = $this->math->add($usagePayable, (string) $charge->amount, 6);
        }

        // Also check unbilled owner BillingCycles if no owner base charges exist
        $overlappingCycles = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('owner_agreement_id', $agreement->id)
            ->where('period_from', '<=', $endDate)
            ->where('period_until', '>=', $startDate)
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->with('items')
            ->orderBy('id')
            ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
            ->get();
        if ($overlappingCycles->contains(fn (BillingCycle $cycle): bool => $cycle->initial_invoice_id !== null
            || $cycle->final_invoice_id !== null || $cycle->supplementary_invoice_id !== null
            || $cycle->status === BillingCycleStatus::Finalized)) {
            throw ValidationException::withMessages(['settlement' => ['An Owner billing cycle has already recorded billing for this period. Review its documents first.']]);
        }
        if ($overlappingCycles->contains(fn (BillingCycle $cycle): bool => $cycle->period_from->toDateString() < $startDate
            || $cycle->period_until->toDateString() > $endDate)) {
            throw ValidationException::withMessages(['settlement' => ['Select a settlement period that covers the complete Owner billing cycle.']]);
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
                foreach ([
                    'Excess mileage' => $oCycle->excess_km_amount,
                    'Driver overtime' => $oCycle->overtime_amount,
                    'Night-out allowance' => $oCycle->night_out_amount,
                    'Tolls' => $oCycle->tolls_amount,
                ] as $label => $amount) {
                    if ($this->math->isPositive($amount)) {
                        $cycleCharges[] = ['label' => $label.' ('.$oCycle->cycle_number.')', 'amount' => $amount];
                    }
                }
                foreach ($oCycle->items as $item) {
                    if (str_starts_with($item->description, 'Adjustment [ADJ-')) {
                        continue;
                    }
                    $adjustedItem = ['label' => $item->description, 'amount' => (string) $item->amount];
                    if ($item->item_type === BillingCycleItemType::Addition) {
                        $cycleCharges[] = $adjustedItem;
                    } else {
                        $cycleDeductions[] = $adjustedItem;
                    }
                }
            }
            $usagePayable = $this->math->add($usagePayable, $this->math->sum(array_column($cycleCharges, 'amount')));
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

        // Driver services from agreement terms if not already captured in base charge or billing cycle
        $driverSalaryAmount = '0.000000';
        if ($baseCharges->isEmpty() && $unbilledOwnerCycles->isEmpty() && isset($agreement->terms['driver_rate'])) {
            $driverRate = (string) $agreement->terms['driver_rate'];
            if ($this->math->compare($driverRate, '0.000000') > 0) {
                if ($agreement->basis === RentalBasis::Daily || ($agreement->basis?->value ?? '') === 'daily') {
                    $driverSalaryAmount = $this->math->mul($driverRate, (string) $daysInPeriod, 6);
                } else {
                    $daysInMonth = (int) $start->daysInMonth;
                    if ($daysInPeriod >= $daysInMonth) {
                        $driverSalaryAmount = $driverRate;
                    } else {
                        $driverSalaryAmount = $this->math->div($this->math->mul($driverRate, (string) $daysInPeriod, 6), (string) $daysInMonth, 6);
                    }
                }
            }
        }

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
        $tollsAmount = '0.000000';
        $telematics = null;
        $charts = new Collection;

        if ($usageCharges->isEmpty() && $unbilledOwnerCycles->isEmpty()) {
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

            if ($charts->isNotEmpty()) {
                $commercialKm = '0.000000';
                $normalOt = 0;
                $doubleOt = 0;
                $tripleOt = 0;
                $nightOuts = 0;
                $assignedVehicles = [];
                $assignedDrivers = [];

                foreach ($charts as $c) {
                    $commercialKm = $this->math->add($commercialKm, (string) ($c->commercial_km ?? 0), 6);
                    $normalOt += (int) ($c->normal_ot_minutes ?? 0);
                    $doubleOt += (int) ($c->double_ot_minutes ?? 0);
                    $tripleOt += (int) ($c->triple_ot_minutes ?? 0);
                    $nightOuts += (int) ($c->night_outs ?? 0);
                    $vReg = $c->vehicleUse?->vehicle?->registration_number ?? $c->vehicleUse?->vehicle?->vehicle_number;
                    if ($vReg) {
                        $assignedVehicles[] = $vReg;
                    }
                    if ($c->driver_name_snapshot) {
                        $assignedDrivers[] = $c->driver_name_snapshot;
                    }
                }

                $freeKm = (string) ($agreement->terms['included_km'] ?? '0.000000');
                if ($this->math->compare($commercialKm, $freeKm) > 0) {
                    $excessKm = $this->math->sub($commercialKm, $freeKm, 6);
                    $excessKmAmount = $this->math->mul($excessKm, $excessRate, 6);
                }

                $normalOtHours = $this->math->div((string) $normalOt, '60', 6);
                $doubleOtHours = $this->math->div((string) $doubleOt, '60', 6);
                $tripleOtHours = $this->math->div((string) $tripleOt, '60', 6);

                $normalAmt = OvertimeCalculator::price($this->math, $normalOt, $normalOtRate);
                $doubleAmt = OvertimeCalculator::price($this->math, $doubleOt, $doubleOtRate);
                $tripleAmt = OvertimeCalculator::price($this->math, $tripleOt, $tripleOtRate);
                $overtimeAmount = $this->math->add($normalAmt, $this->math->add($doubleAmt, $tripleAmt, 6), 6);

                $nightOutsCount = $nightOuts;
                $nightOutAmount = $this->math->mul((string) $nightOutsCount, $nightOutRate, 6);

                $chartIds = $charts->pluck('id')->all();
                $tollExpenses = RentalExpense::query()
                    ->forTenant($context->tenantId)
                    ->where('organization_unit_id', $context->organizationUnitId)
                    ->whereIn('running_chart_id', $chartIds)
                    ->where('expense_type', RentalExpenseType::Toll)
                    ->whereIn('status', [RentalExpenseStatus::Approved, RentalExpenseStatus::Allocated])
                    ->where('currency_id', $agreement->currency_id)
                    ->whereBetween('expense_date', [$startDate, $endDate])
                    ->get();

                foreach ($tollExpenses as $te) {
                    $tollsAmount = $this->math->add($tollsAmount, (string) ($te->gross_amount ?? $te->net_amount ?? '0.000000'), 6);
                }

                $chartUsage = $this->math->add($excessKmAmount, $this->math->add($overtimeAmount, $this->math->add($nightOutAmount, $tollsAmount, 6), 6), 6);
                $usagePayable = $this->math->add($usagePayable, $chartUsage, 6);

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

        $adjustmentAdditions = '0.000000';
        $adjustmentDeductions = $this->math->sum(array_column($cycleDeductions, 'amount'));
        foreach ($agreementAdjustments as $adj) {
            if ($adj->adjustment_type === AgreementAdjustmentType::DebitNote) {
                $adjustmentAdditions = $this->math->add($adjustmentAdditions, (string) $adj->amount, 6);
            } else {
                $adjustmentDeductions = $this->math->add($adjustmentDeductions, (string) $adj->amount, 6);
            }
        }

        $grossPayable = $this->math->add($basePayable, $driverSalaryAmount, 6);
        $grossPayable = $this->math->add($grossPayable, $usagePayable, 6);
        $grossPayable = $this->math->add($grossPayable, $adjustmentAdditions, 6);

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
                ->where('expense_date', '<=', $endDate))
            ->orderBy('id')
            ->when($lockExpenseAllocations, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        $maintenanceDeductions = '0.000000';
        foreach ($expenseAllocations as $alloc) {
            $maintenanceDeductions = $this->math->add($maintenanceDeductions, (string) $alloc->total_amount, 6);
        }

        $periodLabel = $startDate.' to '.$endDate;
        $charges = [];
        foreach ($baseCharges as $charge) {
            $charges[] = [
                'label' => 'Assessed base lease rent ('.$charge->period_from.' to '.$charge->period_until.')',
                'amount' => (string) $charge->amount,
                'formula' => 'Amount recorded on the agreement base charge for this period.',
            ];
        }
        if ($baseCharges->isEmpty()) {
            $charges[] = [
                'label' => 'Gross Vehicle Lease Rent ('.$periodLabel.')',
                'amount' => $basePayable,
                'formula' => 'Agreement rental rate prorated over the covered calendar days.',
            ];
        }
        $charges[] = [
            'label' => 'Lessor Driver Services & Allowance ('.$periodLabel.')',
            'amount' => $driverSalaryAmount,
            'formula' => 'Agreed driver rate prorated over the covered calendar days.',
        ];
        foreach ($usageCharges as $charge) {
            $charges[] = [
                'label' => $charge->calculation['description'] ?? 'Assessed usage ('.$charge->period_from.' to '.$charge->period_until.')',
                'amount' => (string) $charge->amount,
                'formula' => 'Amount recorded on the agreement usage charge.',
            ];
        }
        if ($usageCharges->isEmpty()) {
            array_push($charges,
                ['label' => 'Excess Mileage Charge', 'amount' => $excessKmAmount, 'formula' => $excessKm.' km above the included allowance ? '.$excessRate.'/km'],
                ['label' => 'Driver Overtime - Normal', 'amount' => $normalAmt, 'formula' => ($normalOt ?? 0).' minutes ? '.$normalOtRate.'/hour ? 60'],
                ['label' => 'Driver Overtime - Double', 'amount' => $doubleAmt, 'formula' => ($doubleOt ?? 0).' minutes ? '.$doubleOtRate.'/hour ? 60'],
                ['label' => 'Driver Overtime - Triple', 'amount' => $tripleAmt, 'formula' => ($tripleOt ?? 0).' minutes ? '.$tripleOtRate.'/hour ? 60'],
                ['label' => 'Driver Night-Out Allowance', 'amount' => $nightOutAmount, 'formula' => $nightOutsCount.' nights ? '.$nightOutRate.'/night'],
                ['label' => 'Reimbursable Expressway Tolls & Parking Charges', 'amount' => $tollsAmount, 'formula' => 'Sum of approved tolls linked to these charts, within the settlement period and currency.'],
                ...$cycleCharges,
            );
        }
        foreach ($agreementAdjustments->where('adjustment_type', AgreementAdjustmentType::DebitNote) as $adjustment) {
            $charges[] = [
                'label' => $adjustment->reference.' - '.$adjustment->reason,
                'amount' => (string) $adjustment->amount,
                'can_override' => false,
            ];
        }

        $lines = [];
        $sourceLines = [];
        $previewLines = [];
        foreach ($charges as $charge) {
            $amount = $charge['amount'];
            if (! $this->math->isPositive($amount)) {
                continue;
            }
            $lineNumber = count($lines) + 1;
            $sourceLineId = $periodLineBase + $lineNumber;
            $description = Str::limit($charge['label'], 255, '');
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNumber,
                description: $description,
                quantity: self::WHOLE_CHARGE,
                unitPrice: $amount,
                lineType: InvoiceLineType::Charge,
                sourceLineType: $sourceType,
                sourceLineId: $sourceLineId,
                metadata: isset($charge['formula']) ? ['rental_formula' => $charge['formula']] : null,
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
                sourceUnitPrice: $amount,
                sourceLineTotal: $amount,
                invoicedLineTotal: $amount,
            );
            $previewLines[] = [
                'line_number' => $lineNumber,
                'description' => $description,
                'quantity' => self::WHOLE_CHARGE,
                'unit_price' => $amount,
                'discount_amount' => '0.000000',
                'line_total' => $amount,
                'formula' => $charge['formula'] ?? null,
                'can_override' => $charge['can_override'] ?? true,
            ];
        }

        $manualVariance = $this->applyLineOverrides($lines, $sourceLines, $previewLines, $lineOverrides);
        $grossPayable = $this->math->add($grossPayable, $manualVariance);

        // Calculate Withholding Tax
        $whtBeforeRounding = $this->math->div($this->math->mul($grossPayable, $whtRate, DecimalMath::SCALE * 2), 100, DecimalMath::SCALE + 1);
        $whtAmount = $this->math->normalize($this->math->roundToCurrency($whtBeforeRounding, $agreement->currency->decimal_places));
        if ($this->math->compare($whtAmount, $grossPayable) > 0) {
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
        $hasMaintenance = $this->math->compare($applicableMaintenance, '0.000000') > 0;
        $hasAdjDeductions = $this->math->compare($applicableAdjDeductions, '0.000000') > 0;

        $adjustments = [];
        $previewAdjustments = [];

        if ($hasWht) {
            $whtLabel = 'Statutory Withholding Tax Deduction ('.rtrim(rtrim($whtRate, '0'), '.').'%)';
            $adjustments[] = new InvoiceAdjustmentData(
                name: $whtLabel,
                adjustmentType: AdjustmentType::Withholding,
                effect: AdjustmentEffect::Decrease,
                amount: $whtAmount,
                rate: $whtRate,
                isSystemGenerated: true,
            );
            $previewAdjustments[] = [
                'name' => $whtLabel,
                'type' => 'withholding',
                'effect' => 'decrease',
                'amount' => $whtAmount,
            ];
        }

        $deductionLines = [];
        if ($this->math->isZero($unappliedDeductions)) {
            foreach ($expenseAllocations->load('expense') as $allocation) {
                $deductionLines[] = ['label' => 'Maintenance recovery ('.$allocation->expense->expense_number.')', 'amount' => (string) $allocation->total_amount];
            }
            foreach ($agreementAdjustments->where('adjustment_type', AgreementAdjustmentType::CreditNote) as $adjustment) {
                $deductionLines[] = ['label' => $adjustment->reference.' - '.$adjustment->reason, 'amount' => (string) $adjustment->amount];
            }
            array_push($deductionLines, ...$cycleDeductions);
        } else {
            if ($hasMaintenance) {
                $deductionLines[] = ['label' => 'Fleet maintenance recovery', 'amount' => $applicableMaintenance];
            }
            if ($hasAdjDeductions) {
                $deductionLines[] = ['label' => 'Contractual agreement deductions', 'amount' => $applicableAdjDeductions];
            }
        }
        foreach ($deductionLines as $deduction) {
            $label = Str::limit($deduction['label'], 120, '');
            $adjustments[] = new InvoiceAdjustmentData(
                name: $label,
                adjustmentType: AdjustmentType::Discount,
                effect: AdjustmentEffect::Decrease,
                amount: $deduction['amount'],
                isSystemGenerated: true,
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
            'tolls_amount' => $tollsAmount,
            'adjustment_additions' => $adjustmentAdditions,
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'maintenance_deductions' => $applicableMaintenance,
            'adjustment_deductions' => $applicableAdjDeductions,
            'unapplied_deductions' => $unappliedDeductions,
            'total_deductions' => $totalDeductions,
            'net_payable' => $netPayable,
            'lines' => $lines,
            'preview_lines' => $previewLines,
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

        $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $context, lineOverrides: $input['line_overrides'] ?? []);

        $partyCode = $agreement->party?->code ?? $agreement->party?->supplier_number ?? '-';
        $partyPhone = $agreement->party?->phone ?? $agreement->party?->mobile ?? null;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';

        $breakdownData = [
            'gross_payable' => $facts['gross_payable'],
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
            'document_date' => $this->calendar->today($context)->toDateString(),
            'preview_token' => $this->previewToken($agreement, $start, $end, $facts),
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
            'lines' => $facts['preview_lines'],
            'line_items' => $facts['preview_lines'],
            'adjustments' => $facts['preview_adjustments'],
            'telematics' => $facts['telematics'],
            'financial_breakdown' => $breakdownData,
            'breakdown' => $breakdownData,
            'notes' => 'Pro-forma settlement preview. Gross: '.$facts['gross_payable'].', WHT: '.$facts['wht_amount'].', Net Payable: '.$facts['net_payable'],
        ];
    }

    /** Each settlement line is one assessed charge. Preserve its original source amount. */
    private function applyLineOverrides(array &$lines, array &$sourceLines, array &$previewLines, array $overrides): string
    {
        $variance = '0.000000';
        foreach ($overrides as $override) {
            $index = (int) $override['line_number'] - 1;
            $line = $lines[$index] ?? null;
            $source = $sourceLines[$index] ?? null;
            if ($line === null || $source === null
                || ! hash_equals(hash('sha256', $line->description.'|'.$line->unitPrice), $override['original_key'])) {
                throw new ConflictHttpException('One of the overridden charges changed. Review the current itemized charges before continuing.');
            }
            if (($previewLines[$index]['can_override'] ?? true) === false) {
                throw ValidationException::withMessages(['line_overrides' => ['Authorized agreement adjustments must be corrected through their own workflow.']]);
            }
            $amount = $this->math->normalize((string) $override['amount']);
            $variance = $this->math->add($variance, $this->math->sub($amount, $line->unitPrice));

            $lines[$index] = new InvoiceLineData(
                lineNumber: $line->lineNumber,
                description: $line->description,
                quantity: $line->quantity,
                unitPrice: $amount,
                lineType: $line->lineType,
                sourceLineType: $line->sourceLineType,
                sourceLineId: $line->sourceLineId,
                metadata: [
                    ...($line->metadata ?? []),
                    'rental_original_amount' => $line->unitPrice,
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
            $previewLines[$index]['line_total'] = $amount;
            $previewLines[$index]['override_reason'] = $override['reason'];
        }

        foreach ($previewLines as $index => &$preview) {
            $preview['can_override'] ??= true;
            $preview['generated_amount'] = $sourceLines[$index]->sourceUnitPrice;
            $preview['original_key'] = hash('sha256', $preview['description'].'|'.$preview['generated_amount']);
        }

        return $variance;
    }

    private function previewToken(OwnerAgreement $agreement, CarbonImmutable $start, CarbonImmutable $end, array $facts): string
    {
        return hash('sha256', json_encode([
            $agreement->id,
            $agreement->row_version,
            $start->toDateString(),
            $end->toDateString(),
            $facts['wht_rate'],
            $facts['preview_lines'],
            $facts['preview_adjustments'],
            $facts['unapplied_deductions'],
            $facts['expense_allocations']->modelKeys(),
            $facts['agreement_adjustments']->modelKeys(),
            $facts['charts']->modelKeys(),
        ], JSON_THROW_ON_ERROR));
    }

    public function assertNoLiveSettlement(AgreementContext $context, int $agreementId, string $from, string $until): void
    {
        $alreadySettled = $this->liveInvoices($context)
            ->whereHas('sources', fn (Builder $source) => $source->where('source_type', self::SOURCE_TYPE)->where('source_id', $agreementId))
            ->whereHas('documentSnapshot', fn (Builder $snapshot) => $snapshot
                ->where('supply_period_start', '<=', $until)
                ->where('supply_period_end', '>=', $from))
            ->lockForUpdate()
            ->first(['id']) !== null;

        if ($alreadySettled) {
            throw new ConflictHttpException('An active Owner settlement bill already covers this period.');
        }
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
