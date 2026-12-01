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
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceAdjustment;
use Modules\Invoice\Models\InvoiceLine;
use Modules\Invoice\Services\InvoiceBalanceService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Models\PaymentAllocation;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalBillingDocumentService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly UserAccessResolver $access,
        private readonly RentalCalendar $calendar,
        private readonly RentalAuthorization $authorization,
        private readonly InvoiceStatusService $statusService,
        private readonly InvoiceBalanceService $balanceService,
        private readonly TwoStageInvoicingService $invoicingService,
        private readonly OwnerSettlementBillingService $ownerSettlementBillingService,
        private readonly ?TimezoneResolverInterface $timezoneResolver = null,
    ) {}

    /**
     * Build base query strictly scoped to tenant and rental operations.
     */
    public function baseRentalInvoiceQuery(AgreementContext $context): Builder
    {
        return $this->rentalInvoices->forContext($context);
    }

    public function listDocuments(AgreementContext $context, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $direction = $filters['direction'] ?? null;
        $query = $this->baseRentalInvoiceQuery($context)
            ->whereIn('direction', $this->visibleDirections($context, $direction));

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('invoice_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('invoice_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['party_id'])) {
            $query->where('party_id', (int) $filters['party_id']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function (Builder $cq) use ($search): void {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    })
                    ->orWhereHas('supplier', function (Builder $sq) use ($search): void {
                        $sq->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    })
                    ->orWhereHas('sources', function (Builder $sq) use ($search): void {
                        $sq->where('source_document_number', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($filters['agreement_id'])) {
            $agreementId = (int) $filters['agreement_id'];
            $query->where(function (Builder $invoices) use ($context, $direction, $agreementId): void {
                $invoices->whereIn('invoices.id', []);
                foreach ($this->visibleDirections($context, $direction) as $visibleDirection) {
                    $model = $visibleDirection === InvoiceDirection::Outbound->value ? CustomerAgreement::class : OwnerAgreement::class;
                    $agreement = $model::query()->forContext($context->tenantId, $context->organizationUnitId)->find($agreementId);
                    if ($agreement !== null) {
                        $invoices->orWhereIn('invoices.id', $this->rentalInvoices->forAgreement($context, $agreement)->select('invoices.id'));
                    }
                }
            });
        }

        if (! empty($filters['balance_status'])) {
            $today = $this->timezoneResolver !== null
                ? $this->timezoneResolver->todayDateString($context->tenantId, $context->organizationUnitId)
                : CarbonImmutable::now()->toDateString();
            $query->whereIn('status', $this->statusService->settlementStatuses())
                ->where('invoice_type', '!=', InvoiceType::Credit);
            match ($filters['balance_status']) {
                'paid' => $query->where('balance_due', '<=', 0),
                'unpaid', 'partially_paid' => $query->where('balance_due', '>', 0)
                    ->where('status', $filters['balance_status'] === 'unpaid' ? InvoiceStatus::Posted : InvoiceStatus::PartiallyPaid)
                    ->where(function (Builder $b) use ($today): void {
                        $b->whereNull('due_date')->orWhereDate('due_date', '>=', $today);
                    }),
                'overdue' => $query->where('balance_due', '>', 0)->whereDate('due_date', '<', $today),
                default => null,
            };
        }

        $query->with([
            'customer',
            'supplier',
            'currency',
            'balance',
            'adjustments',
            'sources',
        ])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        $paginated = $query->paginate($perPage);

        $contexts = $this->bulkLoadRentalContexts($context, $paginated->getCollection());

        return $paginated->through(function (Invoice $invoice) use ($contexts): array {
            return $this->formatDocumentItem($invoice, $contexts[$invoice->id] ?? null);
        });
    }

    public function getSummary(AgreementContext $context): array
    {
        $directions = $this->visibleDirections($context);
        $today = $this->timezoneResolver?->todayDateString($context->tenantId, $context->organizationUnitId)
            ?? CarbonImmutable::now()->toDateString();

        $outbound = [
            'total_invoiced' => '0.000000',
            'total_collected' => '0.000000',
        ];
        $inbound = [
            'total_gross_billed' => '0.000000',
            'total_wht_withheld' => '0.000000',
            'total_net_paid' => '0.000000',
        ];
        $defaults = [
            'total_outstanding' => '0.000000',
            'overdue_amount' => '0.000000',
            'draft_amount' => '0.000000',
        ];
        $byCurrency = [];
        $counts = [];
        $settlementStatuses = $this->statusService->settlementStatuses();

        $invoices = $this->baseRentalInvoiceQuery($context)
            ->whereIn('direction', $directions)
            ->where('invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('status', [...$settlementStatuses, InvoiceStatus::Draft, InvoiceStatus::Approved])
            ->with(['currency', 'balance', 'adjustments'])
            ->lazyById(250, 'invoices.id', 'id');

        foreach ($invoices as $invoice) {
            $side = $invoice->direction->value;
            $code = $invoice->currency_code_snapshot ?? $invoice->currency?->code;
            $currencyKey = $invoice->currency_id ?? $code ?? '';
            $bucket = &$byCurrency[$side][$currencyKey];
            $bucket ??= ['currency_code' => $code] + ($side === InvoiceDirection::Outbound->value ? $outbound : $inbound) + $defaults;
            $remaining = (string) ($invoice->balance?->remaining_amount ?? $invoice->balance_due);
            if (! in_array($invoice->status->value, $settlementStatuses, true)) {
                $counts[$side]['draft_count'] = ($counts[$side]['draft_count'] ?? 0) + 1;
                $bucket['draft_amount'] = $this->math->add($bucket['draft_amount'], $remaining);
                unset($bucket);

                continue;
            }

            $paid = (string) ($invoice->balance?->paid_amount ?? $invoice->paid_total);
            if ($side === InvoiceDirection::Outbound->value) {
                $bucket['total_invoiced'] = $this->math->add($bucket['total_invoiced'], (string) $invoice->grand_total);
                $bucket['total_collected'] = $this->math->add($bucket['total_collected'], $paid);
            } else {
                $bucket['total_gross_billed'] = $this->math->add($bucket['total_gross_billed'], (string) $invoice->subtotal);
                $bucket['total_net_paid'] = $this->math->add($bucket['total_net_paid'], $paid);
                $withheld = $this->math->sum($invoice->adjustments->where('adjustment_type', AdjustmentType::Withholding)->pluck('amount'));
                $bucket['total_wht_withheld'] = $this->math->add($bucket['total_wht_withheld'], $withheld);
            }

            $bucket['total_outstanding'] = $this->math->add($bucket['total_outstanding'], $remaining);
            if ($invoice->due_date !== null && $invoice->due_date->toDateString() < $today && $this->math->isPositive($remaining)) {
                $counts[$side]['overdue_count'] = ($counts[$side]['overdue_count'] ?? 0) + 1;
                $bucket['overdue_amount'] = $this->math->add($bucket['overdue_amount'], $remaining);
            }
            unset($bucket);
        }

        return [
            'customer_ar' => $this->currencySummary($outbound + $defaults, $byCurrency['outbound'] ?? [], $counts['outbound'] ?? []),
            'owner_ap' => $this->currencySummary($inbound + $defaults, $byCurrency['inbound'] ?? [], $counts['inbound'] ?? []),
        ];
    }

    private function currencySummary(array $defaults, array $buckets, array $counts): array
    {
        $buckets = array_values($buckets);
        usort($buckets, static fn (array $a, array $b): int => $a['currency_code'] <=> $b['currency_code']);
        $totals = match (count($buckets)) {
            0 => $defaults,
            1 => array_intersect_key($buckets[0], $defaults),
            default => array_fill_keys(array_keys($defaults), null),
        };

        return $totals + $counts + [
            'draft_count' => 0,
            'overdue_count' => 0,
            'by_currency' => $buckets,
        ];
    }

    public function getDocumentDetail(AgreementContext $context, int $invoiceId): array
    {
        $invoice = $this->baseRentalInvoiceQuery($context)
            ->with([
                'customer',
                'supplier',
                'currency',
                'balance',
                'lines',
                'adjustments',
                'sources',
            ])
            ->findOrFail($invoiceId);

        $this->visibleDirections($context, $invoice->direction->value);

        $contexts = $this->bulkLoadRentalContexts($context, collect([$invoice]));
        $rentalContext = $contexts[$invoice->id] ?? null;

        $allocations = PaymentAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('invoice_id', $invoice->id)
            ->whereHas('payment', fn (Builder $payment) => $payment
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('party_type', $invoice->party_type)
                ->where('party_id', $invoice->party_id)
                ->where('direction', $invoice->direction === InvoiceDirection::Outbound ? PaymentDirection::Inbound : PaymentDirection::Outbound))
            ->with(['payment.lines'])
            ->orderByDesc('allocation_date')
            ->orderByDesc('id')
            ->get();

        $payments = $allocations->map(function (PaymentAllocation $alloc): array {
            $payment = $alloc->payment;
            $firstLine = $payment?->lines?->first();

            return [
                'id' => $alloc->id,
                'payment_id' => $alloc->payment_id,
                'payment_number' => $payment?->payment_number ?? ('#'.$alloc->payment_id),
                'payment_date' => $alloc->allocation_date?->toDateString() ?? $payment?->payment_date?->toDateString(),
                'method_name' => $firstLine?->payment_method_name_snapshot ?? 'Payment',
                'reference' => $firstLine?->reference_number ?? $firstLine?->instrument_number ?? '-',
                'allocated_amount' => (string) $alloc->allocated_amount,
                'realized_at' => $alloc->realized_at?->toIso8601String(),
                'status' => $alloc->status instanceof AllocationStatus ? $alloc->status->value : (string) $alloc->status,
                'receipt_url' => $alloc->payment_id ? "/api/v1/payments/{$alloc->payment_id}/receipt" : null,
            ];
        })->values()->all();

        $status = $invoice->status instanceof InvoiceStatus ? $invoice->status : InvoiceStatus::from((string) $invoice->status);
        $isDraft = $status === InvoiceStatus::Draft;
        $isUnposted = in_array($status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);
        $balanceDue = (string) ($invoice->balance_due ?? $invoice->balance?->remaining_amount ?? '0.000000');
        $hasOpenBalance = $this->math->compare($balanceDue, '0.000000') > 0;
        $isPosted = in_array($status, [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid], true);
        $canRecordPayment = $isPosted && $hasOpenBalance && $invoice->invoice_type !== InvoiceType::Credit
            && isset($rentalContext['agreement']['id']);
        foreach ([PaymentPermission::PAYMENTS_CREATE, PaymentPermission::PAYMENTS_SUBMIT, PaymentPermission::PAYMENTS_APPROVE, PaymentPermission::PAYMENTS_POST, PaymentPermission::PAYMENTS_ALLOCATE, PaymentPermission::METHODS_VIEW] as $permission) {
            $canRecordPayment = $canRecordPayment && $this->access->can($context->actorId, $context->tenantId, $permission);
        }

        $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
        $canBill = false;
        try {
            $this->authorization->assertBilling($context, $kind);
            $canBill = true;
        } catch (AuthorizationException) {
            $canBill = false;
        }

        $lines = $invoice->lines->map(fn (InvoiceLine $line): array => [
            'id' => $line->id,
            'line_number' => (int) $line->line_number,
            'description' => $line->description,
            'formula' => $line->metadata['rental_formula'] ?? null,
            'generated_amount' => $line->metadata['rental_original_amount'] ?? null,
            'override_reason' => $line->metadata['rental_override_reason'] ?? null,
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'discount_amount' => (string) ($line->discount_amount ?? '0.000000'),
            'subtotal' => $this->math->mul($line->quantity, $line->unit_price),
            'tax_total' => (string) $line->tax_amount,
            'grand_total' => (string) $line->line_total,
            'charge_amount' => (string) $line->charge_amount,
            'deductions' => $line->metadata['rental_line_deductions'] ?? [],
            'line_type' => $line->line_type instanceof InvoiceLineType ? $line->line_type->value : (string) $line->line_type,
        ])->values()->all();

        $adjustments = $invoice->adjustments->map(fn (InvoiceAdjustment $adj): array => [
            'id' => $adj->id,
            'name' => $adj->name,
            'adjustment_type' => $adj->adjustment_type instanceof AdjustmentType ? $adj->adjustment_type->value : (string) $adj->adjustment_type,
            'effect' => $adj->effect instanceof AdjustmentEffect ? $adj->effect->value : (string) $adj->effect,
            'amount' => (string) $adj->amount,
            'rate_snapshot' => $adj->rate_snapshot !== null ? (string) $adj->rate_snapshot : null,
        ])->values()->all();

        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where(function (Builder $b) use ($invoice): void {
                $b->where('initial_invoice_id', $invoice->id)
                    ->orWhere('supplementary_invoice_id', $invoice->id)
                    ->orWhere('final_invoice_id', $invoice->id);
            })
            ->with(['charts.runningChart', 'charts.vehicle', 'items'])
            ->first();

        if ($cycle === null) {
            foreach ($invoice->sources as $source) {
                if (str_starts_with((string) $source->source_type, 'vehicle_rental_billing_cycle')) {
                    $cycle = BillingCycle::query()
                        ->forContext($context->tenantId, $context->organizationUnitId)
                        ->where('id', (int) $source->source_id)
                        ->with(['charts.runningChart', 'charts.vehicle', 'items'])
                        ->first();
                    if ($cycle !== null) {
                        break;
                    }
                }
            }
        }

        $telematics = null;
        if ($cycle !== null && $cycle->charts->isNotEmpty()) {
            $totKm = '0.000000';
            $normMin = 0;
            $doubMin = 0;
            $tripMin = 0;
            $nightOuts = 0;
            $teleVehicles = [];
            $teleDrivers = [];

            foreach ($cycle->charts as $c) {
                $totKm = $this->math->add($totKm, (string) ($c->commercial_km ?? '0.000000'), 6);
                $normMin += (int) ($c->normal_ot_minutes ?? 0);
                $doubMin += (int) ($c->double_ot_minutes ?? 0);
                $tripMin += (int) ($c->triple_ot_minutes ?? 0);
                $nightOuts += (int) ($c->night_outs ?? 0);
                $vNo = $c->vehicle?->registration_number ?? $c->vehicle?->vehicle_number;
                if ($vNo) {
                    $teleVehicles[] = $vNo;
                }
                if ($c->driver_name_snapshot) {
                    $teleDrivers[] = $c->driver_name_snapshot;
                }
            }

            $telematics = [
                'has_charts' => true,
                'trips_count' => $cycle->charts->count(),
                'commercial_km' => $totKm,
                'normal_ot_hours' => $this->math->div((string) $normMin, '60', 2),
                'double_ot_hours' => $this->math->div((string) $doubMin, '60', 2),
                'triple_ot_hours' => $this->math->div((string) $tripMin, '60', 2),
                'night_outs' => $nightOuts,
                'vehicles' => array_values(array_unique($teleVehicles)),
                'drivers' => array_values(array_unique($teleDrivers)),
            ];
        }

        if ($telematics === null && $rentalContext && ! empty($rentalContext['agreement']['id'])) {
            $agrId = (int) $rentalContext['agreement']['id'];
            $isCust = ($rentalContext['agreement']['kind'] ?? '') === 'customer';
            $timezone = $this->calendar->timezone($context);
            $pStart = OperationalTime::database(CarbonImmutable::parse(($invoice->supply_period_start ?? $invoice->invoice_date)->toDateString(), $timezone));
            $pEnd = OperationalTime::database(CarbonImmutable::parse(($invoice->supply_period_end ?? $invoice->invoice_date)->toDateString(), $timezone)->addDay());

            $chartsQuery = RunningChart::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('status', RunningChartStatus::Finalized)
                ->where('starts_at', '<', $pEnd)
                ->where('ends_at', '>', $pStart);

            if ($isCust) {
                $chartsQuery->whereHas('vehicleUse', fn ($q) => $q->where('customer_agreement_id', $agrId))
                    ->whereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value]);
            } else {
                $chartsQuery->whereHas('vehicleUse', fn ($q) => $q->where('owner_agreement_id', $agrId))
                    ->whereIn('entry_type', [RunningChartEntryType::Owner->value, RunningChartEntryType::Combined->value]);
            }

            $charts = $chartsQuery->with(['vehicleUse.vehicle'])->get();
            if ($charts->isNotEmpty()) {
                $totKm = '0.000000';
                $normMin = 0;
                $doubMin = 0;
                $tripMin = 0;
                $nightOuts = 0;
                $teleVehicles = [];
                $teleDrivers = [];

                foreach ($charts as $c) {
                    $totKm = $this->math->add($totKm, (string) ($c->commercial_km ?? '0.000000'), 6);
                    $normMin += (int) ($c->normal_ot_minutes ?? 0);
                    $doubMin += (int) ($c->double_ot_minutes ?? 0);
                    $tripMin += (int) ($c->triple_ot_minutes ?? 0);
                    $nightOuts += (int) ($c->night_outs ?? 0);
                    $vNo = $c->vehicleUse?->vehicle?->registration_number ?? $c->vehicleUse?->vehicle?->vehicle_number;
                    if ($vNo) {
                        $teleVehicles[] = $vNo;
                    }
                    if ($c->driver_name_snapshot) {
                        $teleDrivers[] = $c->driver_name_snapshot;
                    }
                }

                $telematics = [
                    'has_charts' => true,
                    'trips_count' => $charts->count(),
                    'commercial_km' => $totKm,
                    'normal_ot_hours' => $this->math->div((string) $normMin, '60', 2),
                    'double_ot_hours' => $this->math->div((string) $doubMin, '60', 2),
                    'triple_ot_hours' => $this->math->div((string) $tripMin, '60', 2),
                    'night_outs' => $nightOuts,
                    'vehicles' => array_values(array_unique($teleVehicles)),
                    'drivers' => array_values(array_unique($teleDrivers)),
                ];
            }
        }

        $whtAmount = '0.000000';
        $maintenanceAmount = '0.000000';
        foreach ($invoice->adjustments as $adj) {
            $adjType = $adj->adjustment_type instanceof AdjustmentType ? $adj->adjustment_type->value : (string) $adj->adjustment_type;
            if ($adjType === AdjustmentType::Withholding->value || $adjType === 'withholding') {
                $whtAmount = $this->math->add($whtAmount, (string) $adj->amount);
            } elseif ($adjType === AdjustmentType::Discount->value || $adjType === 'discount') {
                $maintenanceAmount = $this->math->add($maintenanceAmount, (string) $adj->amount);
            }
        }

        // Categorize line items if billing cycle is absent
        $lineBaseRent = '0.000000';
        $lineDriver = '0.000000';
        $lineExcessKm = '0.000000';
        $lineOvertime = '0.000000';
        $lineNightOut = '0.000000';
        $lineTolls = '0.000000';
        $lineAdditions = '0.000000';
        $lineDeductions = '0.000000';
        $hasCategorizedLines = false;

        if ($cycle === null) {
            foreach ($invoice->lines as $line) {
                $desc = strtolower((string) ($line->description ?? ''));
                $lineAmt = $this->math->sub($line->line_total, $line->tax_amount);
                if (str_contains($desc, 'base') || str_contains($desc, 'lease rent')) {
                    $lineBaseRent = $this->math->add($lineBaseRent, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'driver services') || str_contains($desc, 'driver allowance') || str_contains($desc, 'driver salary') || str_contains($desc, 'driver rate')) {
                    $lineDriver = $this->math->add($lineDriver, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'excess mileage') || str_contains($desc, 'excess km')) {
                    $lineExcessKm = $this->math->add($lineExcessKm, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'overtime') || str_contains($desc, ' ot') || str_ends_with($desc, 'ot') || str_contains($desc, '1.5x') || str_contains($desc, '2.0x') || str_contains($desc, '3.0x')) {
                    $lineOvertime = $this->math->add($lineOvertime, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'night-out') || str_contains($desc, 'night out')) {
                    $lineNightOut = $this->math->add($lineNightOut, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'toll') || str_contains($desc, 'highway') || str_contains($desc, 'parking')) {
                    $lineTolls = $this->math->add($lineTolls, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'addition') || str_contains($desc, 'surcharge') || str_contains($desc, 'debit note')) {
                    $lineAdditions = $this->math->add($lineAdditions, $lineAmt, 6);
                    $hasCategorizedLines = true;
                } elseif (str_contains($desc, 'discount') || str_contains($desc, 'credit note') || str_contains($desc, 'rebate') || str_contains($desc, 'deduction')) {
                    $lineDeductions = $this->math->add($lineDeductions, $lineAmt, 6);
                    $hasCategorizedLines = true;
                }
            }
        }

        $baseRentAmount = $cycle !== null
            ? (string) $cycle->base_rent_amount
            : ($hasCategorizedLines ? $lineBaseRent : (string) $invoice->subtotal);

        $driverAmount = $cycle !== null
            ? $this->math->sum($cycle->items
                ->filter(fn ($it) => in_array($it->category, [BillingCycleItemCategory::DriverSalary, BillingCycleItemCategory::DriverAllowance], true))
                ->pluck('amount'))
            : $lineDriver;

        $excessKmAmount = $cycle !== null ? (string) $cycle->excess_km_amount : $lineExcessKm;
        $overtimeAmount = $cycle !== null ? (string) $cycle->overtime_amount : $lineOvertime;
        $nightOutAmount = $cycle !== null ? (string) $cycle->night_out_amount : $lineNightOut;
        $tollsAmount = $cycle !== null ? (string) $cycle->tolls_amount : $lineTolls;
        $rawAdditions = $cycle !== null ? (string) $cycle->additions_amount : $lineAdditions;
        $additionsAmount = ($cycle !== null && $this->math->compare($rawAdditions, $driverAmount) >= 0)
            ? $this->math->sub($rawAdditions, $driverAmount, 6)
            : $rawAdditions;
        $deductionsAmount = $cycle !== null
            ? (string) $cycle->deductions_amount
            : ($hasCategorizedLines && $this->math->compare($lineDeductions, '0.000000') > 0 ? $lineDeductions : (string) ($invoice->discount_total ?? '0.000000'));

        $financialBreakdown = [
            'base_rent_amount' => $baseRentAmount,
            'driver_amount' => $driverAmount,
            'excess_km_amount' => $excessKmAmount,
            'overtime_amount' => $overtimeAmount,
            'night_out_amount' => $nightOutAmount,
            'tolls_amount' => $tollsAmount,
            'additions_amount' => $additionsAmount,
            'deductions_amount' => $deductionsAmount,
            'net_subtotal' => (string) $invoice->subtotal,
            'tax_amount' => (string) $invoice->tax_total,
            'wht_withheld' => $whtAmount,
            'maintenance_deductions' => $maintenanceAmount,
            'grand_total' => (string) $invoice->grand_total,
            'paid_total' => (string) ($invoice->paid_total ?? $invoice->balance?->paid_amount ?? '0.000000'),
            'balance_due' => $balanceDue,
        ];

        $baseItem = $this->formatDocumentItem($invoice, $rentalContext);

        return array_merge($baseItem, [
            'lines' => $lines,
            'adjustments' => $adjustments,
            'payments' => $payments,
            'telematics' => $telematics,
            'financial_breakdown' => $financialBreakdown,
            'statement_url' => "/api/v1/vehicle-rental/billing/documents/{$invoice->id}/statement",
            'print_url' => "/api/v1/invoices/{$invoice->id}/print",
            'pdf_url' => "/api/v1/invoices/{$invoice->id}/pdf",
            'notes' => $invoice->notes,
            'cancellation_reason' => $invoice->cancellation_reason,
            'can_cancel' => $isUnposted && $canBill,
            'can_edit' => $isDraft && $canBill,
            'can_record_payment' => $canRecordPayment,
            'can_review_invoice' => $this->access->can($context->actorId, $context->tenantId, InvoicePermission::VIEW),
            'can_print' => true,
        ]);
    }

    public function getStatementData(AgreementContext $context, int $invoiceId): array
    {
        $invoice = $this->baseRentalInvoiceQuery($context)
            ->with([
                'customer',
                'supplier',
                'currency',
                'balance',
                'lines',
                'adjustments',
                'sources',
                'documentSnapshot',
            ])
            ->findOrFail($invoiceId);

        $this->visibleDirections($context, $invoice->direction->value);

        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where(function (Builder $b) use ($invoice): void {
                $b->where('initial_invoice_id', $invoice->id)
                    ->orWhere('supplementary_invoice_id', $invoice->id)
                    ->orWhere('final_invoice_id', $invoice->id);
            })
            ->first();

        if ($cycle === null) {
            foreach ($invoice->sources as $source) {
                if (str_starts_with((string) $source->source_type, 'vehicle_rental_billing_cycle')) {
                    $cycle = BillingCycle::query()
                        ->forContext($context->tenantId, $context->organizationUnitId)
                        ->where('id', (int) $source->source_id)
                        ->first();
                    if ($cycle !== null) {
                        break;
                    }
                }
            }
        }

        if ($cycle !== null) {
            return app(TwoStageInvoicingService::class)->getCycleStatementData($context, $cycle->id);
        }

        $contexts = $this->bulkLoadRentalContexts($context, collect([$invoice]));
        $rentalContext = $contexts[$invoice->id] ?? [];
        $agreement = $rentalContext['agreement'] ?? null;
        $vehicle = $rentalContext['report_vehicle'] ?? null;
        $party = $invoice->direction === InvoiceDirection::Outbound ? $invoice->customer : $invoice->supplier;
        $currencyCode = $invoice->currency_code_snapshot ?? $invoice->currency?->code ?? '';
        $remaining = (string) ($invoice->balance?->remaining_amount ?? $invoice->balance_due);
        $posted = in_array($invoice->status->value, $this->statusService->settlementStatuses(), true);
        $unposted = in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);

        // Categorize lines for direct invoices
        $lineBaseRent = '0.000000';
        $lineDriver = '0.000000';
        $lineExcessKm = '0.000000';
        $lineOvertime = '0.000000';
        $lineNightOut = '0.000000';
        $lineTolls = '0.000000';
        $lineAdditions = '0.000000';
        $lineDeductions = '0.000000';

        foreach ($invoice->lines as $line) {
            $desc = strtolower((string) ($line->description ?? ''));
            $lineAmt = $this->math->sub($line->line_total, $line->tax_amount);
            if (preg_match('/^(?:stage [0-9]+ )?(?:base rent|vehicle hire)/', $desc) === 1 || in_array($line->source_line_type, [BaseChargeSource::Customer->value, BaseChargeSource::Owner->value], true)) {
                $lineBaseRent = $this->math->add($lineBaseRent, $lineAmt, 6);
            } elseif (str_contains($desc, 'excess mileage') || str_contains($desc, 'excess km')) {
                $lineExcessKm = $this->math->add($lineExcessKm, $lineAmt, 6);
            } elseif (str_contains($desc, 'overtime') || str_contains($desc, ' ot') || str_ends_with($desc, 'ot') || str_contains($desc, '1.5x') || str_contains($desc, '2.0x') || str_contains($desc, '3.0x')) {
                $lineOvertime = $this->math->add($lineOvertime, $lineAmt, 6);
            } elseif (str_contains($desc, 'night-out') || str_contains($desc, 'night out')) {
                $lineNightOut = $this->math->add($lineNightOut, $lineAmt, 6);
            } elseif (str_contains($desc, 'driver services') || str_contains($desc, 'driver allowance') || str_contains($desc, 'driver salary') || str_contains($desc, 'driver rate')) {
                $lineDriver = $this->math->add($lineDriver, $lineAmt, 6);
            } elseif (str_contains($desc, 'toll') || str_contains($desc, 'highway') || str_contains($desc, 'parking')) {
                $lineTolls = $this->math->add($lineTolls, $lineAmt, 6);
            } elseif (str_contains($desc, 'addition') || str_contains($desc, 'surcharge') || str_contains($desc, 'debit note')) {
                $lineAdditions = $this->math->add($lineAdditions, $lineAmt, 6);
            } elseif (str_contains($desc, 'discount') || str_contains($desc, 'rebate') || str_contains($desc, 'deduction')) {
                $lineDeductions = $this->math->add($lineDeductions, $this->math->abs($lineAmt));
            } else {
                $lineAdditions = $this->math->add($lineAdditions, $lineAmt);
            }
        }

        $baseRentAmount = $invoice->lines->isEmpty() ? (string) $invoice->subtotal : $lineBaseRent;
        $deductionsAmount = $this->math->add($lineDeductions, $this->math->sum($invoice->adjustments
            ->where('effect', AdjustmentEffect::Decrease)->pluck('amount')));

        return [
            'header' => [
                'company_name' => 'AutoERP Vehicle Rental Operations',
                'report_title' => $invoice->direction === InvoiceDirection::Outbound ? 'Customer Rental Billing Statement' : 'Lessor Settlement Financial Statement',
                'cycle_number' => $invoice->invoice_number,
                'as_of_date' => $this->calendar->today($context)->toDateString(),
                'status' => strtoupper($invoice->status instanceof InvoiceStatus ? $invoice->status->value : (string) $invoice->status),
                'mode' => 'Direct Settlement',
                'finalization_mode' => 'Direct',
            ],
            'agreement' => [
                'id' => $agreement['id'] ?? null,
                'reference' => $agreement['reference'] ?? '—',
                'starts_on' => $agreement['starts_on'] ?? '—',
                'ends_on' => $agreement['ends_on'] ?? 'Open-ended',
                'period_from' => $invoice->documentSnapshot?->supply_period_start?->format('d/m/Y') ?? $invoice->invoice_date?->format('d/m/Y'),
                'period_until' => $invoice->documentSnapshot?->supply_period_end?->format('d/m/Y') ?? $invoice->invoice_date?->format('d/m/Y'),
                'currency' => $currencyCode,
                'currency_precision' => $invoice->currency?->decimal_places ?? 2,
                'vehicle_number' => $vehicle['registration_number'] ?? null,
            ],
            'party' => [
                'name' => $invoice->party_name_snapshot ?: ($party?->display_name ?? $party?->name ?? 'Commercial Client'),
                'code' => $invoice->party_code_snapshot ?? $party?->code ?? $party?->customer_number ?? $party?->supplier_number ?? '—',
                'phone' => $invoice->party_phone_snapshot ?? $party?->phone ?? $party?->mobile ?? '—',
                'address' => $party?->billing_address ?? $party?->address ?? '—',
            ],
            'financials' => [
                'base_rent_amount' => $baseRentAmount,
                'driver_amount' => $lineDriver,
                'excess_km_amount' => $lineExcessKm,
                'overtime_amount' => $lineOvertime,
                'night_out_amount' => $lineNightOut,
                'tolls_amount' => $lineTolls,
                'additions_amount' => $lineAdditions,
                'deductions_amount' => $deductionsAmount,
                'net_subtotal' => (string) $invoice->subtotal,
                'tax_amount' => (string) $invoice->tax_total,
                'total_billed_amount' => (string) $invoice->grand_total,
                'total_paid_amount' => (string) ($invoice->paid_total ?? $invoice->balance?->paid_amount ?? '0.000000'),
                'unposted_amount' => $unposted ? $remaining : '0.000000',
                'balance_due' => $posted ? $remaining : '0.000000',
                'balance_label' => $invoice->invoice_type === InvoiceType::Credit ? 'Remaining credit' : 'Posted balance due',
            ],
            'invoices' => [
                'initial' => [
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date?->format('d/m/Y') ?? '—',
                    'total' => (string) $invoice->grand_total,
                    'paid' => (string) ($invoice->paid_total ?? $invoice->balance?->paid_amount ?? '0.000000'),
                    'status' => $invoice->status instanceof InvoiceStatus ? $invoice->status->value : (string) $invoice->status,
                ],
                'supplementary' => null,
                'final' => null,
            ],
            'vehicle_attributions' => [],
            'driver_attributions' => [],
            'charts' => [],
            'items' => $invoice->lines->map(fn (InvoiceLine $l) => [
                'id' => $l->id,
                'item_type' => 'charge',
                'category' => 'rental_service',
                'description' => $l->description,
                'quantity' => (string) $l->quantity,
                'unit_rate' => (string) $l->unit_price,
                'amount' => $l->line_total,
                'vehicle_id' => null,
                'vehicle_number' => null,
                'driver_employee_id' => null,
                'driver_name' => null,
            ])->all(),
            'reassignments' => [],
        ];
    }

    public function updateDocument(AgreementContext $context, int $invoiceId, array $data): array
    {
        return DB::transaction(function () use ($context, $invoiceId, $data): array {
            $invoice = $this->baseRentalInvoiceQuery($context)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);
            $this->statusService->assertEditable($invoice);

            $expectedVersion = (int) ($data['expected_version'] ?? 0);
            if ($expectedVersion !== (int) $invoice->row_version) {
                throw new ConflictHttpException('Invoice was changed by another request. Reload it before performing this action.');
            }

            if (array_key_exists('due_date', $data)) {
                if ($data['due_date'] !== null && $invoice->invoice_date !== null && (string) $data['due_date'] < $invoice->invoice_date->toDateString()) {
                    throw ValidationException::withMessages(['due_date' => ['Due date must be on or after the invoice date.']]);
                }
                $invoice->due_date = $data['due_date'];
            }
            if (array_key_exists('notes', $data)) {
                $invoice->notes = $data['notes'];
            }

            $invoice->row_version += 1;
            $invoice->save();

            return $this->getDocumentDetail($context, $invoice->id);
        });
    }

    public function cancelDocument(AgreementContext $context, int $invoiceId, int $expectedVersion, string $reason): array
    {
        return DB::transaction(function () use ($context, $invoiceId, $expectedVersion, $reason): array {
            $invoice = $this->baseRentalInvoiceQuery($context)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);

            $this->statusService->transitionIfVersion(
                invoice: $invoice,
                to: InvoiceStatus::Cancelled,
                expectedVersion: $expectedVersion,
                actorId: $context->actorId,
                reason: $reason,
            );

            $refreshed = $invoice->fresh(['balance', 'sources']);
            if ($refreshed->balance !== null) {
                $this->balanceService->cancel($refreshed);
            }

            // Void underlying base & usage charges if unposted invoice was cancelled via Billing Cockpit
            foreach ($refreshed->sources as $source) {
                $st = (string) $source->source_type;
                $sid = (int) $source->source_id;

                if ($st === BaseChargeSource::Customer->value) {
                    $charge = CustomerBaseCharge::query()
                        ->where('tenant_id', $context->tenantId)
                        ->where('id', $sid)
                        ->whereNull('voided_at')
                        ->lockForUpdate()
                        ->first();
                    if ($charge) {
                        $charge->forceFill([
                            'voided_at' => now(),
                            'voided_by' => $context->actorId,
                            'void_reason' => $reason,
                            'row_version' => $charge->row_version + 1,
                        ])->save();
                    }
                } elseif ($st === BaseChargeSource::Owner->value) {
                    $charge = OwnerBaseCharge::query()
                        ->where('tenant_id', $context->tenantId)
                        ->where('id', $sid)
                        ->whereNull('voided_at')
                        ->lockForUpdate()
                        ->first();
                    if ($charge) {
                        $charge->forceFill([
                            'voided_at' => now(),
                            'voided_by' => $context->actorId,
                            'void_reason' => $reason,
                            'row_version' => $charge->row_version + 1,
                        ])->save();
                    }
                } elseif ($st === UsageChargeSource::Customer->value) {
                    $charge = CustomerUsageCharge::query()
                        ->where('tenant_id', $context->tenantId)
                        ->where('id', $sid)
                        ->whereNull('voided_at')
                        ->lockForUpdate()
                        ->first();
                    if ($charge) {
                        $charge->forceFill([
                            'voided_at' => now(),
                            'voided_by' => $context->actorId,
                            'void_reason' => $reason,
                            'row_version' => $charge->row_version + 1,
                        ])->save();
                    }
                } elseif ($st === UsageChargeSource::Owner->value) {
                    $charge = OwnerUsageCharge::query()
                        ->where('tenant_id', $context->tenantId)
                        ->where('id', $sid)
                        ->whereNull('voided_at')
                        ->lockForUpdate()
                        ->first();
                    if ($charge) {
                        $charge->forceFill([
                            'voided_at' => now(),
                            'voided_by' => $context->actorId,
                            'void_reason' => $reason,
                            'row_version' => $charge->row_version + 1,
                        ])->save();
                    }
                }
            }

            return $this->getDocumentDetail($context, $invoice->id);
        });
    }

    /** @return list<string> */
    private function visibleDirections(AgreementContext $context, ?string $direction = null): array
    {
        if ($direction !== null && $direction !== '') {
            $this->authorization->assert($context, $direction === InvoiceDirection::Outbound->value ? AgreementKind::Customer : AgreementKind::Owner, false);

            return [$direction];
        }

        $visible = [];
        foreach ([InvoiceDirection::Outbound->value => AgreementKind::Customer, InvoiceDirection::Inbound->value => AgreementKind::Owner] as $value => $kind) {
            try {
                $this->authorization->assert($context, $kind, false);
                $visible[] = $value;
            } catch (AuthorizationException) {
                continue;
            }
        }

        if ($visible === []) {
            throw new AuthorizationException('This Rental action requires permission to view customer or owner agreements.');
        }

        return $visible;
    }

    private function formatDocumentItem(Invoice $invoice, ?array $context): array
    {
        $today = $this->timezoneResolver !== null
            ? $this->timezoneResolver->todayDateString((int) $invoice->tenant_id, $invoice->organization_unit_id === null ? null : (int) $invoice->organization_unit_id)
            : CarbonImmutable::now()->toDateString();
        $balanceDue = (string) ($invoice->balance_due ?? $invoice->balance?->remaining_amount ?? '0.000000');
        $paidTotal = (string) ($invoice->paid_total ?? $invoice->balance?->paid_amount ?? '0.000000');
        $grandTotal = (string) $invoice->grand_total;

        $status = $invoice->status instanceof InvoiceStatus ? $invoice->status : InvoiceStatus::from((string) $invoice->status);
        $direction = $invoice->direction instanceof InvoiceDirection ? $invoice->direction : InvoiceDirection::from((string) $invoice->direction);

        if (in_array($status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
            $balanceStatus = 'cancelled';
        } elseif (in_array($status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true)) {
            $balanceStatus = 'unposted';
        } elseif ($invoice->invoice_type === InvoiceType::Credit) {
            $balanceStatus = $this->math->isPositive($balanceDue) ? 'credit_available' : 'credit_applied';
        } elseif ($this->math->compare($balanceDue, '0.000000') <= 0) {
            $balanceStatus = 'paid';
        } elseif ($invoice->due_date !== null && $invoice->due_date->toDateString() < $today && $this->math->compare($balanceDue, '0.000000') > 0) {
            $balanceStatus = 'overdue';
        } elseif ($status === InvoiceStatus::PartiallyPaid) {
            $balanceStatus = 'partially_paid';
        } else {
            $balanceStatus = 'unpaid';
        }

        $whtAmount = '0.000000';
        $maintenanceAmount = '0.000000';
        if ($invoice->relationLoaded('adjustments')) {
            foreach ($invoice->adjustments as $adj) {
                $adjType = $adj->adjustment_type instanceof AdjustmentType ? $adj->adjustment_type->value : (string) $adj->adjustment_type;
                if ($adjType === AdjustmentType::Withholding->value || $adjType === 'withholding') {
                    $whtAmount = $this->math->add($whtAmount, (string) $adj->amount);
                } elseif ($adjType === AdjustmentType::Discount->value || $adjType === 'discount') {
                    $maintenanceAmount = $this->math->add($maintenanceAmount, (string) $adj->amount);
                }
            }
        }

        $grossAmount = (string) $invoice->subtotal;

        $partyName = '-';
        $partyCode = '-';
        $partyPhone = null;
        if ($direction === InvoiceDirection::Outbound && $invoice->customer) {
            $partyName = $invoice->customer->name;
            $partyCode = $invoice->customer->code ?? $invoice->customer->customer_number ?? '-';
            $partyPhone = $invoice->customer->phone ?? $invoice->customer->mobile;
        } elseif ($direction === InvoiceDirection::Inbound && $invoice->supplier) {
            $partyName = $invoice->supplier->name;
            $partyCode = $invoice->supplier->code ?? $invoice->supplier->supplier_number ?? '-';
            $partyPhone = $invoice->supplier->phone ?? $invoice->supplier->mobile;
        }

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_type' => $invoice->invoice_type instanceof InvoiceType ? $invoice->invoice_type->value : (string) $invoice->invoice_type,
            'direction' => $direction->value,
            'status' => $status->value,
            'balance_status' => $balanceStatus,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'currency' => [
                'id' => $invoice->currency_id,
                'code' => $invoice->currency_code_snapshot ?? $invoice->currency?->code ?? '',
                'symbol' => $invoice->currency?->symbol ?? '',
            ],
            'subtotal' => (string) $invoice->subtotal,
            'tax_total' => (string) $invoice->tax_total,
            'discount_total' => (string) $invoice->discount_total,
            'charge_total' => (string) $invoice->charge_total,
            'adjustment_total' => (string) $invoice->adjustment_total,
            'grand_total' => $grandTotal,
            'paid_total' => $paidTotal,
            'credit_total' => (string) ($invoice->credit_total ?? $invoice->balance?->credit_allocated_amount ?? '0.000000'),
            'balance_due' => $balanceDue,
            'wht_amount' => $whtAmount,
            'maintenance_deductions' => $maintenanceAmount,
            'gross_amount' => $grossAmount,
            'notes' => $invoice->notes,
            'party' => [
                'id' => $invoice->party_id,
                'type' => $invoice->party_type,
                'name' => $partyName,
                'code' => $partyCode,
                'phone' => $partyPhone,
            ],
            'agreement' => $context['agreement'] ?? null,
            'vehicle' => $context['vehicle'] ?? null,
            'driver_name' => $context['driver_name'] ?? null,
            'row_version' => (int) $invoice->row_version,
            'created_at' => $invoice->created_at?->toIso8601String(),
        ];
    }

    /**
     * Bulk resolves agreement, vehicle, and driver details for invoices without N+1 queries.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return array<int, array{agreement: ?array, vehicle: ?array, driver_name: ?string}>
     */
    public function bulkLoadRentalContexts(AgreementContext $context, Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $invoiceIds = $invoices->pluck('id')->all();

        // 1. Direct billing cycles linked to these invoices
        $billingCycles = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where(function (Builder $b) use ($invoiceIds): void {
                $b->whereIn('initial_invoice_id', $invoiceIds)
                    ->orWhereIn('supplementary_invoice_id', $invoiceIds)
                    ->orWhereIn('final_invoice_id', $invoiceIds);
            })
            ->with([
                'customerAgreement.party',
                'customerAgreement.vehicleUses.vehicle.make',
                'customerAgreement.vehicleUses.vehicle.model',
                'ownerAgreement.party',
                'ownerAgreement.vehicleUses.vehicle.make',
                'ownerAgreement.vehicleUses.vehicle.model',
                'items.vehicle.make',
                'items.vehicle.model',
                'items.driver',
                'charts.vehicle',
            ])
            ->get();

        $invoiceToCycle = [];
        foreach ($billingCycles as $cycle) {
            if ($cycle->initial_invoice_id) {
                $invoiceToCycle[$cycle->initial_invoice_id] = $cycle;
            }
            if ($cycle->supplementary_invoice_id) {
                $invoiceToCycle[$cycle->supplementary_invoice_id] = $cycle;
            }
            if ($cycle->final_invoice_id) {
                $invoiceToCycle[$cycle->final_invoice_id] = $cycle;
            }
        }

        // 2. Sources linked to cycles or agreements
        $cycleIds = [];
        $ownerAgreementIds = [];
        $customerBaseChargeIds = [];
        $ownerBaseChargeIds = [];
        $customerUsageChargeIds = [];
        $ownerUsageChargeIds = [];
        $agreementReferences = [];
        $adjustmentIds = [];
        $recoveryIds = [];

        foreach ($invoices as $inv) {
            foreach ($inv->sources as $source) {
                $st = (string) $source->source_type;
                $sid = (int) $source->source_id;
                if (str_starts_with($st, 'vehicle_rental_billing_cycle')) {
                    $cycleIds[] = $sid;
                } elseif ($st === 'vehicle_rental_owner_settlement') {
                    $ownerAgreementIds[] = $sid;
                } elseif ($st === BaseChargeSource::Customer->value) {
                    $customerBaseChargeIds[] = $sid;
                } elseif ($st === BaseChargeSource::Owner->value) {
                    $ownerBaseChargeIds[] = $sid;
                } elseif ($st === UsageChargeSource::Customer->value) {
                    $customerUsageChargeIds[] = $sid;
                } elseif ($st === UsageChargeSource::Owner->value) {
                    $ownerUsageChargeIds[] = $sid;
                } elseif ($st === RentalInvoiceQuery::ADJUSTMENT) {
                    $adjustmentIds[] = $sid;
                } elseif ($st === RentalInvoiceQuery::CUSTOMER_RECOVERY) {
                    $recoveryIds[] = $sid;
                }

                if ($source->source_document_number) {
                    $parts = explode('-', $source->source_document_number);
                    if (count($parts) >= 3) {
                        $agreementReferences[] = $parts[0].'-'.$parts[1].'-'.$parts[2];
                    }
                    $agreementReferences[] = $source->source_document_number;
                }
            }
        }

        if (! empty($cycleIds)) {
            $extraCycles = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', array_unique($cycleIds))
                ->with([
                    'customerAgreement.party',
                    'customerAgreement.vehicleUses.vehicle.make',
                    'customerAgreement.vehicleUses.vehicle.model',
                    'ownerAgreement.party',
                    'ownerAgreement.vehicleUses.vehicle.make',
                    'ownerAgreement.vehicleUses.vehicle.model',
                    'items.vehicle.make',
                    'items.vehicle.model',
                    'items.driver',
                    'charts.vehicle',
                ])
                ->get()
                ->keyBy('id');
        } else {
            $extraCycles = collect();
        }

        $chargeAgreements = [
            BaseChargeSource::Customer->value => CustomerBaseCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $customerBaseChargeIds)->pluck('agreement_id', 'id'),
            UsageChargeSource::Customer->value => CustomerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $customerUsageChargeIds)->pluck('agreement_id', 'id'),
            BaseChargeSource::Owner->value => OwnerBaseCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $ownerBaseChargeIds)->pluck('agreement_id', 'id'),
            UsageChargeSource::Owner->value => OwnerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $ownerUsageChargeIds)->pluck('agreement_id', 'id'),
        ];
        $adjustments = AgreementAdjustment::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($adjustmentIds)->get()->keyBy('id');
        $recoveries = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)->where('organization_unit_id', $context->organizationUnitId)
            ->whereKey($recoveryIds)->with('expense.vehicle')->get()->keyBy('id');
        $customerUsageVehicles = CustomerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($customerUsageChargeIds)->pluck('running_chart_id', 'id');
        $usageCharts = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($customerUsageVehicles->filter()->all())->with('vehicleUse.vehicle')->get()->keyBy('id');
        $allCustomerAgrIds = $chargeAgreements[BaseChargeSource::Customer->value]
            ->concat($chargeAgreements[UsageChargeSource::Customer->value])
            ->concat($adjustments->pluck('customer_agreement_id'))->concat($recoveries->pluck('target_customer_agreement_id'))->filter()->unique()->all();
        $allOwnerAgrIds = $chargeAgreements[BaseChargeSource::Owner->value]
            ->concat($chargeAgreements[UsageChargeSource::Owner->value])->concat($ownerAgreementIds)
            ->concat($adjustments->pluck('owner_agreement_id'))->filter()->unique()->all();
        $allAgreementRefs = array_unique(array_filter($agreementReferences));

        $customerAgreements = (! empty($allCustomerAgrIds) || ! empty($allAgreementRefs))
            ? CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where(function (Builder $b) use ($allCustomerAgrIds, $allAgreementRefs): void {
                    if (! empty($allCustomerAgrIds)) {
                        $b->whereIn('id', $allCustomerAgrIds);
                    }
                    if (! empty($allAgreementRefs)) {
                        $b->orWhereIn('reference', $allAgreementRefs);
                    }
                })
                ->with(['party', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
                ->get()
            : collect();

        $ownerAgreements = (! empty($allOwnerAgrIds) || ! empty($allAgreementRefs))
            ? OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where(function (Builder $b) use ($allOwnerAgrIds, $allAgreementRefs): void {
                    if (! empty($allOwnerAgrIds)) {
                        $b->whereIn('id', $allOwnerAgrIds);
                    }
                    if (! empty($allAgreementRefs)) {
                        $b->orWhereIn('reference', $allAgreementRefs);
                    }
                })
                ->with(['party', 'vehicle.make', 'vehicle.model', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
                ->get()
            : collect();

        $custAgrById = $customerAgreements->keyBy('id');
        $custAgrByRef = $customerAgreements->keyBy('reference');
        $ownAgrById = $ownerAgreements->keyBy('id');
        $ownAgrByRef = $ownerAgreements->keyBy('reference');

        $result = [];
        foreach ($invoices as $inv) {
            $agr = null;
            $veh = null;
            $drvName = null;
            $kind = $inv->direction === InvoiceDirection::Outbound ? 'customer' : 'owner';

            // Check if from direct cycle
            $cycle = $invoiceToCycle[$inv->id] ?? null;

            // Check from sources if not direct
            if ($cycle === null) {
                foreach ($inv->sources as $source) {
                    if (str_starts_with((string) $source->source_type, 'vehicle_rental_billing_cycle')) {
                        $cycle = $extraCycles->get((int) $source->source_id);
                        if ($cycle !== null) {
                            break;
                        }
                    }
                }
            }

            if ($cycle !== null) {
                $agr = $kind === 'customer' ? $cycle->customerAgreement : $cycle->ownerAgreement;
                if ($agr !== null && (int) $agr->party?->id !== (int) $inv->party_id) {
                    $agr = null;
                }

                $firstItem = $cycle->items->first();
                if ($firstItem?->vehicle) {
                    $veh = $firstItem->vehicle;
                }
                if ($firstItem?->driver) {
                    $drvName = $firstItem->driver->display_name ?? trim($firstItem->driver->first_name.' '.$firstItem->driver->last_name);
                }

                if (empty($drvName) && $cycle->relationLoaded('charts')) {
                    $chartDrivers = $cycle->charts->pluck('driver_name_snapshot')->filter()->unique()->values();
                    if ($chartDrivers->isNotEmpty()) {
                        $drvName = $chartDrivers->join(', ');
                    }
                }
                if ($veh === null && $cycle->relationLoaded('charts') && $cycle->charts->isNotEmpty()) {
                    $veh = $cycle->charts->first()?->vehicle;
                }
            }

            // If not found via cycle, look via sources or document numbers
            if ($agr === null) {
                foreach ($inv->sources as $source) {
                    $st = (string) $source->source_type;
                    $sid = (int) $source->source_id;

                    if ($st === 'vehicle_rental_owner_settlement') {
                        $agr = $ownAgrById->get($sid);
                    } elseif ($st === BaseChargeSource::Customer->value || $st === UsageChargeSource::Customer->value) {
                        $agr = $custAgrById->get($chargeAgreements[$st]->get($sid));
                    } elseif ($st === BaseChargeSource::Owner->value || $st === UsageChargeSource::Owner->value) {
                        $agr = $ownAgrById->get($chargeAgreements[$st]->get($sid));
                    } elseif ($st === RentalInvoiceQuery::ADJUSTMENT) {
                        $adjustment = $adjustments->get($sid);
                        $agr = $kind === 'customer' ? $custAgrById->get($adjustment?->customer_agreement_id) : $ownAgrById->get($adjustment?->owner_agreement_id);
                    } elseif ($st === RentalInvoiceQuery::CUSTOMER_RECOVERY) {
                        $agr = $custAgrById->get($recoveries->get($sid)?->target_customer_agreement_id);
                    }

                    if ($agr === null && $source->source_document_number) {
                        $docNum = $source->source_document_number;
                        $parts = explode('-', $docNum);
                        $prefixRef = count($parts) >= 3 ? $parts[0].'-'.$parts[1].'-'.$parts[2] : $docNum;
                        $agr = $kind === 'customer'
                            ? ($custAgrByRef->get($docNum) ?? $custAgrByRef->get($prefixRef))
                            : ($ownAgrByRef->get($docNum) ?? $ownAgrByRef->get($prefixRef));
                    }

                    if ($agr !== null && (int) $agr->party?->id === (int) $inv->party_id) {
                        break;
                    }
                    $agr = null;
                }
            }

            // Fallback vehicle from agreement vehicle or vehicle uses
            if ($veh === null && $agr !== null) {
                if ($agr instanceof OwnerAgreement && $agr->relationLoaded('vehicle') && $agr->vehicle !== null) {
                    $veh = $agr->vehicle;
                } elseif ($agr->relationLoaded('vehicleUses')) {
                    $veh = $agr->vehicleUses->first()?->vehicle;
                }
            }

            $reportVehicle = null;
            if ($agr instanceof OwnerAgreement) {
                $reportVehicle = $agr->vehicle;
            } elseif ($agr instanceof CustomerAgreement) {
                $explicitVehicles = collect();
                if ($cycle !== null && $cycle->customer_agreement_id === $agr->id) {
                    $explicitVehicles = $cycle->items->pluck('vehicle')->concat($cycle->charts->pluck('vehicle'));
                }
                foreach ($inv->sources as $source) {
                    if ($source->source_type === UsageChargeSource::Customer->value
                        && (int) $chargeAgreements[$source->source_type]->get($source->source_id) === $agr->id) {
                        $explicitVehicles->push($usageCharts->get($customerUsageVehicles->get($source->source_id))?->vehicleUse?->vehicle);
                    } elseif ($source->source_type === RentalInvoiceQuery::CUSTOMER_RECOVERY) {
                        $recovery = $recoveries->get($source->source_id);
                        if ($recovery?->target_customer_agreement_id === $agr->id) {
                            $explicitVehicles->push($recovery->expense?->vehicle);
                        }
                    }
                }
                $explicitVehicles = $explicitVehicles->filter()->unique('id')->values();
                $candidates = $explicitVehicles;
                if ($candidates->isEmpty() || $cycle !== null) {
                    $snapshot = $inv->relationLoaded('documentSnapshot') ? $inv->documentSnapshot : null;
                    $from = $snapshot?->supply_period_start ?? $cycle?->period_from;
                    $until = $snapshot?->supply_period_end ?? $cycle?->period_until;
                    $timezone = $this->calendar->timezone($context);
                    $start = $from === null ? null : CarbonImmutable::parse($from->toDateString(), $timezone);
                    $end = $until === null ? null : CarbonImmutable::parse($until->toDateString(), $timezone)->addDay();
                    $custodyVehicles = $agr->vehicleUses->filter(fn ($use) => $use->handed_over_at !== null
                        && ($end === null || $use->handed_over_at < $end)
                        && ($start === null || $use->returned_at === null || $use->returned_at > $start))
                        ->pluck('vehicle')->filter();
                    $candidates = $candidates->concat($custodyVehicles)->unique('id')->values();
                }
                if ($candidates->count() === 1) {
                    $reportVehicle = $candidates->first();
                }
            }

            $sourceDocNum = $inv->sources->first()?->source_document_number;

            $result[$inv->id] = [
                'agreement' => $agr !== null ? [
                    'id' => $agr->id,
                    'reference' => $agr->reference,
                    'party_name' => $agr->party_name_snapshot,
                    'party_code' => $agr->party_code_snapshot,
                    'kind' => $agr instanceof CustomerAgreement ? 'customer' : 'owner',
                    'status' => $agr->status?->value ?? (string) $agr->status,
                    'starts_on' => $agr->starts_on?->format('Y-m-d'),
                    'ends_on' => $agr->ends_on?->format('Y-m-d'),
                ] : ($sourceDocNum ? [
                    'id' => null,
                    'reference' => $sourceDocNum,
                    'kind' => $kind,
                    'status' => null,
                    'starts_on' => null,
                    'ends_on' => null,
                ] : null),
                'vehicle' => $veh !== null ? [
                    'id' => $veh->id,
                    'registration_number' => $veh->registration_number,
                    'make_model' => trim(($veh->make?->name ?? '').' '.($veh->model?->name ?? '')),
                ] : null,
                'report_vehicle' => $reportVehicle === null ? null : [
                    'id' => $reportVehicle->id,
                    'registration_number' => $reportVehicle->registration_number ?? $reportVehicle->vehicle_number,
                ],
                'driver_name' => $drvName,
            ];
        }

        return $result;
    }

    public function previewQuotation(AgreementContext $context, array $input): array
    {
        $this->authorization->assertBilling($context, AgreementKind::Customer);

        if (! empty($input['billing_cycle_id'])) {
            $cycle = BillingCycle::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereNotNull('customer_agreement_id')
                ->where('status', '!=', BillingCycleStatus::Cancelled)
                ->findOrFail((int) $input['billing_cycle_id'], ['id']);

            return $this->invoicingService->previewQuotationDocument($context, $cycle->id);
        }

        $agreementId = (int) ($input['customer_agreement_id'] ?? $input['agreement_id'] ?? 0);
        if ($agreementId <= 0) {
            throw ValidationException::withMessages(['agreement' => ['Specify either a billing cycle ID or a customer agreement ID.']]);
        }

        $periodFrom = $input['period_from'] ?? null;
        $periodUntil = $input['period_until'] ?? null;

        $agreement = CustomerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['party', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
            ->findOrFail($agreementId);

        $today = $this->calendar->today($context);
        $fromStr = (string) ($periodFrom ?? $agreement->starts_on?->toDateString() ?? $today->startOfMonth()->toDateString());
        $untilStr = (string) ($periodUntil ?? $today->toDateString());
        if ($untilStr < $fromStr) {
            throw ValidationException::withMessages(['period_until' => ['The quotation end date must be on or after its start date.']]);
        }
        $fromDate = CarbonImmutable::parse($fromStr, $this->calendar->timezone($context));
        $untilDate = CarbonImmutable::parse($untilStr, $this->calendar->timezone($context));

        $baseRate = (string) ($input['base_rent_amount'] ?? $agreement->terms['base_monthly_rate'] ?? $agreement->terms['base_rate'] ?? $agreement->terms['daily_rate'] ?? '0.000000');
        $daysInPeriod = (int) $fromDate->diffInDays($untilDate) + 1;

        $custodyDays = isset($input['custody_days']) && is_numeric($input['custody_days'])
            ? (int) $input['custody_days']
            : $daysInPeriod;
        if ($custodyDays > $daysInPeriod) {
            throw ValidationException::withMessages(['custody_days' => ['Custody days cannot exceed the selected period.']]);
        }

        $isDaily = $agreement->basis === RentalBasis::Daily || ($agreement->basis?->value ?? '') === 'daily';
        if ($isDaily) {
            $baseRent = $this->math->mul($baseRate, (string) $custodyDays, 6);
            $baseRentUnitPrice = $baseRate;
        } else {
            $baseRent = $custodyDays >= $daysInPeriod
                ? $baseRate
                : $this->math->div($this->math->mul($baseRate, (string) $custodyDays, 6), (string) $daysInPeriod, 6);
            $baseRentUnitPrice = $custodyDays > 0 ? $this->math->div($baseRent, (string) $custodyDays, 6) : $baseRate;
        }

        $driverRate = (string) ($input['driver_rate'] ?? $agreement->terms['driver_rate'] ?? '0.000000');
        $driverAmount = '0.000000';
        if ($this->math->compare($driverRate, '0.000000') > 0) {
            if ($isDaily) {
                $driverAmount = $this->math->mul($driverRate, (string) $custodyDays, 6);
            } else {
                $driverAmount = $custodyDays >= $daysInPeriod
                    ? $driverRate
                    : $this->math->div($this->math->mul($driverRate, (string) $custodyDays, 6), (string) $daysInPeriod, 6);
            }
        }

        $vehicle = $agreement->vehicleUses->first()?->vehicle;
        $vehicleNo = $vehicle?->registration_number ?? $vehicle?->vehicle_number ?? 'Fleet Vehicle';
        $vehicleMakeModel = trim(($vehicle?->make?->name ?? '').' '.($vehicle?->model?->name ?? ''));

        $lines = [
            [
                'line_number' => 1,
                'description' => "Base Rental Fee · {$vehicleNo} · {$custodyDays}/{$daysInPeriod} Custody Days ({$fromStr} To {$untilStr})",
                'quantity' => (string) $custodyDays,
                'unit_price' => $baseRentUnitPrice,
                'discount_amount' => '0.000000',
                'line_total' => $baseRent,
            ],
        ];

        $periodStart = $fromDate->startOfDay()->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
        $periodEnd = $untilDate->addDay()->startOfDay()->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);

        $charts = RunningChart::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereHas('vehicleUse', fn ($q) => $q->where('customer_agreement_id', $agreement->id))
            ->whereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value])
            ->where('status', RunningChartStatus::Finalized)
            ->where('starts_at', '>=', $periodStart)
            ->where('ends_at', '<=', $periodEnd)
            ->get();

        $commercialKm = '0.000000';
        $normalOt = 0;
        $doubleOt = 0;
        $tripleOt = 0;
        $nightOuts = 0;
        foreach ($charts as $c) {
            $commercialKm = $this->math->add($commercialKm, (string) ($c->commercial_km ?? 0), 6);
            $normalOt += (int) ($c->normal_ot_minutes ?? 0);
            $doubleOt += (int) ($c->double_ot_minutes ?? 0);
            $tripleOt += (int) ($c->triple_ot_minutes ?? 0);
            $nightOuts += (int) ($c->night_outs ?? 0);
        }

        $freeKm = (string) ($agreement->terms['included_km'] ?? '0.000000');
        $excessRate = (string) ($input['excess_km_rate'] ?? $agreement->terms['excess_km_rate'] ?? '0.000000');
        $excessKm = isset($input['excess_km']) && is_numeric($input['excess_km'])
            ? (string) $input['excess_km']
            : ($this->math->compare($commercialKm, $freeKm) > 0 ? $this->math->sub($commercialKm, $freeKm, 6) : '0.000000');
        $excessKmAmount = $this->math->mul($excessKm, $excessRate, 6);

        $normalOtRate = (string) ($input['normal_ot_rate'] ?? $agreement->terms['normal_ot_rate'] ?? '0.000000');
        $doubleOtRate = (string) ($input['double_ot_rate'] ?? $agreement->terms['double_ot_rate'] ?? '0.000000');
        $tripleOtRate = (string) ($input['triple_ot_rate'] ?? $agreement->terms['triple_ot_rate'] ?? '0.000000');
        $nightOutRate = (string) ($input['night_out_rate'] ?? $agreement->terms['night_out_rate'] ?? '0.000000');

        $normalOtHours = isset($input['normal_ot_hours']) && is_numeric($input['normal_ot_hours'])
            ? (string) $input['normal_ot_hours']
            : $this->math->div((string) $normalOt, '60', 6);
        $doubleOtHours = isset($input['double_ot_hours']) && is_numeric($input['double_ot_hours'])
            ? (string) $input['double_ot_hours']
            : $this->math->div((string) $doubleOt, '60', 6);
        $tripleOtHours = isset($input['triple_ot_hours']) && is_numeric($input['triple_ot_hours'])
            ? (string) $input['triple_ot_hours']
            : $this->math->div((string) $tripleOt, '60', 6);

        $normalAmt = isset($input['normal_ot_hours']) ? $this->math->mul($normalOtHours, $normalOtRate)
            : $this->math->div($this->math->mul((string) $normalOt, $normalOtRate), '60');
        $doubleAmt = isset($input['double_ot_hours']) ? $this->math->mul($doubleOtHours, $doubleOtRate)
            : $this->math->div($this->math->mul((string) $doubleOt, $doubleOtRate), '60');
        $tripleAmt = isset($input['triple_ot_hours']) ? $this->math->mul($tripleOtHours, $tripleOtRate)
            : $this->math->div($this->math->mul((string) $tripleOt, $tripleOtRate), '60');
        $overtimeAmount = $this->math->add($normalAmt, $this->math->add($doubleAmt, $tripleAmt, 6), 6);

        $nightOutsCount = isset($input['night_outs']) && is_numeric($input['night_outs'])
            ? (int) $input['night_outs']
            : $nightOuts;
        $nightOutAmount = $this->math->mul((string) $nightOutsCount, $nightOutRate, 6);

        $tollsAmount = isset($input['tolls_amount']) && is_numeric($input['tolls_amount'])
            ? (string) $input['tolls_amount']
            : '0.000000';

        $lineNum = 2;

        if ($this->math->compare($driverAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Dedicated Driver Services & Allowance ({$custodyDays} Days @ {$driverRate})",
                'quantity' => (string) $custodyDays,
                'unit_price' => $driverRate,
                'discount_amount' => '0.000000',
                'line_total' => $driverAmount,
            ];
        }

        if ($this->math->compare($excessKmAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Excess Mileage Charge · {$excessKm} km @ {$excessRate}/km",
                'quantity' => '1.000000',
                'unit_price' => $excessKmAmount,
                'discount_amount' => '0.000000',
                'line_total' => $excessKmAmount,
            ];
        }

        if ($this->math->compare($normalAmt, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Overtime · Normal (1.5x) · {$normalOtHours} hrs @ {$normalOtRate}/hr",
                'quantity' => '1.000000',
                'unit_price' => $normalAmt,
                'discount_amount' => '0.000000',
                'line_total' => $normalAmt,
            ];
        }

        if ($this->math->compare($doubleAmt, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Overtime · Double (2.0x) · {$doubleOtHours} hrs @ {$doubleOtRate}/hr",
                'quantity' => '1.000000',
                'unit_price' => $doubleAmt,
                'discount_amount' => '0.000000',
                'line_total' => $doubleAmt,
            ];
        }

        if ($this->math->compare($tripleAmt, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Overtime · Triple (3.0x) · {$tripleOtHours} hrs @ {$tripleOtRate}/hr",
                'quantity' => '1.000000',
                'unit_price' => $tripleAmt,
                'discount_amount' => '0.000000',
                'line_total' => $tripleAmt,
            ];
        }

        if ($this->math->compare($nightOutAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Night-Out Allowance · {$nightOutsCount} Nights @ {$nightOutRate}",
                'quantity' => '1.000000',
                'unit_price' => $nightOutAmount,
                'discount_amount' => '0.000000',
                'line_total' => $nightOutAmount,
            ];
        }

        if ($this->math->compare($tollsAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => 'Expressway Tolls & Parking Charges',
                'quantity' => '1.000000',
                'unit_price' => $tollsAmount,
                'discount_amount' => '0.000000',
                'line_total' => $tollsAmount,
            ];
        }

        // Additions
        $additionsAmount = '0.000000';
        $additions = is_array($input['additions'] ?? null) ? $input['additions'] : [];
        foreach ($additions as $addition) {
            $addAmt = isset($addition['amount']) && is_numeric($addition['amount']) ? (string) $addition['amount'] : '0.000000';
            if ($this->math->compare($addAmt, '0.000000') > 0) {
                $additionsAmount = $this->math->add($additionsAmount, $addAmt, 6);
                $lines[] = [
                    'line_number' => $lineNum++,
                    'description' => (string) ($addition['description'] ?? 'Sundry Addition'),
                    'quantity' => '1.000000',
                    'unit_price' => $addAmt,
                    'discount_amount' => '0.000000',
                    'line_total' => $addAmt,
                ];
            }
        }

        // Deductions as discounts
        $deductionsAmount = '0.000000';
        $deductions = is_array($input['deductions'] ?? null) ? $input['deductions'] : [];
        foreach ($deductions as $deduction) {
            $dedAmt = isset($deduction['amount']) && is_numeric($deduction['amount']) ? (string) $deduction['amount'] : '0.000000';
            if ($this->math->compare($dedAmt, '0.000000') > 0) {
                $deductionsAmount = $this->math->add($deductionsAmount, $dedAmt, 6);
                $lines[] = [
                    'line_number' => $lineNum++,
                    'description' => ((string) ($deduction['description'] ?? 'Promotional Discount')).' (Discount)',
                    'quantity' => '1.000000',
                    'unit_price' => '-'.$dedAmt,
                    'discount_amount' => '0.000000',
                    'line_total' => '-'.$dedAmt,
                ];
            }
        }

        $grossSubtotal = $this->math->add(
            $baseRent,
            $this->math->add(
                $driverAmount,
                $this->math->add(
                    $excessKmAmount,
                    $this->math->add($overtimeAmount, $this->math->add($nightOutAmount, $this->math->add($tollsAmount, $additionsAmount, 6), 6), 6),
                    6
                ),
                6
            ),
            6
        );

        if ($this->math->compare($grossSubtotal, $deductionsAmount) < 0) {
            throw ValidationException::withMessages(['deductions' => ['Quotation deductions cannot exceed the gross charges.']]);
        }
        $netSubtotal = $this->math->sub($grossSubtotal, $deductionsAmount);

        $taxRate = (string) ($input['tax_rate'] ?? $agreement->terms['tax_rate'] ?? '0.000000');
        $taxAmount = $this->math->div($this->math->mul($netSubtotal, $taxRate, 6), '100.000000', 6);
        $grandTotal = $this->math->add($netSubtotal, $taxAmount, 6);

        $partyCode = $agreement->party?->code ?? $agreement->party?->customer_number ?? '-';
        $partyPhone = $agreement->party?->phone ?? $agreement->party?->mobile ?? null;

        return [
            'quotation_number' => 'QUOT-'.$agreement->reference.'-ESTIMATE',
            'quotation_date' => $today->toDateString(),
            'currency_code' => $agreement->currency_code_snapshot,
            'direction' => 'outbound',
            'is_preview' => true,
            'persisted' => false,
            'party' => [
                'id' => $agreement->party?->id,
                'type' => 'customer',
                'name' => $agreement->party?->display_name ?? $agreement->party?->name ?? 'Valued Customer',
                'code' => $partyCode,
                'phone' => $partyPhone,
            ],
            'customer' => $agreement->party ? [
                'id' => $agreement->party->id,
                'name' => $agreement->party->display_name ?? $agreement->party->name,
                'code' => $partyCode,
                'email' => $agreement->party->email ?? null,
                'phone' => $partyPhone,
            ] : null,
            'vehicle' => [
                'id' => $vehicle?->id,
                'registration_number' => $vehicleNo,
                'make_model' => $vehicleMakeModel,
            ],
            'agreement' => [
                'id' => $agreement->id,
                'reference' => $agreement->reference,
                'billing_basis' => $agreement->basis->value,
                'starts_on' => $agreement->starts_on?->toDateString(),
                'ends_on' => $agreement->ends_on?->toDateString(),
            ],
            'billing_cycle' => null,
            'period' => [
                'from' => $fromStr,
                'until' => $untilStr,
                'period_days' => $daysInPeriod,
                'custody_days' => $custodyDays,
                'is_prorated' => $custodyDays < $daysInPeriod,
            ],
            'lines' => $lines,
            'line_items' => $lines,
            'telematics' => [
                'trips_count' => $charts->count(),
                'commercial_km' => $commercialKm,
                'normal_ot_hours' => $normalOtHours,
                'double_ot_hours' => $doubleOtHours,
                'triple_ot_hours' => $tripleOtHours,
                'night_outs' => $nightOutsCount,
                'assigned_vehicles' => [$vehicleNo],
                'assigned_drivers' => [],
            ],
            'vehicle_attributions' => [],
            'driver_attributions' => [],
            'financial_breakdown' => [
                'base_rent' => $baseRent,
                'base_rent_amount' => $baseRent,
                'driver_amount' => $driverAmount,
                'excess_km' => $excessKmAmount,
                'excess_km_amount' => $excessKmAmount,
                'excess_km_distance' => $excessKm,
                'normal_ot_hours' => $normalOtHours,
                'normal_ot_amount' => $normalAmt,
                'double_ot_hours' => $doubleOtHours,
                'double_ot_amount' => $doubleAmt,
                'triple_ot_hours' => $tripleOtHours,
                'triple_ot_amount' => $tripleAmt,
                'overtime' => $overtimeAmount,
                'overtime_amount' => $overtimeAmount,
                'night_out' => $nightOutAmount,
                'night_out_amount' => $nightOutAmount,
                'night_outs_count' => $nightOutsCount,
                'tolls' => $tollsAmount,
                'tolls_amount' => $tollsAmount,
                'additions' => $additionsAmount,
                'additions_amount' => $additionsAmount,
                'deductions' => $deductionsAmount,
                'deductions_amount' => $deductionsAmount,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $deductionsAmount,
                'net_subtotal' => $netSubtotal,
                'subtotal' => $netSubtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'net_payable' => $grandTotal,
            ],
            'breakdown' => [
                'base_rent' => $baseRent,
                'base_rent_amount' => $baseRent,
                'driver_amount' => $driverAmount,
                'excess_km' => $excessKmAmount,
                'excess_km_amount' => $excessKmAmount,
                'excess_km_distance' => $excessKm,
                'normal_ot_hours' => $normalOtHours,
                'normal_ot_amount' => $normalAmt,
                'double_ot_hours' => $doubleOtHours,
                'double_ot_amount' => $doubleAmt,
                'triple_ot_hours' => $tripleOtHours,
                'triple_ot_amount' => $tripleAmt,
                'overtime' => $overtimeAmount,
                'overtime_amount' => $overtimeAmount,
                'night_out' => $nightOutAmount,
                'night_out_amount' => $nightOutAmount,
                'night_outs_count' => $nightOutsCount,
                'tolls' => $tollsAmount,
                'tolls_amount' => $tollsAmount,
                'additions' => $additionsAmount,
                'additions_amount' => $additionsAmount,
                'deductions' => $deductionsAmount,
                'deductions_amount' => $deductionsAmount,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $deductionsAmount,
                'net_subtotal' => $netSubtotal,
                'subtotal' => $netSubtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'net_payable' => $grandTotal,
            ],
        ];
    }

    public function previewOwnerBill(AgreementContext $context, array $input): array
    {
        $this->authorization->assertBilling($context, AgreementKind::Owner);

        $ownerAgreementId = (int) ($input['owner_agreement_id'] ?? $input['agreement_id'] ?? 0);
        if ($ownerAgreementId <= 0) {
            throw ValidationException::withMessages(['owner_agreement_id' => ['Select an owner agreement to preview.']]);
        }

        return $this->ownerSettlementBillingService->previewOwnerSettlementBill($context, $ownerAgreementId, $input);
    }
}
