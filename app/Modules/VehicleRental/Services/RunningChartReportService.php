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
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\DriverMode;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;

final class RunningChartReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalCalendar $calendar,
        private readonly RentalReportDistance $distance,
        private readonly RentalReportDocuments $money,
    ) {}

    /**
     * @param  array{agreement_id?: ?int, agreement_kind?: ?string, start_date: string, end_date: string, vehicle_use_id?: ?int, sheet_mode?: ?string}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);
        $this->authorization->assertChart($context, RunningChartAction::Create, false);

        if (empty($params['agreement_id']) && empty($params['vehicle_use_id'])) {
            throw ValidationException::withMessages(['agreement_id' => ['Specify the rental agreement or vehicle use to generate the running chart sheet.']]);
        }
        if (empty($params['start_date']) || empty($params['end_date'])) {
            throw ValidationException::withMessages(['start_date' => ['Specify the start date and end date for the running chart sheet.']]);
        }

        $startDate = (string) $params['start_date'];
        $endDate = (string) $params['end_date'];

        $tz = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($startDate, $tz)->startOfDay();
        $end = CarbonImmutable::parse($endDate, $tz)->endOfDay();

        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        if ($start->diffInDays($end->startOfDay()) >= 31) {
            throw ValidationException::withMessages(['end_date' => ['Select a period of at most 31 calendar days.']]);
        }

        $agreementId = (int) ($params['agreement_id'] ?? 0);
        $agreementKind = $params['agreement_kind'] ?? null;
        $selectedUseId = ! empty($params['vehicle_use_id']) ? (int) $params['vehicle_use_id'] : null;
        $sheetMode = (string) ($params['sheet_mode'] ?? 'lessee');

        /** @var CustomerAgreement|null $customerAgreement */
        $customerAgreement = null;
        /** @var OwnerAgreement|null $ownerAgreement */
        $ownerAgreement = null;
        $primaryUse = null;
        $useIds = [];

        if ($agreementId > 0 && $agreementKind !== AgreementKind::Owner->value) {
            $customerAgreement = CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with([
                    'customer',
                    'tenant',
                    'vehicleUses.vehicle',
                    'vehicleUses.ownerAgreement.party',
                    'vehicleUses.ownerAgreement.tenant',
                ])
                ->find($agreementId);

        }
        if ($agreementId > 0 && $customerAgreement === null && $agreementKind !== AgreementKind::Customer->value) {
            $ownerAgreement = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['party', 'tenant'])
                ->find($agreementId);
            $sheetMode = 'owner';
        }
        if ($agreementId > 0 && $customerAgreement === null && $ownerAgreement === null) {
            throw ValidationException::withMessages(['agreement_id' => ['Specified rental agreement was not found.']]);
        }

        if ($customerAgreement === null && $ownerAgreement === null) {
            if ($selectedUseId === null) {
                throw ValidationException::withMessages(['agreement_id' => ['Specified rental agreement or vehicle use was not found.']]);
            }
            $primaryUse = VehicleUse::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['customerAgreement.customer', 'customerAgreement.tenant', 'ownerAgreement.party', 'ownerAgreement.tenant', 'vehicle'])
                ->findOrFail($selectedUseId);

            $useIds = [$primaryUse->id];
            $customerAgreement = $primaryUse->customerAgreement;
            $ownerAgreement = $primaryUse->ownerAgreement;
            if ($ownerAgreement !== null && $customerAgreement === null) {
                $sheetMode = 'owner';
            }
        } elseif ($customerAgreement !== null) {
            if ($selectedUseId !== null && ! $customerAgreement->vehicleUses->contains('id', $selectedUseId)) {
                throw ValidationException::withMessages(['vehicle_use_id' => ['Select a vehicle use belonging to this agreement.']]);
            }
            $useIds = $selectedUseId !== null
                ? [$selectedUseId]
                : $customerAgreement->vehicleUses->pluck('id')->all();

            $primaryUse = ($selectedUseId !== null ? $customerAgreement->vehicleUses->firstWhere('id', $selectedUseId) : null)
                ?? $customerAgreement->vehicleUses->firstWhere('replaces_use_id', null)
                ?? $customerAgreement->vehicleUses->first();

            if ($sheetMode === 'owner') {
                $ownerUses = $customerAgreement->vehicleUses->whereIn('id', $useIds)
                    ->filter(function (VehicleUse $use) use ($start, $end): bool {
                        $until = $use->handed_over_at === null ? $use->ends_at : $use->returned_at;

                        return $use->status !== VehicleUseStatus::Cancelled
                            && $use->owner_agreement_id !== null && ($use->handed_over_at ?? $use->starts_at) <= $end
                            && ($until === null || $until > $start);
                    });
                if ($ownerUses->pluck('owner_agreement_id')->unique()->count() !== 1) {
                    throw ValidationException::withMessages(['agreement_id' => ['Select the owner agreement directly or open the sheet from a specific owner-supplied assignment. The selected period must identify one owner.']]);
                }
                $primaryUse = $ownerUses->first();
                $ownerAgreement = $primaryUse->ownerAgreement;
                $useIds = $ownerUses->modelKeys();
            }
        } else {
            $ownerUses = $ownerAgreement->vehicleUses()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->when($selectedUseId !== null, fn ($query) => $query->whereKey($selectedUseId))
                ->with('vehicle')
                ->orderBy('starts_at')->orderBy('id')
                ->get();
            if ($selectedUseId !== null && $ownerUses->isEmpty()) {
                throw ValidationException::withMessages(['vehicle_use_id' => ['Select a vehicle use belonging to this agreement.']]);
            }
            $useIds = $ownerUses->pluck('id')->all();
            $primaryUse = $ownerUses->first();
        }

        $isInternalSheet = $customerAgreement === null && $ownerAgreement === null;
        $isOwnerSheet = $sheetMode === 'owner' && ! $isInternalSheet;
        if ($isOwnerSheet && $ownerAgreement === null) {
            throw ValidationException::withMessages(['sheet_mode' => ['Select a vehicle assignment with an owner agreement for the owner sheet.']]);
        }
        $activeAgreement = $isOwnerSheet ? $ownerAgreement : $customerAgreement;
        $basisLabel = $activeAgreement?->basis === RentalBasis::Daily ? 'Daily Basis' : 'Monthly Basis';

        // Vehicle registration label
        $agreementVehicleNo = $primaryUse?->vehicle_label_snapshot
            ?? $primaryUse?->vehicle?->registration_number
            ?? $primaryUse?->vehicle?->vehicle_number
            ?? $ownerAgreement?->vehicle_registration_snapshot
            ?? $ownerAgreement?->vehicle_number_snapshot
            ?? 'N/A';

        // Header metadata
        $companyName = $customerAgreement?->tenant?->name ?? $ownerAgreement?->tenant?->name
            ?? TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');
        $reportTitle = $isInternalSheet
            ? 'RUNNING CHART FOR COMPANY FLEET - Internal Operations'
            : ($isOwnerSheet
                ? "RUNNING CHART FOR VEHICLE OWNER - {$basisLabel} Vehicles - With Lessee's Detail"
                : 'RUNNING CHART FOR LESSEE - '.$basisLabel.' Vehicles');

        $lessorParty = $ownerAgreement?->party;
        $lessorCode = $ownerAgreement?->party_code_snapshot ?: $lessorParty?->code;
        $ownerName = ($ownerAgreement?->party_name_snapshot ?: $lessorParty?->name) ?? ($isInternalSheet ? 'COMPANY OWNED' : 'N/A');
        $lessorId = $lessorCode ? $lessorCode.' - '.$ownerName : ($isInternalSheet ? 'COMPANY FLEET' : $ownerName);

        $agreementNumber = $isOwnerSheet && $ownerAgreement !== null
            ? $ownerAgreement->reference
            : ($customerAgreement?->reference ?? $ownerAgreement?->reference ?? ($isInternalSheet ? 'INTERNAL / FLEET' : 'N/A'));
        $selectedAgreement = $agreementId > 0 ? ($customerAgreement ?? $ownerAgreement) : null;

        $clientName = ($customerAgreement?->party_name_snapshot ?: $customerAgreement?->customer?->name)
            ?? ($isInternalSheet || ($selectedUseId !== null && $primaryUse?->customer_agreement_id === null)
                ? 'INTERNAL / COMPANY USE' : null);

        // Load all running chart logs in period
        $startUtc = $start->setTimezone(OperationalFields::UTC);

        $chartQuery = RunningChart::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereIn('vehicle_use_id', $useIds)
            ->where('starts_at', '>=', $startUtc->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT))
            ->where('starts_at', '<', OperationalTime::database($end->addMicrosecond()))
            ->whereIn('status', [RunningChartStatus::Draft->value, RunningChartStatus::Finalized->value]);

        if ($isOwnerSheet) {
            $chartQuery->whereIn('entry_type', [RunningChartEntryType::Owner->value, RunningChartEntryType::Combined->value]);
        } elseif (! $isInternalSheet) {
            $chartQuery->whereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value]);
        }

        $charts = $chartQuery
            ->with(['vehicleUse.vehicle', 'vehicleUse.customerAgreement.customer'])
            ->orderBy('starts_at')->orderBy('id')
            ->get();

        if ($selectedUseId === null && $charts->pluck('vehicleUse.vehicle_id')->filter()->unique()->count() === 1) {
            $chartedUse = $charts->first()->vehicleUse;
            $agreementVehicleNo = $chartedUse->vehicle_label_snapshot ?? $chartedUse->vehicle?->registration_number
                ?? $chartedUse->vehicle?->vehicle_number ?? $agreementVehicleNo;
        }

        if ($clientName === null && $charts->isNotEmpty()) {
            $uses = $charts->pluck('vehicleUse')->filter();
            if ($uses->pluck('customer_agreement_id')->unique()->count() === 1) {
                $agreement = $uses->first()->customerAgreement;
                $clientName = ($agreement?->party_name_snapshot ?: $agreement?->customer?->name)
                    ?? ($agreement === null ? 'INTERNAL / COMPANY USE' : null);
            }
        }

        $chartsByDate = $charts->groupBy(fn (RunningChart $chart): string => CarbonImmutable::parse($chart->starts_at)->setTimezone($tz)->toDateString());

        $chartIds = $charts->pluck('id')->all();
        $tollExpenses = RentalExpense::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('expense_date', '>=', $startDate)->where('expense_date', '<', $end->addDay()->toDateString())
            ->where('expense_type', RentalExpenseType::Toll)
            ->whereNotIn('status', [RentalExpenseStatus::Rejected, RentalExpenseStatus::Reversed])
            ->where(fn ($q) => $q->whereIn('running_chart_id', $chartIds)->orWhere(fn ($use) => $use
                ->whereNull('running_chart_id')->whereIn('vehicle_use_id', $useIds)))
            ->with('currency')->get();
        $tollsByDay = $tollExpenses->groupBy(fn (RentalExpense $expense): string => $expense->expense_date->toDateString());
        $tollTotals = $this->tollTotals($tollExpenses);

        $current = $start->copy();
        $endDay = $end->startOfDay();

        $rows = [];
        $cumulativeMileage = '0';
        $totalNormalOtMinutes = 0;
        $totalDoubleOtMinutes = 0;
        $totalTripleOtMinutes = 0;
        $totalNightOut = 0;
        $totalGarageKm = '0';

        while ($current->lessThanOrEqualTo($endDay)) {
            $dateStr = $current->toDateString();
            $dayCharts = $chartsByDate->get($dateStr);
            $dayTolls = $this->tollTotals($tollsByDay->get($dateStr, collect()));
            $displayToll = count($tollTotals) > 1 ? $this->tollLabel($dayTolls) : (reset($dayTolls) ?: '');

            if ($dayCharts !== null && $dayCharts->isNotEmpty()) {
                $firstChart = $dayCharts->first();
                $lastChart = $dayCharts->sortBy('ends_at')->last();
                $multipleVehicles = $dayCharts->pluck('vehicleUse.vehicle_id')->unique()->count() > 1;
                $startOdo = $multipleVehicles ? null : $firstChart->start_odometer;
                $finishOdo = $multipleVehicles ? null : $lastChart->end_odometer;

                // Deduplicate parallel charts per physical vehicle, then sum across replacements.
                $dayMileage = $this->math->sum($dayCharts->groupBy('vehicleUse.vehicle_id')
                    ->map(fn ($group) => $this->distance->total($group)), RentalReportDistance::SCALE);
                $cumulativeMileage = $this->math->add($cumulativeMileage, $dayMileage, RentalReportDistance::SCALE);

                $firstStart = $firstChart->starts_at ? CarbonImmutable::parse($firstChart->starts_at)->setTimezone($tz) : null;
                $lastEnd = $lastChart->ends_at ? CarbonImmutable::parse($lastChart->ends_at)->setTimezone($tz) : null;

                $onTime = $firstStart ? $firstStart->format('h:i A') : '';
                $offTime = $lastEnd ? $lastEnd->format('h:i A') : '';

                if ($firstStart && $lastEnd && $lastEnd->toDateString() !== $firstStart->toDateString()) {
                    $offTime .= ' (+'.(int) $firstStart->startOfDay()->diffInDays($lastEnd->startOfDay()).')';
                }

                $normMin = (int) $dayCharts->sum('normal_ot_minutes');
                $doubleMin = (int) $dayCharts->sum('double_ot_minutes');
                $tripleMin = (int) $dayCharts->sum('triple_ot_minutes');
                $dayNight = (int) $dayCharts->sum('night_outs');
                $dayGarage = $this->math->sum($dayCharts->pluck('garage_km')->filter(fn ($value) => $value !== null), RentalReportDistance::SCALE);

                $totalNormalOtMinutes += $normMin;
                $totalDoubleOtMinutes += $doubleMin;
                $totalTripleOtMinutes += $tripleMin;
                $totalNightOut += $dayNight;
                $totalGarageKm = $this->math->add($totalGarageKm, $dayGarage, RentalReportDistance::SCALE);

                $dayTotalOtHours = ($normMin + $doubleMin + $tripleMin) / 60.0;
                $otType = implode('/', array_keys(array_filter(['N' => $normMin, 'D' => $doubleMin, 'T' => $tripleMin])));

                $replacements = $dayCharts->pluck('vehicleUse')->filter(fn (?VehicleUse $use): bool => $use !== null
                    && ($use->replaces_use_id !== null || ($primaryUse !== null && $use->vehicle_id !== $primaryUse->vehicle_id)));
                $replacementVehicles = $replacements->map(fn (VehicleUse $use) => $use->vehicle_label_snapshot
                    ?? $use->vehicle?->registration_number ?? $use->vehicle?->vehicle_number)->filter()->unique()->implode(', ');
                $replacementRemark = $replacementVehicles === '' ? '' : 'Replacement '.$replacementVehicles;

                $remarks = $dayCharts->pluck('notes')->concat($dayCharts->pluck('driver_observation'))
                    ->filter(fn (?string $value): bool => $value !== null && trim($value) !== '')->unique()->implode(', ');
                if ($replacementRemark !== '') {
                    $remarks = $remarks ? $replacementRemark.' · '.$remarks : $replacementRemark;
                }

                $driverName = $dayCharts->pluck('driver_name_snapshot')->filter()->unique()->implode(', ');

                $dayLessee = $dayCharts->map(fn (RunningChart $chart) => $chart->vehicleUse?->customerAgreement?->party_name_snapshot
                    ?? $chart->vehicleUse?->customerAgreement?->customer?->name
                    ?? ($isOwnerSheet && $chart->vehicleUse?->customer_agreement_id === null ? 'INTERNAL / COMPANY USE' : null))
                    ->filter()->unique()->implode(', ');

                $rows[] = [
                    'date' => $current->format('d/m/Y'),
                    'raw_date' => $dateStr,
                    'start_odometer' => $this->money->display($startOdo, 0) ?? '',
                    'finish_odometer' => $this->money->display($finishOdo, 0) ?? '',
                    'comparative_mileage' => $this->money->display($dayMileage, 0) + 0,
                    'cumulative_mileage' => $this->money->display($cumulativeMileage, 0) + 0,
                    'on_time' => $onTime,
                    'off_time' => $offTime,
                    'lessee' => $dayLessee,
                    'ot_hours' => $dayTotalOtHours > 0 ? number_format($dayTotalOtHours, 2, '.', '') : '',
                    'ot_type' => $otType,
                    'night_out' => $dayNight > 0 ? (string) $dayNight : '',
                    'pass' => $displayToll,
                    'garage_km' => $this->math->isPositive($dayGarage, RentalReportDistance::SCALE) ? $this->money->display($dayGarage, 1) : '',
                    'remarks' => $remarks,
                    'driver_name' => $driverName,
                    'entry_type' => $firstChart->entry_type?->value ?? RunningChartEntryType::Combined->value,
                    'is_active_day' => true,
                    'is_replacement_day' => $replacements->isNotEmpty(),
                ];
            } else {
                // Non-operational / idle day
                $rows[] = [
                    'date' => $current->format('d/m/Y'),
                    'raw_date' => $dateStr,
                    'start_odometer' => '',
                    'finish_odometer' => '',
                    'comparative_mileage' => 0,
                    'cumulative_mileage' => $this->money->display($cumulativeMileage, 0) + 0,
                    'on_time' => '',
                    'off_time' => '',
                    'lessee' => '',
                    'ot_hours' => '',
                    'ot_type' => '',
                    'night_out' => '',
                    'pass' => $displayToll,
                    'garage_km' => '',
                    'remarks' => '',
                    'driver_name' => '',
                    'is_active_day' => false,
                    'is_replacement_day' => false,
                ];
            }

            $current = $current->addDay();
        }

        $termsIncludedKm = $activeAgreement?->terms['included_km'] ?? $activeAgreement?->terms['free_km_allowance'] ?? null;
        $includedKm = $this->math->normalize((string) ($termsIncludedKm ?? '0'));
        $excessKm = $termsIncludedKm !== null && $this->math->compare($cumulativeMileage, $includedKm) > 0
            ? $this->math->sub($cumulativeMileage, $includedKm)
            : '0';

        $basis = strtoupper($basisLabel);
        $rentalModeLabel = match ($activeAgreement?->driver_mode) {
            DriverMode::WithDriver => 'WITH DRIVER '.$basis,
            DriverMode::SelfDrive => 'SELF DRIVE '.$basis,
            default => $isInternalSheet ? 'INTERNAL OPERATIONS' : $basis.' VEHICLE',
        };

        $totalNormalOtHours = $totalNormalOtMinutes / 60.0;
        $totalDoubleOtHours = $totalDoubleOtMinutes / 60.0;
        $totalTripleOtHours = $totalTripleOtMinutes / 60.0;
        $totalOtHours = ($totalNormalOtMinutes + $totalDoubleOtMinutes + $totalTripleOtMinutes) / 60.0;

        return [
            'header' => [
                'company_name' => $companyName,
                'report_title' => $reportTitle,
                'is_owner_sheet' => $isOwnerSheet,
                'signature_label' => match (true) {
                    $isInternalSheet => 'Fleet Supervisor Signature',
                    $isOwnerSheet => 'Owner / Authorized Signature',
                    default => 'Customer Authorized Signature',
                },
                'rental_mode' => $rentalModeLabel,
                'client_name' => $clientName ?? 'VARIOUS LESSEES',
                'lessor_id' => $lessorId,
                'owner_name' => $ownerName,
                'duration' => $start->format('d/m/Y').' To '.$endDay->format('d/m/Y'),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'page' => 1,
                'report_date' => $this->calendar->now($context)->format('d/m/Y'),
                'agreement_number' => $agreementNumber,
                'agreement_id' => $agreementId,
                'agreement_kind' => $agreementId === 0 ? null : ($customerAgreement !== null ? AgreementKind::Customer->value : AgreementKind::Owner->value),
                'agreement_selection_label' => $selectedAgreement === null ? null
                    : implode(' — ', array_filter([$selectedAgreement->reference, $selectedAgreement->party_name_snapshot])),
                'vehicle_use_id' => $selectedUseId,
                'agreement_vehicle_number' => $agreementVehicleNo,
            ],
            'rows' => $rows,
            'summary' => [
                'total_comparative_mileage' => $this->money->display($cumulativeMileage, 0) + 0,
                'final_cumulative_mileage' => $this->money->display($cumulativeMileage, 0) + 0,
                'total_normal_ot_hours' => number_format($totalNormalOtHours, 2, '.', ''),
                'total_double_ot_hours' => number_format($totalDoubleOtHours, 2, '.', ''),
                'total_triple_ot_hours' => number_format($totalTripleOtHours, 2, '.', ''),
                'total_ot_hours' => number_format($totalOtHours, 2, '.', ''),
                'total_night_out' => $totalNightOut,
                'total_garage_km' => $this->money->display($totalGarageKm, 0) + 0,
                'total_pass' => count($tollTotals) > 1 ? $this->tollLabel($tollTotals) : (reset($tollTotals) ?: '0.00'),
                'pass_by_currency' => (object) $tollTotals,
                'draft_chart_count' => $charts->where('status', RunningChartStatus::Draft)->count(),
                'included_km' => $this->money->display($includedKm, 0) + 0,
                'excess_km' => $this->money->display($excessKm, 0) + 0,
                'has_contract_allowance' => $termsIncludedKm !== null,
            ],
            'footer' => [
                'software_provider' => 'Software Provided by : AutoERP Computer Systems',
            ],
        ];
    }

    /** @param Collection<int, RentalExpense> $expenses */
    private function tollTotals(Collection $expenses): array
    {
        $totals = [];
        foreach ($expenses->groupBy(fn (RentalExpense $expense) => $expense->currency_code_snapshot ?: ($expense->currency?->code ?? '')) as $code => $group) {
            $totals[$code] = $this->money->display(
                $this->math->sum($group->pluck('gross_amount')),
                $group->first()->currency?->decimal_places ?? 2,
            );
        }
        ksort($totals);

        return $totals;
    }

    private function tollLabel(array $totals): string
    {
        return implode(' / ', array_map(fn ($code, $amount) => ($code ?: 'Unknown currency').' '.$amount, array_keys($totals), $totals));
    }
}
