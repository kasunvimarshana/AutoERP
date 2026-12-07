<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Tenant\Models\TenantModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RunningChart;

final class VehicleProfitabilityReportService
{
    private const COSTS = ['owner_lease_cost', 'fuel_cost', 'maintenance_cost', 'toll_cost', 'other_cost'];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalCalendar $calendar,
        private readonly RentalReportDocuments $documents,
        private readonly RentalReportDistance $distance,
        private readonly RentalFleetCoverage $coverage,
    ) {}

    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $startDate = $params['start_date'];
        $endDate = $params['end_date'];
        $timezone = $this->calendar->timezone($context);
        $start = CarbonImmutable::parse($startDate, $timezone);
        $end = CarbonImmutable::parse($endDate, $timezone)->addDay();
        $ownership = $params['ownership_type'] ?? 'all';
        $selectedVehicle = isset($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;

        $vehicles = Vehicle::query()->withTrashed()->forTenant($context->tenantId, $context->organizationUnitId)
            ->when($selectedVehicle !== null, fn (Builder $q) => $q->whereKey($selectedVehicle))
            ->with(['make:id,name', 'model:id,name'])->orderBy('vehicle_number')->get()->keyBy('id');

        $company = $this->coverage->company($context->tenantId, $start, $end)
            ->whereIn('vehicle_id', $vehicles->modelKeys())->pluck('vehicle_id')->flip();
        $leased = $this->coverage->leases($context->tenantId, $context->organizationUnitId, $startDate, $endDate)
            ->whereIn('vehicle_id', $vehicles->modelKeys())->pluck('vehicle_id')->flip();

        $vehicles = $vehicles->filter(fn (Vehicle $vehicle): bool => match ($ownership) {
            'company' => $company->has($vehicle->id) && ! $leased->has($vehicle->id),
            'owner_leased' => $leased->has($vehicle->id),
            default => true,
        });

        $amounts = [];
        $unattributed = [];
        $query = $this->documents->inPeriod($this->documents->posted($context), 'invoice_date', $startDate, $endDate);
        foreach ($this->documents->rows($context, $query) as $document) {
            $vehicleId = $document['vehicle']['id'] ?? null;
            $customer = $document['direction'] === InvoiceDirection::Outbound->value;
            $field = $customer ? 'customer_revenue' : 'owner_lease_cost';
            $amount = $document['net_before_withholding'];
            if ($vehicleId === null || ! $vehicles->has($vehicleId)) {
                if ($selectedVehicle === null && $ownership === 'all') {
                    $this->record($unattributed, $document['currency_code'], $document['precision'], $field, $amount);
                }
            } else {
                $amounts[$vehicleId] ??= [];
                $this->record($amounts[$vehicleId], $document['currency_code'], $document['precision'], $field, $amount);
            }
        }

        $expenses = $this->documents->inPeriod(RentalExpense::query()->forContext($context->tenantId, $context->organizationUnitId), 'expense_date', $startDate, $endDate)
            ->whereIn('vehicle_id', $vehicles->modelKeys())
            ->whereIn('status', [RentalExpenseStatus::Approved, RentalExpenseStatus::Allocated])
            ->with('currency');
        foreach ($expenses->lazyById(200) as $expense) {
            $field = match ($expense->expense_type) {
                RentalExpenseType::Fuel => 'fuel_cost',
                RentalExpenseType::Maintenance => 'maintenance_cost',
                RentalExpenseType::Toll => 'toll_cost',
                default => 'other_cost',
            };
            $amounts[$expense->vehicle_id] ??= [];
            $this->record($amounts[$expense->vehicle_id], $expense->currency_code_snapshot ?: ($expense->currency?->code ?? ''), $expense->currency?->decimal_places ?? 2, $field, $expense->gross_amount);
        }

        $charts = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('starts_at', '>=', OperationalTime::database($start))
            ->where('starts_at', '<', OperationalTime::database($end))
            ->where('status', RunningChartStatus::Finalized)
            ->withWhereHas('vehicleUse', fn (Builder|BelongsTo $q) => $q->whereIn('vehicle_id', $vehicles->modelKeys()))
            ->orderBy('id')->get()->groupBy('vehicleUse.vehicle_id');

        $rows = [];
        foreach ($vehicles as $vehicle) {
            $money = $amounts[$vehicle->id] ?? [];
            $distance = $this->distance->total($charts->get($vehicle->id, collect()));
            $hasCoverage = $company->has($vehicle->id) || $leased->has($vehicle->id);
            if ((! $hasCoverage || $vehicle->trashed()) && $money === [] && $this->math->isZero($distance, RentalReportDistance::SCALE)) {
                continue;
            }
            $rows[] = [
                'vehicle_id' => $vehicle->id,
                'vehicle_number' => $vehicle->registration_number ?? $vehicle->vehicle_number,
                'vehicle_make_model' => trim(($vehicle->make?->name ?? '').' '.($vehicle->model?->name ?? '')),
                'ownership_type' => $leased->has($vehicle->id) ? 'Owner Leased' : ($hasCoverage ? 'Company Owned' : 'Supply unverified'),
                'distance_km' => $this->documents->display($distance, 3),
                'by_currency' => array_values(array_map(fn (array $bucket) => $this->metrics($bucket, $distance), $money)),
            ];
        }

        $distance = $this->math->sum(array_column($rows, 'distance_km'), RentalReportDistance::SCALE);
        $fields = ['customer_revenue', ...self::COSTS];
        $totals = $this->documents->totals(array_merge(...array_column($rows, 'by_currency')), $fields);

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
                'report_title' => 'Fleet Vehicle Profitability',
                'duration' => $startDate.' to '.$endDate,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'report_date' => $this->calendar->today($context)->format('d/m/Y'),
            ],
            'summary' => [
                'total_vehicles_evaluated' => count($rows),
                'fleet_total_distance_km' => $this->documents->display($distance, 3),
                'by_currency' => array_map(fn (array $bucket) => $this->metrics($bucket, $distance), $totals),
                'unattributed_by_currency' => array_values(array_map(fn (array $bucket) => $this->metrics($bucket, null), $unattributed)),
            ],
            'rows' => $rows,
        ];
    }

    private function record(array &$buckets, string $code, int $precision, string $field, string $amount): void
    {
        $buckets[$code] ??= ['currency_code' => $code, 'precision' => $precision]
            + array_fill_keys(['customer_revenue', ...self::COSTS], '0.000000');
        $buckets[$code][$field] = $this->math->add($buckets[$code][$field], $amount);
    }

    private function metrics(array $bucket, ?string $distance): array
    {
        $revenue = $bucket['customer_revenue'];
        $cost = $this->math->sum(array_intersect_key($bucket, array_flip(self::COSTS)));
        $margin = $this->math->sub($revenue, $cost);
        $hasDistance = $distance !== null && $this->math->isPositive($distance, RentalReportDistance::SCALE);
        $precision = $bucket['precision'];

        return $bucket + [
            'total_direct_costs' => $cost,
            'gross_margin' => $margin,
            'margin_percentage' => $this->math->isPositive($revenue) ? $this->math->round($this->math->div($this->math->mul($margin, '100'), $revenue), 1) : null,
            'revenue_per_km' => $hasDistance ? $this->math->roundToCurrency($this->math->div($revenue, $distance, $precision + 1), $precision) : null,
            'cost_per_km' => $hasDistance ? $this->math->roundToCurrency($this->math->div($cost, $distance, $precision + 1), $precision) : null,
        ];
    }
}
