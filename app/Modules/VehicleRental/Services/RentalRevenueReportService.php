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
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\InvoiceLine;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\UsageChargeComponent;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;

final class RentalRevenueReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalAuthorization $authorization,
        private readonly RentalBillingDocumentService $documents,
    ) {}

    /**
     * @param  array{start_date: string, end_date: string, customer_id?: ?int, agreement_id?: ?int, report_type?: ?string}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        if (empty($params['start_date']) || empty($params['end_date'])) {
            throw ValidationException::withMessages(['start_date' => ['Specify both start date and end date for the revenue report.']]);
        }

        $startDate = (string) $params['start_date'];
        $endDate = (string) $params['end_date'];

        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->endOfDay();

        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['end_date' => ['End date must be on or after start date.']]);
        }

        $customerId = ! empty($params['customer_id']) ? (int) $params['customer_id'] : null;
        $agreementId = ! empty($params['agreement_id']) ? (int) $params['agreement_id'] : null;
        $reportType = (string) ($params['report_type'] ?? 'summary');

        $agreements = CustomerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['customer', 'vehicleUses.vehicle'])
            ->when($customerId !== null, fn (Builder $q) => $q->where('customer_id', $customerId))
            ->when($agreementId !== null, fn (Builder $q) => $q->where('id', $agreementId))
            ->whereIn('status', [AgreementStatus::Active->value, AgreementStatus::Closed->value])
            ->where('starts_on', '<=', $endDate)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $startDate))
            ->orderBy('reference')
            ->get();

        $rows = [];
        $grandTotalBaseRent = '0.00';
        $grandTotalExcessMileage = '0.00';
        $grandTotalOvertime = '0.00';
        $grandTotalNightOut = '0.00';
        $grandTotalTollPass = '0.00';
        $grandTotalRevenue = '0.00';

        foreach ($agreements as $agreement) {
            $baseChargesSum = (string) CustomerBaseCharge::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('agreement_id', $agreement->id)
                ->whereNull('voided_at')
                ->where('period_from', '<=', $endDate)
                ->where('period_until', '>=', $startDate)
                ->sum('amount');
            $baseRent = $baseChargesSum !== '' ? $baseChargesSum : '0.00';

            $usageCharges = CustomerUsageCharge::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('agreement_id', $agreement->id)
                ->whereNull('voided_at')
                ->where('period_from', '<=', $endDate)
                ->where('period_until', '>=', $startDate)
                ->get();

            $excessMileage = (string) ($usageCharges->where('component', 'excess_mileage')->sum('amount') ?: '0.00');
            $normalOt = (string) ($usageCharges->where('component', UsageChargeComponent::NormalOvertime->value)->sum('amount') ?: '0.00');
            $doubleOt = (string) ($usageCharges->where('component', UsageChargeComponent::DoubleOvertime->value)->sum('amount') ?: '0.00');
            $tripleOt = (string) ($usageCharges->where('component', UsageChargeComponent::TripleOvertime->value)->sum('amount') ?: '0.00');
            $nightOut = (string) ($usageCharges->where('component', UsageChargeComponent::NightOut->value)->sum('amount') ?: '0.00');
            $totalOvertime = $this->math->sum([$normalOt, $doubleOt, $tripleOt], 2);

            $allocatedCustomerRecoveries = (string) (RentalExpenseAllocation::query()
                ->where('target_customer_agreement_id', $agreement->id)
                ->where('allocation_type', RentalExpenseAllocationType::CustomerRecovery->value)
                ->where('status', RentalExpenseAllocationStatus::Confirmed->value)
                ->whereHas('expense', fn (Builder $q) => $q
                    ->where('expense_date', '>=', $startDate)
                    ->where('expense_date', '<=', $endDate)
                    ->whereNotIn('status', [RentalExpenseStatus::Rejected->value, RentalExpenseStatus::Reversed->value])
                )
                ->sum('total_amount') ?: '0.00');

            $directTollPass = (string) (RentalExpense::query()
                ->forTenant($context->tenantId)
                ->where('customer_agreement_id', $agreement->id)
                ->where('expense_type', RentalExpenseType::Toll)
                ->where('expense_date', '>=', $startDate)
                ->where('expense_date', '<=', $endDate)
                ->whereNotIn('status', [RentalExpenseStatus::Rejected->value, RentalExpenseStatus::Reversed->value])
                ->whereDoesntHave('allocations')
                ->sum('gross_amount') ?: '0.00');

            $tollPass = $this->math->add($allocatedCustomerRecoveries, $directTollPass, 2);

            $totalAgreementRevenue = $this->math->sum([$baseRent, $excessMileage, $totalOvertime, $nightOut, $tollPass], 2);

            $primaryUse = $agreement->vehicleUses->firstWhere('replaces_use_id', null) ?? $agreement->vehicleUses->first();
            $vehicleNo = $primaryUse?->vehicle_label_snapshot
                ?? $primaryUse?->vehicle?->registration_number
                ?? $primaryUse?->vehicle?->vehicle_number
                ?? 'N/A';

            $grandTotalBaseRent = $this->math->add($grandTotalBaseRent, $baseRent, 2);
            $grandTotalExcessMileage = $this->math->add($grandTotalExcessMileage, $excessMileage, 2);
            $grandTotalOvertime = $this->math->add($grandTotalOvertime, $totalOvertime, 2);
            $grandTotalNightOut = $this->math->add($grandTotalNightOut, $nightOut, 2);
            $grandTotalTollPass = $this->math->add($grandTotalTollPass, $tollPass, 2);
            $grandTotalRevenue = $this->math->add($grandTotalRevenue, $totalAgreementRevenue, 2);

            $rows[] = [
                'agreement_id' => $agreement->id,
                'agreement_reference' => $agreement->reference,
                'customer_id' => $agreement->customer_id,
                'customer_name' => $agreement->customer?->name ?? $agreement->party_name_snapshot ?? 'N/A',
                'customer_code' => $agreement->customer?->customer_number ?? '-',
                'vehicle_number' => $vehicleNo,
                'rental_basis' => $agreement->basis->value,
                'driver_mode' => $agreement->driver_mode->value,
                'status' => $agreement->status->value,
                'period_start' => $agreement->starts_on->toDateString(),
                'period_end' => $agreement->ends_on?->toDateString() ?? 'Open-ended',
                'base_rent' => $this->math->round($baseRent, 2),
                'excess_mileage' => $this->math->round($excessMileage, 2),
                'overtime' => $this->math->round($totalOvertime, 2),
                'night_out' => $this->math->round($nightOut, 2),
                'toll_pass' => $this->math->round($tollPass, 2),
                'total_revenue' => $this->math->round($totalAgreementRevenue, 2),
            ];
        }

        // Build Lessee's All Invoice Listing (Summary) - matching legacy FoxPro prndebinv3_s.pdf
        $invoices = $this->buildInvoiceListing(
            $context,
            $start,
            $end,
            $customerId,
            $agreementId,
        );

        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        $reportTitle = $reportType === 'invoice_listing'
            ? "Lessee's All Invoice Listing (Summary)"
            : 'RENTAL REVENUE & BILLING SUMMARY REPORT';

        return [
            'header' => [
                'company_name' => $tenantName,
                'report_title' => $reportTitle,
                'report_type' => $reportType,
                'duration' => $start->format('d/m/Y').' To '.$end->format('d/m/Y'),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'report_date' => now()->format('d/m/Y'),
            ],
            'filters' => [
                'customer_id' => $customerId,
                'agreement_id' => $agreementId,
                'report_type' => $reportType,
            ],
            'summary' => [
                'total_agreements' => count($rows),
                'total_base_rent' => $this->math->round($grandTotalBaseRent, 2),
                'total_excess_mileage' => $this->math->round($grandTotalExcessMileage, 2),
                'total_overtime' => $this->math->round($grandTotalOvertime, 2),
                'total_night_out' => $this->math->round($grandTotalNightOut, 2),
                'total_toll_pass' => $this->math->round($grandTotalTollPass, 2),
                'grand_total_revenue' => $this->math->round($grandTotalRevenue, 2),
                'total_invoices_count' => count($invoices),
                'invoice_total_rental_charge' => $this->math->sum(array_column($invoices, 'rental_charge'), 2),
                'invoice_total_excess_km' => $this->math->sum(array_column($invoices, 'excess_km_charge'), 2),
                'invoice_total_vat' => $this->math->sum(array_column($invoices, 'vat_amount'), 2),
                'invoice_grand_total' => $this->math->sum(array_column($invoices, 'total_amount'), 2),
            ],
            'rows' => $rows,
            'invoices' => $invoices,
            'footer' => [
                'software_provider' => 'Software Provided by : '.(config('app.name') ?: 'AutoERP').' Computer Systems 077-2279318 011-2833538',
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildInvoiceListing(
        AgreementContext $context,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $customerId,
        ?int $agreementId,
    ): array {
        $documents = $this->documents->baseRentalInvoiceQuery($context)
            ->where('direction', InvoiceDirection::Outbound)
            ->where('party_type', 'customer')
            ->where('invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('status', [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid])
            ->whereBetween('invoice_date', [$start->toDateString(), $end->toDateString()])
            ->when($customerId !== null, fn (Builder $query) => $query->where('party_id', $customerId))
            ->with(['sources', 'lines', 'documentSnapshot'])
            ->orderBy('invoice_date')
            ->orderBy('invoice_number')
            ->orderBy('id');

        $invoices = [];
        $documents->chunk(200, function ($batch) use ($context, $agreementId, &$invoices): void {
            $contexts = $this->documents->bulkLoadRentalContexts($context, $batch);

            foreach ($batch as $invoice) {
                $rental = $contexts[$invoice->id] ?? [];
                if ($agreementId !== null && ($rental['agreement']['id'] ?? null) !== $agreementId) {
                    continue;
                }

                $snapshot = $invoice->documentSnapshot;
                $period = $snapshot?->supply_period_start && $snapshot?->supply_period_end
                    ? $snapshot->supply_period_start->format('d/m/y').' To '.$snapshot->supply_period_end->format('d/m/y')
                    : null;
                $customerDetails = ($invoice->party_name_snapshot ?: 'Customer')
                    .($invoice->party_code_snapshot ? ' ('.$invoice->party_code_snapshot.')' : '')
                    .($period === null ? '' : ' '.$period);

                $mileage = $invoice->lines->filter(static function (InvoiceLine $line): bool {
                    return ($line->metadata['category'] ?? null) === BillingCycleItemCategory::ExcessKm->value
                        || preg_match('/\b(excess\s+(?:km|mileage)|mileage)\b/i', $line->description ?? '') === 1;
                });
                $excess = $this->math->sum($mileage->map(fn (InvoiceLine $line) => $this->math->mul($line->quantity, $line->unit_price)));
                $rentalAmount = $this->math->sub($invoice->subtotal, $excess);

                $invoices[] = [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => $invoice->invoice_date->format('d/m/Y'),
                    'raw_invoice_date' => $invoice->invoice_date->toDateString(),
                    'customer_details' => $customerDetails,
                    'vehicle_number' => ($rental['vehicle']['registration_number'] ?? null) ?: '-',
                    'rental_charge' => $this->math->round($rentalAmount, 2),
                    'rental_charge_raw' => (float) $rentalAmount,
                    'excess_km_charge' => $this->math->round($excess, 2),
                    'excess_km_charge_raw' => (float) $excess,
                    'vat_amount' => $this->math->round($invoice->tax_total, 2),
                    'vat_amount_raw' => (float) $invoice->tax_total,
                    'total_amount' => $this->math->round($invoice->grand_total, 2),
                    'total_amount_raw' => (float) $invoice->grand_total,
                ];
            }
        });

        return $invoices;
    }
}
