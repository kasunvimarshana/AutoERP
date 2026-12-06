/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState, type Dispatch, type ReactNode, type SetStateAction } from 'react';
import { toApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Panel } from '@/shared/components/Panel';
import { Tabs, type TabItem } from '@/shared/components/Tabs';
import { exportRentalReport, type RentalFinancialReportData, type RentalPeriodFilters } from '../rentalReportsApi';
import { useRentalReport } from './useRentalReport';

interface Props<Filters extends RentalPeriodFilters, Tab extends string> {
    endpoint: string;
    filenamePrefix?: string;
    title: string;
    initialFilters: Filters;
    fetchReport: (filters: Filters, signal?: AbortSignal) => Promise<RentalFinancialReportData>;
    dateLabels?: [string, string];
    renderFilters?: (filters: Filters, update: Dispatch<SetStateAction<Filters>>) => ReactNode;
    tabs?: TabItem<Tab>[];
    activeTab?: Tab;
}

export function FinancialReportPage<Filters extends RentalPeriodFilters, Tab extends string>({
    endpoint, filenamePrefix = endpoint, title, initialFilters, fetchReport, dateLabels = ['Start date', 'End date'], renderFilters, tabs, activeTab,
}: Props<Filters, Tab>) {
    const [filters, setFilters] = useState(initialFilters);
    const [tab, setTab] = useState(activeTab);
    const [exporting, setExporting] = useState<'print' | 'pdf' | null>(null);
    const { data, appliedFilters, hasPendingFilters, loading, error, run, setError } = useRentalReport(initialFilters, fetchReport);
    const pending = hasPendingFilters({ ...filters, page: appliedFilters.page });
    const pagination = data?.pagination;

    function selectTab(nextTab: Tab) {
        if (nextTab === tab) return;
        setTab(nextTab);
        setFilters(current => ({ ...current, report_type: nextTab }));
        run({ ...appliedFilters, report_type: nextTab, page: undefined });
    }

    async function exportReport(format: 'print' | 'pdf') {
        setExporting(format);
        setError(null);
        const preview = format === 'print' ? window.open('', '_blank') : null;
        if (preview) {
            preview.document.title = 'Preparing report';
            preview.document.body.textContent = 'Preparing report…';
        }
        try {
            const params = Object.fromEntries(Object.entries(appliedFilters).filter(([key]) => key !== 'page'));
            const variant = tab ? `-${tab.replaceAll('_', '-')}` : '';
            await exportRentalReport(endpoint, params, format, preview, `${filenamePrefix}${variant}-${appliedFilters.start_date}-to-${appliedFilters.end_date}.${format === 'pdf' ? 'pdf' : 'html'}`);
        } catch (failure) {
            preview?.close();
            setError(toApiError(failure));
        } finally {
            setExporting(null);
        }
    }

    return (
        <div className="space-y-6">
            <ContentHeader title={title} actions={
                <div className="flex flex-wrap gap-2">
                    <LinkButton to="/vehicle-rental/reports" variant="secondary">Reports Hub</LinkButton>
                    {data && <>
                        <Button variant="secondary" disabled={pending || exporting !== null} loading={exporting === 'print'} onClick={() => void exportReport('print')}>Print Preview</Button>
                        <Button disabled={pending || exporting !== null} loading={exporting === 'pdf'} onClick={() => void exportReport('pdf')}>Download PDF</Button>
                    </>}
                </div>
            } />
            <Panel title="Filters">
                <form className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-4" onSubmit={event => {
                    event.preventDefault();
                    run({ ...filters, page: undefined });
                }}>
                    <Input label={dateLabels[0]} type="date" required value={filters.start_date} max={filters.end_date} error={error?.fields.start_date?.[0]}
                        onChange={event => setFilters(previous => ({ ...previous, start_date: event.target.value }))} />
                    <Input label={dateLabels[1]} type="date" required value={filters.end_date} min={filters.start_date} error={error?.fields.end_date?.[0]}
                        onChange={event => setFilters(previous => ({ ...previous, end_date: event.target.value }))} />
                    {renderFilters?.(filters, setFilters)}
                    <div><Button type="submit" loading={loading}>Generate Report</Button></div>
                </form>
            </Panel>
            {tabs && tab && <Tabs id={endpoint} tabs={tabs} active={tab} onChange={selectTab} ariaLabel="Report views" />}
            <ErrorAlert error={error} inline />
            {loading && <p role="status" className="text-sm text-slate-600">Generating report…</p>}
            {data && <div className="space-y-5" role={tab ? 'tabpanel' : undefined}
                id={tab ? `${endpoint}-${tab}-panel` : undefined} aria-labelledby={tab ? `${endpoint}-${tab}-tab` : undefined}>
                <p className="text-sm text-slate-600">{data.header.company_name} · {data.header.duration} · Generated {data.header.report_date}</p>
                <p className="text-sm text-slate-700">{data.description}</p>
                {pending && <p className="text-sm text-slate-600">Generate the report to apply the edited filters before exporting.</p>}
                {data.tables.map(table => <Panel key={table.title} title={table.title}>
                    {table.rows.length ? <div className="overflow-x-auto">
                        <table className="w-full border-collapse text-sm" aria-label={table.title}>
                            <thead className="bg-slate-50 text-slate-700"><tr>
                                {table.columns.map((column, index) => <th key={column} scope="col" className={`px-3 py-2 ${table.numeric[index] ? 'text-right' : 'text-left'}`}>{column}</th>)}
                            </tr></thead>
                            <tbody>{table.rows.map((row, index) => <tr key={index} className="border-b border-slate-200 last:border-b-0">
                                {row.map((value, column) => <td key={column} className={`px-3 py-2 text-slate-800 ${table.numeric[column] ? 'whitespace-nowrap text-right tabular-nums' : ''}`}>{value}</td>)}
                            </tr>)}</tbody>
                        </table>
                    </div> : <p className="py-2 text-sm text-slate-600">No matching records.</p>}
                </Panel>)}
                {pagination && pagination.total > pagination.per_page && <nav aria-label="Report pages" className="flex items-center gap-3">
                    <Button variant="secondary" disabled={pending || pagination.page <= 1}
                        onClick={() => run({ ...appliedFilters, page: pagination.page - 1 })}>Previous</Button>
                    <span className="text-sm">Page {pagination.page} of {Math.ceil(pagination.total / pagination.per_page)}</span>
                    <Button variant="secondary" disabled={pending || pagination.page * pagination.per_page >= pagination.total}
                        onClick={() => run({ ...appliedFilters, page: pagination.page + 1 })}>Next</Button>
                </nav>}
            </div>}
        </div>
    );
}
