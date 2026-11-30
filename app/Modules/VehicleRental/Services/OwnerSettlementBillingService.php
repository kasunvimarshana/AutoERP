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
use Illuminate\Support\Facades\DB;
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
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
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

    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly TaxedSourceInvoiceFactory $invoiceFactory,
        private readonly InvoiceCreationService $invoiceService,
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

        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->endOfDay();
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        return DB::transaction(function () use ($context, $ownerAgreementId, $input, $startDate, $start, $end): Invoice {
            $agreement = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['party', 'vehicle.make', 'vehicle.model'])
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
                    ->where('source_type', 'vehicle_rental_owner_settlement')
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

            $whtRate = isset($input['wht_rate']) && is_numeric($input['wht_rate'])
                ? (string) $input['wht_rate']
                : '0.000000';

            $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $context, lockExpenseAllocations: true);

            if ($this->math->compare($facts['gross_payable'], '0.000000') <= 0) {
                throw ValidationException::withMessages(['settlement' => ['No payable rental charges found for the specified settlement period.']]);
            }

            $invoiceDate = (string) ($input['invoice_date'] ?? now()->toDateString());
            $dueDate = ! empty($input['due_date']) ? (string) $input['due_date'] : null;
            if ($dueDate !== null && $dueDate < $invoiceDate) {
                throw ValidationException::withMessages(['due_date' => ['Due date must be on or after invoice date.']]);
            }
            $exchangeRate = (string) ($input['exchange_rate'] ?? '1.000000');

            $sourceType = 'vehicle_rental_owner_settlement';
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

    public function calculateOwnerSettlementFacts(
        OwnerAgreement $agreement,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $whtRate,
        AgreementContext $context,
        bool $lockExpenseAllocations = false,
    ): array {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $sourceType = 'vehicle_rental_owner_settlement';
        $sourceId = (int) $agreement->id;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';
        $daysInPeriod = (int) $start->startOfDay()->diffInDays($end->startOfDay()) + 1;

        // 1. Fetch base charges for period
        $baseCharges = OwnerBaseCharge::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->whereNull('voided_at')
            ->where('period_from', '<=', $endDate)
            ->where('period_until', '>=', $startDate)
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
            ->get();

        $usagePayable = '0.000000';
        foreach ($usageCharges as $charge) {
            $usagePayable = $this->math->add($usagePayable, (string) $charge->amount, 6);
        }

        // Also check unbilled owner BillingCycles if no owner base charges exist
        $unbilledOwnerCycles = collect();
        if ($baseCharges->isEmpty()) {
            $unbilledOwnerCycles = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('owner_agreement_id', $agreement->id)
                ->where('period_from', '<=', $endDate)
                ->where('period_until', '>=', $startDate)
                ->where('status', '!=', BillingCycleStatus::Cancelled)
                ->whereNull('initial_invoice_id')
                ->whereNull('final_invoice_id')
                ->whereNull('supplementary_invoice_id')
                ->get();

            foreach ($unbilledOwnerCycles as $oCycle) {
                $basePayable = $this->math->add($basePayable, (string) $oCycle->base_rent_amount, 6);
                $cycleUsage = $this->math->add((string) $oCycle->excess_km_amount, (string) $oCycle->overtime_amount, 6);
                $cycleUsage = $this->math->add($cycleUsage, (string) $oCycle->night_out_amount, 6);
                $cycleUsage = $this->math->add($cycleUsage, (string) $oCycle->tolls_amount, 6);
                $cycleUsage = $this->math->add($cycleUsage, (string) $oCycle->additions_amount, 6);
                $usagePayable = $this->math->add($usagePayable, $cycleUsage, 6);
            }
        }

        // Pro-rate base rent if terms exist and base charges were empty and unbilled cycles were empty
        if ($this->math->compare($basePayable, '0.000000') === 0 && isset($agreement->terms['base_rate'])) {
            $rate = (string) $agreement->terms['base_rate'];
            if ($agreement->basis === RentalBasis::Daily || ($agreement->basis?->value ?? '') === 'daily') {
                $basePayable = $this->math->mul($rate, (string) $daysInPeriod, 6);
            } else {
                $daysInMonth = (int) $start->daysInMonth;
                if ($daysInPeriod >= $daysInMonth) {
                    $basePayable = $rate;
                } else {
                    $basePayable = $this->math->div($this->math->mul($rate, (string) $daysInPeriod, 6), (string) $daysInMonth, 6);
                }
            }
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

        if ($usageCharges->isEmpty() && $unbilledOwnerCycles->isEmpty()) {
            $periodStart = $start->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
            $periodEnd = $end->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);

            $charts = RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereHas('vehicleUse', fn ($q) => $q->where('owner_agreement_id', $agreement->id))
                ->whereIn('entry_type', [RunningChartEntryType::Owner->value, RunningChartEntryType::Combined->value])
                ->where('starts_at', '<=', $periodEnd)
                ->where('ends_at', '>=', $periodStart)
                ->where('status', RunningChartStatus::Finalized)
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

                $normalAmt = $this->math->mul($normalOtHours, $normalOtRate, 6);
                $doubleAmt = $this->math->mul($doubleOtHours, $doubleOtRate, 6);
                $tripleAmt = $this->math->mul($tripleOtHours, $tripleOtRate, 6);
                $overtimeAmount = $this->math->add($normalAmt, $this->math->add($doubleAmt, $tripleAmt, 6), 6);

                $nightOutsCount = $nightOuts;
                $nightOutAmount = $this->math->mul((string) $nightOutsCount, $nightOutRate, 6);

                $chartIds = $charts->pluck('id')->all();
                $tollExpenses = RentalExpense::query()
                    ->forTenant($context->tenantId)
                    ->whereIn('running_chart_id', $chartIds)
                    ->where('expense_type', RentalExpenseType::Toll)
                    ->whereNotIn('status', [RentalExpenseStatus::Rejected, RentalExpenseStatus::Reversed])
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
            ->get();

        $adjustmentAdditions = '0.000000';
        $adjustmentDeductions = '0.000000';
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

        // Calculate Withholding Tax
        $whtAmount = $this->math->div($this->math->mul($grossPayable, $whtRate, 6), '100.000000', 6);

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

        $totalDeductions = $this->math->add($whtAmount, $this->math->add($applicableMaintenance, $applicableAdjDeductions, 6), 6);
        $netPayable = $this->math->sub($grossPayable, $totalDeductions, 6);
        if ($this->math->compare($netPayable, '0.000000') < 0) {
            $netPayable = '0.000000';
        }

        $lines = [];
        $sourceLines = [];
        $previewLines = [];
        $lineNum = 1;

        if ($baseCharges->isNotEmpty()) {
            foreach ($baseCharges as $charge) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = 'Lessor Base Lease Rent · Charge #'.$charge->id.' ('.$charge->period_from.' To '.$charge->period_until.')';
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: (string) $charge->amount,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: (string) $charge->amount,
                    sourceLineTotal: (string) $charge->amount,
                    invoicedLineTotal: (string) $charge->amount,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => (string) $charge->amount,
                    'discount_amount' => '0.000000',
                    'line_total' => (string) $charge->amount,
                ];
                $lineNum++;
            }
        } elseif ($this->math->compare($basePayable, '0.000000') > 0) {
            $srcLineId = ($sourceId * 1000) + $lineNum;
            $desc = 'Gross Vehicle Lease Rent · '.$agreement->reference.' · '.$vehicleNo.' ('.$start->format('d/m/Y').' To '.$end->format('d/m/Y').')';
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNum,
                description: $desc,
                quantity: self::WHOLE_CHARGE,
                unitPrice: $basePayable,
                lineType: InvoiceLineType::Charge,
                discountAmount: '0.000000',
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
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
                sourceUnitPrice: $basePayable,
                sourceLineTotal: $basePayable,
                invoicedLineTotal: $basePayable,
            );
            $previewLines[] = [
                'line_number' => $lineNum,
                'description' => $desc,
                'quantity' => '1.000000',
                'unit_price' => $basePayable,
                'discount_amount' => '0.000000',
                'line_total' => $basePayable,
            ];
            $lineNum++;
        }

        if ($this->math->compare($driverSalaryAmount, '0.000000') > 0) {
            $srcLineId = ($sourceId * 1000) + $lineNum;
            $desc = 'Lessor Driver Services & Allowance · '.$agreement->reference.' ('.$start->format('d/m/Y').' To '.$end->format('d/m/Y').')';
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNum,
                description: $desc,
                quantity: self::WHOLE_CHARGE,
                unitPrice: $driverSalaryAmount,
                lineType: InvoiceLineType::Charge,
                discountAmount: '0.000000',
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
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
                sourceUnitPrice: $driverSalaryAmount,
                sourceLineTotal: $driverSalaryAmount,
                invoicedLineTotal: $driverSalaryAmount,
            );
            $previewLines[] = [
                'line_number' => $lineNum,
                'description' => $desc,
                'quantity' => '1.000000',
                'unit_price' => $driverSalaryAmount,
                'discount_amount' => '0.000000',
                'line_total' => $driverSalaryAmount,
            ];
            $lineNum++;
        }

        if ($usageCharges->isNotEmpty()) {
            foreach ($usageCharges as $charge) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = 'Lessor Operational Usage & Overtime · Charge #'.$charge->id.' ('.$charge->period_from.' To '.$charge->period_until.')';
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: (string) $charge->amount,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: (string) $charge->amount,
                    sourceLineTotal: (string) $charge->amount,
                    invoicedLineTotal: (string) $charge->amount,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => (string) $charge->amount,
                    'discount_amount' => '0.000000',
                    'line_total' => (string) $charge->amount,
                ];
                $lineNum++;
            }
        } else {
            if ($this->math->compare($excessKmAmount, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = "Excess Mileage Charge · {$excessKm} km @ {$excessRate}/km";
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $excessKmAmount,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $excessKmAmount,
                    sourceLineTotal: $excessKmAmount,
                    invoicedLineTotal: $excessKmAmount,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $excessKmAmount,
                    'discount_amount' => '0.000000',
                    'line_total' => $excessKmAmount,
                ];
                $lineNum++;
            }

            if ($this->math->compare($normalAmt, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = "Driver Overtime · Normal (1.5x) · {$normalOtHours} hrs @ {$normalOtRate}/hr";
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $normalAmt,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $normalAmt,
                    sourceLineTotal: $normalAmt,
                    invoicedLineTotal: $normalAmt,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $normalAmt,
                    'discount_amount' => '0.000000',
                    'line_total' => $normalAmt,
                ];
                $lineNum++;
            }

            if ($this->math->compare($doubleAmt, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = "Driver Overtime · Double (2.0x) · {$doubleOtHours} hrs @ {$doubleOtRate}/hr";
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $doubleAmt,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $doubleAmt,
                    sourceLineTotal: $doubleAmt,
                    invoicedLineTotal: $doubleAmt,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $doubleAmt,
                    'discount_amount' => '0.000000',
                    'line_total' => $doubleAmt,
                ];
                $lineNum++;
            }

            if ($this->math->compare($tripleAmt, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = "Driver Overtime · Triple (3.0x) · {$tripleOtHours} hrs @ {$tripleOtRate}/hr";
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $tripleAmt,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $tripleAmt,
                    sourceLineTotal: $tripleAmt,
                    invoicedLineTotal: $tripleAmt,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $tripleAmt,
                    'discount_amount' => '0.000000',
                    'line_total' => $tripleAmt,
                ];
                $lineNum++;
            }

            if ($this->math->compare($nightOutAmount, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = "Driver Night-Out Allowance · {$nightOutsCount} Nights @ {$nightOutRate}";
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $nightOutAmount,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $nightOutAmount,
                    sourceLineTotal: $nightOutAmount,
                    invoicedLineTotal: $nightOutAmount,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $nightOutAmount,
                    'discount_amount' => '0.000000',
                    'line_total' => $nightOutAmount,
                ];
                $lineNum++;
            }

            if ($this->math->compare($tollsAmount, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = 'Reimbursable Expressway Tolls & Parking Charges';
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $tollsAmount,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $tollsAmount,
                    sourceLineTotal: $tollsAmount,
                    invoicedLineTotal: $tollsAmount,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $tollsAmount,
                    'discount_amount' => '0.000000',
                    'line_total' => $tollsAmount,
                ];
                $lineNum++;
            }

            $accountedUsage = $this->math->add(
                $excessKmAmount,
                $this->math->add($normalAmt, $this->math->add($doubleAmt, $this->math->add($tripleAmt, $this->math->add($nightOutAmount, $tollsAmount, 6), 6), 6), 6),
                6
            );
            $unaccountedUsage = $this->math->sub($usagePayable, $accountedUsage, 6);
            if ($this->math->compare($unaccountedUsage, '0.000000') > 0) {
                $srcLineId = ($sourceId * 1000) + $lineNum;
                $desc = 'Lessor Operational Usage Charges ('.$start->format('d/m/Y').' To '.$end->format('d/m/Y').')';
                $lines[] = new InvoiceLineData(
                    lineNumber: $lineNum,
                    description: $desc,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $unaccountedUsage,
                    lineType: InvoiceLineType::Charge,
                    discountAmount: '0.000000',
                    sourceLineType: $sourceType,
                    sourceLineId: $srcLineId,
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
                    sourceUnitPrice: $unaccountedUsage,
                    sourceLineTotal: $unaccountedUsage,
                    invoicedLineTotal: $unaccountedUsage,
                );
                $previewLines[] = [
                    'line_number' => $lineNum,
                    'description' => $desc,
                    'quantity' => '1.000000',
                    'unit_price' => $unaccountedUsage,
                    'discount_amount' => '0.000000',
                    'line_total' => $unaccountedUsage,
                ];
                $lineNum++;
            }
        }

        foreach ($agreementAdjustments->where('adjustment_type', AgreementAdjustmentType::DebitNote) as $adj) {
            $srcLineId = ($sourceId * 1000) + $lineNum;
            $desc = 'Lessor Addition · '.$adj->category->value.' ('.$adj->reason.')';
            $lines[] = new InvoiceLineData(
                lineNumber: $lineNum,
                description: $desc,
                quantity: self::WHOLE_CHARGE,
                unitPrice: (string) $adj->amount,
                lineType: InvoiceLineType::Charge,
                discountAmount: '0.000000',
                sourceLineType: $sourceType,
                sourceLineId: $srcLineId,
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
                sourceUnitPrice: (string) $adj->amount,
                sourceLineTotal: (string) $adj->amount,
                invoicedLineTotal: (string) $adj->amount,
            );
            $previewLines[] = [
                'line_number' => $lineNum,
                'description' => $desc,
                'quantity' => '1.000000',
                'unit_price' => (string) $adj->amount,
                'discount_amount' => '0.000000',
                'line_total' => (string) $adj->amount,
            ];
            $lineNum++;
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
                isSystemGenerated: true,
            );
            $previewAdjustments[] = [
                'name' => $whtLabel,
                'type' => 'withholding',
                'effect' => 'decrease',
                'amount' => $whtAmount,
            ];
        }

        if ($hasMaintenance) {
            $adjustments[] = new InvoiceAdjustmentData(
                name: 'Fleet Maintenance Recovery',
                adjustmentType: AdjustmentType::Discount,
                effect: AdjustmentEffect::Decrease,
                amount: $applicableMaintenance,
                isSystemGenerated: true,
            );
            $previewAdjustments[] = [
                'name' => 'Fleet Maintenance Recovery',
                'type' => 'discount',
                'effect' => 'decrease',
                'amount' => $applicableMaintenance,
            ];
        }

        if ($hasAdjDeductions) {
            $adjustments[] = new InvoiceAdjustmentData(
                name: 'Contractual Agreement Deductions',
                adjustmentType: AdjustmentType::Discount,
                effect: AdjustmentEffect::Decrease,
                amount: $applicableAdjDeductions,
                isSystemGenerated: true,
            );
            $previewAdjustments[] = [
                'name' => 'Contractual Agreement Deductions',
                'type' => 'discount',
                'effect' => 'decrease',
                'amount' => $applicableAdjDeductions,
            ];
        }

        return [
            'gross_payable' => $grossPayable,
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

        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->endOfDay();
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        $agreement = OwnerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['party', 'vehicle.make', 'vehicle.model'])
            ->findOrFail($ownerAgreementId);

        $whtRate = isset($input['wht_rate']) && is_numeric($input['wht_rate'])
            ? (string) $input['wht_rate']
            : '10.000000';

        $facts = $this->calculateOwnerSettlementFacts($agreement, $start, $end, $whtRate, $context);

        $partyCode = $agreement->party?->code ?? $agreement->party?->supplier_number ?? '-';
        $partyPhone = $agreement->party?->phone ?? $agreement->party?->mobile ?? null;
        $vehicleNo = $agreement->vehicle?->registration_number ?? $agreement->vehicle?->vehicle_number ?? 'Fleet Vehicle';

        $breakdownData = [
            'gross_payable' => $facts['gross_payable'],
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
            'total_deductions' => $facts['total_deductions'],
            'net_payable' => $facts['net_payable'],
        ];

        return [
            'bill_number' => 'PROFORMA-SETTLE-'.$agreement->reference,
            'direction' => 'inbound',
            'is_preview' => true,
            'persisted' => false,
            'document_date' => now()->toDateString(),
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
}
