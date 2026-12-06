<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\OwnerReportType;

final class OwnerDisbursementReportService
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalReportDocuments $documents,
        private readonly RentalCalendar $calendar,
        private readonly DecimalMath $math,
        private readonly OwnerAccountStatementService $statements,
    ) {}

    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $start = $params['start_date'];
        $end = $params['end_date'];
        $supplierId = isset($params['supplier_id']) ? (int) $params['supplier_id'] : null;
        $agreementId = isset($params['owner_agreement_id']) ? (int) $params['owner_agreement_id'] : null;
        $vehicleId = isset($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;
        $type = OwnerReportType::from($params['report_type'] ?? OwnerReportType::Summary->value);
        if ($type->isStatement()) {
            return $this->statements->generate($context, $params, $type);
        }
        $paymentsInPeriod = $this->documents->settlementActivity($context, $start, $end)->select('invoice_id');

        $query = $this->documents->posted($context, includeReversed: true)->where('direction', InvoiceDirection::Inbound)
            ->when($supplierId !== null, fn (Builder $q) => $q->where('party_id', $supplierId))
            ->where(fn (Builder $q) => $q->where(fn (Builder $bills) => $this->documents->inPeriod($bills, 'invoice_date', $start, $end)
                ->where('invoices.status', '!=', InvoiceStatus::Reversed))->orWhereIn('invoices.id', $paymentsInPeriod));

        $bills = [];
        $withholding = [];
        $settlements = [];
        $settlementCoverageComplete = true;

        foreach ($this->documents->rows($context, $query, settlementPeriod: [$start, $end]) as $document) {
            $agreement = $document['agreement'];
            $vehicle = $document['vehicle'];
            if (($agreementId !== null && ($agreement['id'] ?? null) !== $agreementId)
                || ($vehicleId !== null && ($vehicle['id'] ?? null) !== $vehicleId)) {
                continue;
            }

            $identity = [
                'invoice_number' => $document['invoice_number'],
                'owner_name' => $document['party_name'],
                'agreement_reference' => $agreement['reference'] ?? '—',
                'vehicle_number' => $vehicle['registration_number'] ?? '—',
                'currency_code' => $document['currency_code'],
                'precision' => $document['precision'],
            ];
            foreach ($document['settlements'] as $settlement) {
                if ($settlement['date'] === null) {
                    if ($type === OwnerReportType::PaymentAllocations) {
                        throw ValidationException::withMessages(['start_date' => ['The settlement period cannot be verified because a reversed allocation has a missing or conflicting business date.']]);
                    }
                    $settlementCoverageComplete = false;

                    continue;
                }
                $settlements[] = $identity + $settlement;
            }

            if ($document['status'] === InvoiceStatus::Reversed->value || $document['invoice_date'] < $start || $document['invoice_date'] > $end) {
                continue;
            }

            $bill = $identity + $document + $document['components'];
            $credit = $document['invoice_type'] === InvoiceType::Credit->value;
            $bill['outstanding'] = $credit ? '0.000000' : $document['outstanding'];
            $bill['unapplied_credit'] = $credit && $document['outstanding'] !== null
                ? $this->math->sub('0', $document['outstanding'])
                : ($credit ? null : '0.000000');
            $bills[] = $bill;
            if (! $this->math->isZero($document['withholding'])) {
                $withholding[] = $identity + ['date' => $document['invoice_date'], 'amount' => $document['withholding']];
            }
        }
        usort($bills, fn ($a, $b) => [$a['invoice_date'], $a['invoice_number']] <=> [$b['invoice_date'], $b['invoice_number']]);
        usort($settlements, fn ($a, $b) => [$a['date'], $a['reference'], $a['invoice_number']] <=> [$b['date'], $b['reference'], $b['invoice_number']]);
        usort($withholding, fn ($a, $b) => [$a['date'], $a['invoice_number']] <=> [$b['date'], $b['invoice_number']]);

        $amountFields = ['commercial_amount', 'deductions', 'withholding', 'tax_amount', 'document_total', 'outstanding', 'unapplied_credit'];
        $ownerTotals = collect($bills)->groupBy(fn (array $bill): string => $bill['party_id'].'|'.($bill['agreement']['id'] ?? $bill['agreement_reference']))
            ->flatMap(function ($group) use ($amountFields): array {
                $owner = $group->first();

                return array_map(function (array $total) use ($group, $owner): array {
                    $vehicles = $group->where('currency_code', $total['currency_code'])->pluck('vehicle_number')->unique();

                    return $total + [
                        'owner_name' => $owner['owner_name'],
                        'agreement_reference' => $owner['agreement_reference'],
                        'vehicle_number' => $vehicles->count() === 1 ? $vehicles->first() : 'Multiple or unresolved',
                    ];
                }, $this->documents->totals($group, $amountFields));
            })->sortBy(['owner_name', 'agreement_reference', 'currency_code'])->values()->all();

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
                'report_title' => match ($type) {
                    OwnerReportType::Withholding => 'Recorded Owner Withholding',
                    OwnerReportType::PaymentAllocations => 'Owner Settlement Activity',
                    OwnerReportType::BillBreakdown => 'Owner Bill Breakdown',
                    default => 'Owner Disbursements and Payables',
                },
                'report_type' => $type->value,
                'duration' => $start.' to '.$end,
                'start_date' => $start,
                'end_date' => $end,
                'report_date' => $this->calendar->today($context)->format('d/m/Y'),
            ],
            'summary' => [
                'document_count' => count($bills),
                'settlement_count' => count($settlements),
                'by_currency' => $this->documents->totals($bills, $amountFields),
                'settlement_coverage_complete' => $settlementCoverageComplete,
                'settlements_by_currency' => $settlementCoverageComplete ? $this->documents->totals($settlements, ['amount']) : [],
            ],
            'owner_totals' => $ownerTotals,
            'rows' => $bills,
            'wht_ledger' => $withholding,
            'settlements' => $settlements,
        ];
    }
}
