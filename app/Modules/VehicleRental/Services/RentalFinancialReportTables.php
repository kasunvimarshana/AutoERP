<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Modules\VehicleRental\Enums\OwnerReportType;

final class RentalFinancialReportTables
{
    private const COMPONENTS = [
        'base_rent' => 'Base hire', 'excess_mileage' => 'Excess km', 'overtime' => 'Overtime',
        'night_out' => 'Night-out', 'toll_pass' => 'Tolls', 'other' => 'Other',
    ];

    private const REVENUE = [
        'deductions' => 'Deductions', 'net_before_withholding' => 'Net revenue',
        'tax_amount' => 'Tax', 'withholding' => 'Withholding', 'document_total' => 'Document total',
    ];

    private const OWNER = [
        'commercial_amount' => 'Hire and charges', 'deductions' => 'Deductions', 'withholding' => 'Withholding',
        'tax_amount' => 'Tax', 'document_total' => 'Net billed', 'outstanding' => 'Current unpaid', 'unapplied_credit' => 'Unapplied credit',
    ];

    private const PROFIT = [
        'customer_revenue' => 'Net revenue', 'owner_lease_cost' => 'Owner cost', 'fuel_cost' => 'Fuel',
        'maintenance_cost' => 'Maintenance', 'toll_cost' => 'Tolls', 'other_cost' => 'Other costs',
        'total_direct_costs' => 'Direct costs', 'gross_margin' => 'Margin',
        'revenue_per_km' => 'Revenue / km', 'cost_per_km' => 'Cost / km',
    ];

    public function __construct(private readonly RentalReportDocuments $money) {}

    public function revenue(array $data): array
    {
        $listing = $data['header']['report_type'] === 'invoice_listing';
        $columns = $listing ? ['invoice_date' => 'Date', 'invoice_number' => 'Document', 'document_title' => 'Type',
            'party_name' => 'Customer', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'] : [
                'customer_name' => 'Customer', 'agreement_reference' => 'Agreement', 'document_count' => 'Documents',
            ];
        $detail = $listing ? ['excess_mileage' => 'Excess km'] + self::REVENUE : self::COMPONENTS + self::REVENUE;

        return $data + [
            'description' => 'Posted customer documents use the invoice date. Credit notes reduce revenue. Totals use document currency.',
            'tables' => [
                $this->table('Totals by currency', $data['summary']['by_currency'], [], self::REVENUE),
                $this->table($listing ? 'Documents' : 'Revenue by agreement', $listing ? $data['invoices'] : $data['rows'], $columns, $detail),
            ],
        ];
    }

    public function owner(array $data): array
    {
        $type = $data['header']['report_type'];
        if (OwnerReportType::from($type)->isStatement()) {
            return $this->ownerStatement($data);
        }
        $identity = ['invoice_number' => 'Bill', 'owner_name' => 'Owner', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'];
        $tables = match ($type) {
            'wht_ledger' => [$this->table('Withholding on posted bills', $data['wht_ledger'], ['date' => 'Bill date'] + $identity, ['amount' => 'Withholding'])],
            'statement_detail_1' => [
                $this->table('Net allocations by currency', $data['summary']['settlements_by_currency'], [], ['amount' => 'Net allocated']),
                $this->table('Allocated payments and reversals', $data['settlements'], ['date' => 'Business date', 'activity' => 'Activity', 'reference' => 'Payment', 'cheque_number' => 'Cheque'] + $identity, ['amount' => 'Movement']),
            ],
            'statement_detail_2' => [
                $this->table('Bill breakdown', $data['rows'], ['invoice_date' => 'Bill date'] + $identity, self::OWNER),
                $this->table('Charges by bill', $data['rows'], ['invoice_number' => 'Bill'], self::COMPONENTS),
            ],
            default => [
                $this->table('Bill totals by currency', $data['summary']['by_currency'], [], self::OWNER),
                ...($data['summary']['settlement_coverage_complete'] ? [
                    $this->table('Net allocations by currency', $data['summary']['settlements_by_currency'], [], ['amount' => 'Net allocated']),
                ] : []),
                $this->table('Totals by owner and agreement', $data['owner_totals'], ['owner_name' => 'Owner', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'], self::OWNER),
                $this->table('Bills and credits', $data['rows'], ['invoice_date' => 'Bill date'] + $identity, self::OWNER),
            ],
        };

        $description = 'Bills and withholding use the invoice date. Settlement activity includes allocations and reversals by business date, including those on earlier bills. Current unpaid reflects today’s recorded balances for bills in the period.';
        if ($type === OwnerReportType::Summary->value && ! $data['summary']['settlement_coverage_complete']) {
            $description .= ' Net settlements require reconciliation because at least one allocation reversal has an unverified business date.';
        }

        return $data + [
            'description' => $description,
            'tables' => $tables,
        ];
    }

    private function ownerStatement(array $data): array
    {
        $identity = ['owner_label' => 'Owner / Code', 'vehicle_number' => 'Vehicle'];
        $bill = ['invoice_number' => 'Document'] + $identity + ['agreement_reference' => 'Agreement'];
        $payment = ['date' => 'Business date', 'reference' => 'Voucher', 'activity' => 'Activity'];
        $tables = [
            $this->table('Owner account balances', $data['balances'], $identity, [
                'opening' => 'Balance brought forward', 'bills' => 'Bills and debits', 'credits' => 'Credits and deductions',
                'reversals' => 'Document reversals', 'settlements' => 'Net settlements', 'closing' => 'Closing balance',
            ], ['status' => 'Balance status']),
            $this->table('Rental bills, credits and deductions', $data['statement_documents'], [
                'date' => 'Business date', 'invoice_date' => 'Document date',
            ] + $bill + ['activity' => 'Type', 'supply_period' => 'Supply period'], ['amount' => 'Movement']),
            $this->table('Settlement vouchers', $data['statement_payments'], $payment
                + ['payment_date' => 'Payment date'] + $identity + ['tender' => 'Tender and reference'], ['amount' => 'Applied movement']),
            $this->table('Voucher allocations by bill', $data['statement_allocations'], $payment + $bill, ['amount' => 'Movement']),
        ];
        if ($data['header']['report_type'] === OwnerReportType::VehicleStatement->value) {
            $tables[] = $this->table('Recorded bill lines', $data['statement_lines'], $bill + ['description' => 'Charge'], [
                'quantity' => 'Quantity', 'unit_rate' => 'Unit rate', 'line_total' => 'Line total',
            ]);
        }
        if ($data['statement_adjustments'] !== []) {
            $tables[] = $this->table('Recorded document adjustments', $data['statement_adjustments'], $bill + [
                'type' => 'Type', 'name' => 'Adjustment', 'description' => 'Description',
            ], ['amount' => 'Effect on document total']);
        }
        if ($data['statement_issues'] !== []) {
            $tables[] = $this->table('Evidence needing reconciliation', $data['statement_issues'], $bill, [], ['issue' => 'Reason']);
        }

        return $data + [
            'description' => 'Opening balances include activity before the period. Bills and credits use posting dates where recorded. Settlements use allocation and reversal dates. Voucher amounts show allocations to the selected rental documents in their document currency. Unverified dates leave affected balances blank.',
            'tables' => $tables,
        ];
    }

    public function profitability(array $data): array
    {
        $rows = [];
        foreach ($data['rows'] as $vehicle) {
            $identity = [
                'vehicle_number' => $vehicle['vehicle_number'],
                'ownership_type' => $vehicle['ownership_type'],
                'distance_km' => $vehicle['distance_km'],
            ];
            foreach ($vehicle['by_currency'] ?: [['currency_code' => '', 'precision' => 2]] as $bucket) {
                $rows[] = $identity + $bucket;
            }
        }

        return $data + [
            'description' => 'Revenue and owner cost come from posted documents before withholding and excluding invoice tax. Direct expenses use approved gross amounts. Distance uses finalized commercial kilometres or odometer movement when commercial distance is missing. Customer and combined charts take precedence over overlapping owner charts. Amounts without a unique vehicle in this workspace appear under unattributed amounts.',
            'tables' => [
                $this->table('Fleet totals by currency', $data['summary']['by_currency'], [], self::PROFIT, ['margin_percentage' => 'Margin %']),
                $this->table('Unattributed amounts', $data['summary']['unattributed_by_currency'], [], ['customer_revenue' => 'Net revenue', 'owner_lease_cost' => 'Owner cost']),
                $this->table('Vehicle results', $rows, ['vehicle_number' => 'Vehicle', 'ownership_type' => 'Ownership', 'distance_km' => 'Distance (km)'], self::PROFIT, ['margin_percentage' => 'Margin %']),
            ],
        ];
    }

    public function reconciliation(array $data): array
    {
        $side = match ($data['filters']['direction']) {
            'outbound' => 'customer receivables',
            'inbound' => 'owner payables',
            default => 'customer receivables and owner payables',
        };
        $scope = $data['filters']['exceptions_only'] ? 'Exceptions only' : 'All posted documents';
        $summary = $data['summary'];
        $rows = [];
        foreach ($data['rows'] as $row) {
            $row['agreement_reference'] = $row['agreement']['reference'] ?? null;
            $row['party_side'] = $row['direction'] === 'outbound' ? 'Customer' : 'Owner';
            $row['source_references'] = implode(', ', array_map(fn ($source) => $source['reference'] ?: str_replace('_', ' ', $source['type']), $row['sources']));
            $row['journal_references'] = implode(', ', array_column($row['journals'], 'reference'));
            $row['payment_references'] = implode(', ', array_unique(array_column($row['settlements'], 'reference')));
            $row['result'] = $row['issues'] === [] ? 'Matched' : implode('. ', $row['issues']);
            $rows[] = $row;
        }

        return $data + [
            'description' => "{$scope} for {$side} by invoice date. Reviewed {$summary['outbound']} customer and {$summary['inbound']} owner documents and found {$summary['exceptions']} with discrepancies.",
            'tables' => [
                $this->table('Reconciliation results', $rows, [
                    'invoice_date' => 'Date', 'invoice_number' => 'Document', 'party_side' => 'Side',
                    'agreement_reference' => 'Agreement', 'source_references' => 'Sources',
                    'payment_references' => 'Payments', 'journal_references' => 'Journals',
                ], [
                    'document_total' => 'Document total', 'paid_amount' => 'Paid',
                    'credit_amount' => 'Credits applied', 'outstanding' => 'Remaining', 'gl_control_amount' => 'GL control',
                ], ['result' => 'Result']),
            ],
        ];
    }

    private function table(string $title, array $rows, array $columns, array $amounts, array $trailing = []): array
    {
        $allColumns = $columns + ['currency_code' => 'Currency'] + $amounts + $trailing;

        return [
            'title' => $title,
            'columns' => array_values($allColumns),
            'numeric' => array_map(fn (string $key): bool => isset($amounts[$key]), array_keys($allColumns)),
            'rows' => array_map(fn (array $row): array => array_map(function (string $key) use ($amounts, $row): string {
                $value = $row[$key] ?? null;
                if ($value === null || $value === '') {
                    return "\u{2014}";
                }

                return isset($amounts[$key]) ? $this->money->display($value, $row['precision']) : (string) $value;
            }, array_keys($allColumns)), $rows),
        ];
    }
}
