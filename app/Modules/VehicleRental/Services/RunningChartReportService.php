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
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\DriverMode;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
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
                    'vehicleUses.replacesUse.vehicle',
                ])
                ->find($agreementId);

        }
        if ($agreementId > 0 && $customerAgreement === null && $agreementKind !== AgreementKind::Customer->value) {
            $ownerAgreement = OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with(['party', 'tenant', 'vehicle'])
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
                $ownerAgreement = $primaryUse?->ownerAgreement;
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

        $isOwnerSheet = $sheetMode === 'owner';
        $isInternalSheet = $customerAgreement === null && $ownerAgreement === null;

        // Vehicle registration label
        $agreementVehicleNo = $primaryUse?->vehicle_label_snapshot
            ?? $primaryUse?->vehicle?->registration_number
            ?? $primaryUse?->vehicle?->vehicle_number
            ?? $ownerAgreement?->vehicle?->registration_number
            ?? $ownerAgreement?->vehicle?->vehicle_number
            ?? 'N/A';

        // Header metadata
        $companyName = $customerAgreement?->tenant?->name ?? $ownerAgreement?->tenant?->name ?? (config('app.name') ?: 'AutoERP');
        $reportTitle = $isInternalSheet
            ? 'RUNNING CHART FOR COMPANY FLEET - Internal Operations'
            : ($isOwnerSheet
                ? "RUNNING CHART FOR VEHICLE OWNER - Monthly Basis Vehicles - With Lessee's Detail"
                : 'RUNNING CHART FOR LESSEE - Monthly Basis Vehicles');

        $lessorParty = $ownerAgreement?->party;
        $lessorId = $lessorParty !== null
            ? ($lessorParty->code ? ($lessorParty->code.' - '.$lessorParty->name) : $lessorParty->name)
            : ($isInternalSheet ? 'COMPANY FLEET' : 'N/A');
        $ownerName = $lessorParty?->name ?? ($isInternalSheet ? 'COMPANY OWNED' : 'N/A');

        $agreementNumber = $isOwnerSheet && $ownerAgreement !== null
            ? $ownerAgreement->reference
            : ($customerAgreement?->reference ?? $ownerAgreement?->reference ?? ($isInternalSheet ? 'INTERNAL / FLEET' : 'N/A'));

        $clientName = $customerAgreement?->customer?->name
            ?? $customerAgreement?->party_name_snapshot
            ?? ($primaryUse && $primaryUse->customer_agreement_id === null ? 'INTERNAL / COMPANY USE' : 'VARIOUS LESSEES');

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
        $cumulativeMileage = 0.0;
        $totalNormalOtMinutes = 0;
        $totalDoubleOtMinutes = 0;
        $totalTripleOtMinutes = 0;
        $totalNightOut = 0;
        $totalGarageKm = 0.0;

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

                // Daily mileage from commercial_km or odometer delta
                $dayMileage = 0.0;
                foreach ($dayCharts as $c) {
                    if ($c->commercial_km !== null) {
                        $dayMileage += (float) $c->commercial_km;
                    } elseif ($c->start_odometer !== null && $c->end_odometer !== null) {
                        $dayMileage += max(0.0, (float) $c->end_odometer - (float) $c->start_odometer);
                    }
                }

                $cumulativeMileage += $dayMileage;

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
                $dayGarage = (float) $dayCharts->sum('garage_km');

                $totalNormalOtMinutes += $normMin;
                $totalDoubleOtMinutes += $doubleMin;
                $totalTripleOtMinutes += $tripleMin;
                $totalNightOut += $dayNight;
                $totalGarageKm += $dayGarage;

                $dayTotalOtHours = ($normMin + $doubleMin + $tripleMin) / 60.0;
                $otType = implode('/', array_keys(array_filter(['N' => $normMin, 'D' => $doubleMin, 'T' => $tripleMin])));

                $isReplacementDay = false;
                $replacementRemark = '';
                $dayUse = $firstChart->vehicleUse;
                if ($dayUse !== null) {
                    $dayVehNo = $dayUse->vehicle_label_snapshot
                        ?? $dayUse->vehicle?->registration_number
                        ?? $dayUse->vehicle?->vehicle_number;
                    if ($dayUse->replaces_use_id !== null || ($primaryUse !== null && $dayUse->vehicle_id !== $primaryUse->vehicle_id)) {
                        $isReplacementDay = true;
                        if ($dayVehNo) {
                            $replacementRemark = 'For Repl. '.$dayVehNo;
                        }
                    }
                }

                $remarks = $dayCharts->pluck('notes')->filter()->implode(', ');
                if (empty($remarks)) {
                    $remarks = $dayCharts->pluck('driver_observation')->filter()->implode(', ');
                }
                if ($replacementRemark !== '') {
                    $remarks = $remarks ? $replacementRemark.' · '.$remarks : $replacementRemark;
                }

                $driverName = $dayCharts->pluck('driver_name_snapshot')->filter()->unique()->implode(', ');

                $dayLessee = $firstChart->vehicleUse?->customerAgreement?->customer?->name
                    ?? $firstChart->vehicleUse?->customerAgreement?->party_name_snapshot
                    ?? ($customerAgreement?->customer?->name ?? $customerAgreement?->party_name_snapshot ?? ($isOwnerSheet && $firstChart->vehicleUse?->customer_agreement_id === null ? 'INTERNAL / COMPANY USE' : ''));

                $rows[] = [
                    'date' => $current->format('d/m/Y'),
                    'raw_date' => $dateStr,
                    'start_odometer' => $startOdo === null ? '' : $this->math->round($startOdo, 0),
                    'finish_odometer' => $finishOdo === null ? '' : $this->math->round($finishOdo, 0),
                    'comparative_mileage' => (int) round($dayMileage),
                    'cumulative_mileage' => (int) round($cumulativeMileage),
                    'on_time' => $onTime,
                    'off_time' => $offTime,
                    'lessee' => $dayLessee,
                    'ot_hours' => $dayTotalOtHours > 0 ? number_format($dayTotalOtHours, 2, '.', '') : '',
                    'ot_type' => $otType,
                    'night_out' => $dayNight > 0 ? (string) $dayNight : '',
                    'pass' => $displayToll,
                    'garage_km' => $dayGarage > 0 ? number_format($dayGarage, 1, '.', '') : '',
                    'remarks' => $remarks,
                    'driver_name' => $driverName,
                    'entry_type' => $firstChart->entry_type?->value ?? RunningChartEntryType::Combined->value,
                    'is_active_day' => true,
                    'is_replacement_day' => $isReplacementDay,
                ];
            } else {
                // Non-operational / idle day
                $rows[] = [
                    'date' => $current->format('d/m/Y'),
                    'raw_date' => $dateStr,
                    'start_odometer' => '0',
                    'finish_odometer' => '0',
                    'comparative_mileage' => 0,
                    'cumulative_mileage' => (int) round($cumulativeMileage),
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

        $activeAgreement = $isOwnerSheet ? $ownerAgreement : $customerAgreement;
        $termsIncludedKm = $activeAgreement?->terms['included_km'] ?? null;
        $includedKm = $termsIncludedKm !== null ? (float) $termsIncludedKm : 0.0;
        $finalCumulative = (int) round($cumulativeMileage);
        $excessKm = ($includedKm > 0 && $finalCumulative > $includedKm)
            ? (int) round($finalCumulative - $includedKm)
            : 0;

        $driverMode = $customerAgreement?->driver_mode ?? $ownerAgreement?->driver_mode ?? DriverMode::WithDriver;
        $rentalModeLabel = match ($driverMode) {
            DriverMode::WithDriver => 'WITH DRIVER MONTHLY BASIS',
            DriverMode::SelfDrive => 'SELF DRIVE MONTHLY BASIS',
            default => 'MONTHLY BASIS VEHICLE',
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
                'rental_mode' => $rentalModeLabel,
                'client_name' => $clientName,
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
                'vehicle_use_id' => $selectedUseId,
                'agreement_vehicle_number' => $agreementVehicleNo,
            ],
            'rows' => $rows,
            'summary' => [
                'total_comparative_mileage' => $finalCumulative,
                'final_cumulative_mileage' => $finalCumulative,
                'total_normal_ot_hours' => number_format($totalNormalOtHours, 2, '.', ''),
                'total_double_ot_hours' => number_format($totalDoubleOtHours, 2, '.', ''),
                'total_triple_ot_hours' => number_format($totalTripleOtHours, 2, '.', ''),
                'total_ot_hours' => number_format($totalOtHours, 2, '.', ''),
                'total_night_out' => $totalNightOut,
                'total_garage_km' => (int) round($totalGarageKm),
                'total_pass' => count($tollTotals) > 1 ? $this->tollLabel($tollTotals) : (reset($tollTotals) ?: '0.00'),
                'pass_by_currency' => (object) $tollTotals,
                'draft_chart_count' => $charts->where('status', RunningChartStatus::Draft)->count(),
                'included_km' => (int) round($includedKm),
                'excess_km' => $excessKm,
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
        foreach ($expenses->groupBy(fn (RentalExpense $expense) => $expense->currency?->code ?? '') as $code => $group) {
            $totals[$code] = $this->math->roundToCurrency(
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
