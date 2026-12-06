<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Invoice\Constants\InvoiceFinanceSource;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoicePostingPlanStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Services\InvoiceBalanceCalculator;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;

final class RentalReconciliationReportService
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalReportDocuments $documents,
        private readonly RentalCalendar $calendar,
        private readonly InvoiceBalanceCalculator $balances,
        private readonly DecimalMath $math,
    ) {}

    public function generate(AgreementContext $context, array $params, bool $export = false): array
    {
        $this->authorization->assertReport($context);

        $start = $params['start_date'];
        $end = $params['end_date'];
        $side = $params['direction'] ?? null;
        $exceptions = (bool) ($params['exceptions_only'] ?? false);
        $page = $export ? 1 : (int) ($params['page'] ?? 1);
        $pageSize = 50;
        $query = $this->documents->inPeriod($this->documents->posted($context), 'invoice_date', $start, $end)
            ->when($side !== null, fn (Builder $q) => $q->where('direction', $side));

        $rows = [];
        $counts = ['inbound' => 0, 'outbound' => 0];
        $exceptionCount = 0;
        $pageCount = 0;
        foreach ($this->batches($this->documents->rows($context, $query, withSettlements: true, withPosting: true)) as $batch) {
            $journals = FinanceJournalEntry::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('source_module', InvoiceFinanceSource::MODULE)
                ->where('source_type', InvoiceFinanceSource::POSTING_TYPE)
                ->whereIn('source_id', array_column($batch, 'invoice_id'))
                ->whereIn('status', [JournalStatus::Posted, JournalStatus::Reversed])
                ->with('lines.ledgerEntry')->orderBy('journal_number')->get()->groupBy('source_id');

            foreach ($batch as $row) {
                $entries = $journals->get($row['invoice_id']) ?? collect();
                $postedOriginals = $entries->filter(fn (FinanceJournalEntry $journal): bool => $journal->status === JournalStatus::Posted && $journal->reversal_of_id === null);
                $journalEvidence = fn (FinanceJournalEntry $journal): array => [
                    'reference' => $journal->journal_number,
                    'date' => $journal->journal_date->toDateString(),
                    'debit' => $journal->total_debit,
                    'credit' => $journal->total_credit,
                ];
                $row['journals'] = $postedOriginals->map($journalEvidence)->values()->all();
                $row['issues'] = $this->issues($row);
                if ($entries->count() !== $postedOriginals->count()) {
                    $row['issues'][] = 'Journal reversal exists for a document that is still posted';
                }
                $row['journals'] = $entries->map($journalEvidence)->all();
                $row['gl_control_amount'] = null;
                $expectedJournal = $postedOriginals->firstWhere('journal_number', $row['posting_reference']);
                if ($expectedJournal !== null && $row['posting_lines'] !== null) {
                    if ($expectedJournal->currency_id !== $row['currency_id']
                        || $expectedJournal->journal_date->toDateString() !== $row['posting_date']
                        || $this->math->compare($expectedJournal->exchange_rate, $row['exchange_rate']) !== 0) {
                        $row['issues'][] = 'Posted journal date, currency or exchange rate differs from the invoice posting plan';
                    }
                    if ($expectedJournal->source_number !== $row['invoice_number']
                        || $expectedJournal->source_date?->toDateString() !== $row['invoice_date']) {
                        $row['issues'][] = 'Posted journal source reference or date differs from the invoice';
                    }
                    [$row['gl_control_amount'], $controlIssues] = $this->controlAccount($row, $expectedJournal);
                    $row['issues'] = [...$row['issues'], ...$controlIssues];
                }
                unset($row['posting_lines'], $row['posting_totals'], $row['posting_date'], $row['posting_status'], $row['currency_id'], $row['exchange_rate'], $row['credit_application_total'], $row['balance_invoice_total']);
                $counts[$row['direction']]++;
                $exceptionCount += $row['issues'] === [] ? 0 : 1;
                if ($exceptions && $row['issues'] === []) {
                    continue;
                }

                $pageOffset = $pageCount % $pageSize;
                $rowPage = intdiv($pageCount++, $pageSize) + 1;
                if ($export || $rowPage <= $page) {
                    if (! $export && $pageOffset === 0) {
                        $rows = [];
                    }
                    $rows[] = $row;
                }
            }
        }

        $lastPage = max(1, (int) ceil($pageCount / $pageSize));

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
                'report_title' => 'Rental Document Reconciliation',
                'duration' => $start.' to '.$end,
                'start_date' => $start,
                'end_date' => $end,
                'report_date' => $this->calendar->today($context)->format('d/m/Y'),
            ],
            'filters' => ['direction' => $side, 'exceptions_only' => $exceptions],
            'summary' => ['outbound' => $counts['outbound'], 'inbound' => $counts['inbound'], 'exceptions' => $exceptionCount],
            'pagination' => ['page' => min($page, $lastPage), 'per_page' => $pageSize, 'total' => $pageCount],
            'rows' => $rows,
        ];
    }

    private function batches(iterable $rows): iterable
    {
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 200) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    private function controlAccount(array $row, FinanceJournalEntry $journal): array
    {
        $outbound = $row['direction'] === InvoiceDirection::Outbound->value;
        $role = $outbound ? FinanceAccountRoleCode::Receivable : FinanceAccountRoleCode::Payable;
        $journalLines = $journal->lines->keyBy('line_number');
        $actual = '0.000000';
        $issues = [];
        if ($journal->lines->count() !== count($row['posting_lines'])) {
            $issues['count'] = 'Posted journal line count differs from the invoice posting plan';
        }
        foreach ($row['posting_lines'] as $index => $planLine) {
            $line = $journalLines->get($index + 1);
            $ledger = $line?->ledgerEntry;
            if ($line === null || $this->math->compare($line->debit, $planLine['debit']) !== 0
                || $this->math->compare($line->credit, $planLine['credit']) !== 0
                || $line->source_line_type !== ($planLine['source_line_type'] ?? null)
                || $line->source_line_id !== ($planLine['source_line_id'] ?? null)) {
                $issues['journal'] = 'Posted journal lines differ from the invoice posting plan';
            }
            if ($ledger === null || $ledger->journal_entry_id !== $journal->id || $ledger->account_id !== $line->account_id
                || $ledger->organization_unit_id !== $journal->organization_unit_id
                || $ledger->source_module !== $journal->source_module || $ledger->source_type !== $journal->source_type
                || $ledger->source_id !== $journal->source_id || $ledger->source_number !== $journal->source_number
                || $ledger->source_date?->toDateString() !== $journal->source_date?->toDateString()
                || $ledger->source_line_type !== $line->source_line_type || $ledger->source_line_id !== $line->source_line_id
                || $ledger->dimension_id !== $line->dimension_id || $ledger->entry_date->toDateString() !== $journal->journal_date->toDateString()
                || $this->math->compare($ledger->debit, $line->debit) !== 0 || $this->math->compare($ledger->credit, $line->credit) !== 0
                || $this->math->compare($ledger->base_debit, $this->math->mul($line->debit, $journal->exchange_rate)) !== 0
                || $this->math->compare($ledger->base_credit, $this->math->mul($line->credit, $journal->exchange_rate)) !== 0) {
                $issues['ledger'] = 'Posted ledger lines differ from the invoice posting plan';
            }
            if ($ledger !== null && $planLine['role'] === $role->value) {
                $net = $outbound ? $this->math->sub($ledger->debit, $ledger->credit) : $this->math->sub($ledger->credit, $ledger->debit);
                $actual = $this->math->add($actual, $net);
            }
        }
        if ($this->math->compare($row['document_total'], $actual) !== 0) {
            $issues['control'] = 'Document total differs from the GL control movement';
        }

        return [$actual, array_values($issues)];
    }

    private function issues(array $row): array
    {
        $issues = [];
        if (($row['agreement']['id'] ?? null) === null) {
            $issues[] = 'Agreement source unresolved';
        }
        if ($row['outstanding'] === null) {
            $issues[] = 'Balance record missing';
        } else {
            if ($this->math->compare($row['document_total'], $row['balance_invoice_total']) !== 0) {
                $issues[] = 'Balance record total differs from the document total';
            }
            $expected = $this->balances->remainingAmount($row['document_total'], $row['paid_amount'], $row['credit_amount']);
            if ($this->math->compare($expected, $row['outstanding']) !== 0) {
                $issues[] = 'Stored balance differs from settled document amount';
            }
            $cash = $this->math->sum(array_column($row['settlements'], 'amount'));
            if ($row['invoice_type'] !== InvoiceType::Credit->value && $this->math->compare($cash, $row['paid_amount']) !== 0) {
                $issues[] = 'Active posted payment allocations differ from recorded payments';
            }
            if ($this->math->compare($row['credit_application_total'], $row['credit_amount']) !== 0) {
                $issues[] = 'Credit allocations differ from the recorded balance';
            }
        }
        if ($row['posting_status'] !== null && $row['posting_status'] !== InvoicePostingPlanStatus::Posted->value) {
            $issues[] = 'Invoice posting plan is not posted';
        }
        if ($row['journals'] !== [] && $row['posting_reference'] === null) {
            $issues[] = 'Invoice posting plan reference missing';
        }
        if (count($row['journals']) > 1) {
            $issues[] = 'More than one posted journal exists for this document';
        }
        if ($row['journals'] === [] && (! empty($row['posting_lines']) || ! $this->math->isZero($row['document_total']))) {
            $issues[] = 'Posted journal missing';
        }
        if ($row['posting_reference'] !== null
            && ! in_array($row['posting_reference'], array_column($row['journals'], 'reference'), true)) {
            $issues[] = 'Recorded posting reference differs from posted journal';
        }
        $debit = $this->math->sum(array_column($row['journals'], 'debit'));
        $credit = $this->math->sum(array_column($row['journals'], 'credit'));
        if ($this->math->compare($debit, $credit) !== 0) {
            $issues[] = 'Journal debits and credits differ';
        }
        if ($row['journals'] !== [] && $row['posting_totals'] !== null
            && ($this->math->compare($debit, $row['posting_totals']['debit']) !== 0
                || $this->math->compare($credit, $row['posting_totals']['credit']) !== 0)) {
            $issues[] = 'Posted journal totals differ from the invoice posting plan';
        }

        return $issues;
    }
}
