<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;

final class RentalRevenueReportService
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalReportDocuments $documents,
        private readonly RentalCalendar $calendar,
    ) {}

    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $start = CarbonImmutable::parse($params['start_date']);
        $end = CarbonImmutable::parse($params['end_date']);
        $type = $params['report_type'] ?? 'summary';
        $customerId = isset($params['customer_id']) ? (int) $params['customer_id'] : null;
        $agreementId = isset($params['agreement_id']) ? (int) $params['agreement_id'] : null;
        $query = $this->documents->inPeriod($this->documents->posted($context), 'invoice_date', $start->toDateString(), $end->toDateString())
            ->where('direction', InvoiceDirection::Outbound)
            ->when($customerId !== null, fn (Builder $q) => $q->where('party_id', $customerId));

        $invoices = [];
        $groups = [];
        foreach ($this->documents->rows($context, $query) as $document) {
            $agreement = $document['agreement'];
            if ($agreementId !== null && ($agreement['id'] ?? null) !== $agreementId) {
                continue;
            }

            $document += $document['components'];
            $document['agreement_reference'] = $agreement['reference'] ?? '—';
            $document['vehicle_number'] = $document['vehicle']['registration_number'] ?? '—';
            $invoices[] = $document;
            $groups[implode('|', [$document['party_id'], $agreement['id'] ?? $document['agreement_reference'], $document['currency_code']])][] = $document;
        }
        usort($invoices, fn (array $a, array $b): int => [$a['invoice_date'], $a['invoice_number']] <=> [$b['invoice_date'], $b['invoice_number']]);

        $fields = [...RentalReportDocuments::COMPONENTS, 'net_of_tax', 'net_before_withholding', 'deductions', 'withholding', 'tax_amount', 'document_total'];
        $rows = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $rows[] = $this->documents->totals($group, $fields)[0] + [
                'agreement_id' => $first['agreement']['id'] ?? null,
                'agreement_reference' => $first['agreement_reference'],
                'customer_name' => $first['party_name'],
                'customer_code' => $first['party_code'],
                'document_count' => count($group),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$a['customer_name'], $a['agreement_reference'], $a['currency_code']] <=> [$b['customer_name'], $b['agreement_reference'], $b['currency_code']]);
        $totals = $this->documents->totals($invoices, $fields);
        $agreements = array_filter(array_unique(array_column($rows, 'agreement_id')));

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
                'report_title' => $type === 'invoice_listing' ? 'Rental Invoice and Credit Note Listing' : 'Rental Revenue and Billing Summary',
                'report_type' => $type,
                'duration' => $start->format('d/m/Y').' to '.$end->format('d/m/Y'),
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'report_date' => $this->calendar->today($context)->format('d/m/Y'),
            ],
            'filters' => ['customer_id' => $customerId, 'agreement_id' => $agreementId, 'report_type' => $type],
            'summary' => [
                'total_agreements' => count($agreements),
                'total_invoices_count' => count($invoices),
                'invoice_grand_total' => count($totals) === 1 ? $totals[0]['document_total'] : null,
                'by_currency' => $totals,
            ],
            'rows' => $rows,
            'invoices' => $invoices,
        ];
    }
}
