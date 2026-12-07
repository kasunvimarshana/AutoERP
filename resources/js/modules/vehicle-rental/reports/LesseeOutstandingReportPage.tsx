/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { lookupApi } from '@/shared/api/lookupApi';
import { LookupSelect } from '@/shared/components/LookupSelect';
import type { NamedResource } from '@/shared/types/common';
import { searchCustomerAgreements } from '../agreementApi';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Panel } from '@/shared/components/Panel';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { toApiError } from '@/shared/api/apiError';
import {
    exportRentalReport,
    fetchLesseeOutstandingReport,
    LesseeOutstandingReportParams,
} from '../rentalReportsApi';
import { useRentalReport } from './useRentalReport';

export default function LesseeOutstandingReportPage() {
    const [customer, setCustomer] = useState<NamedResource | null>(null);
    const [agreement, setAgreement] = useState<NamedResource | null>(null);
    const [params, setParams] = useState<LesseeOutstandingReportParams>({
        aging_bucket: 'all',
    });

    const { appliedFilters, data, error, hasPendingFilters, loading, run, setError } = useRentalReport(params, fetchLesseeOutstandingReport);
    const pendingFilters = hasPendingFilters(params);
    const [busyExport, setBusyExport] = useState<'print' | 'pdf' | null>(null);

    const handleExport = async (format: 'print' | 'pdf') => {
        if (!data) return;
        setBusyExport(format);
        setError(null);
        const preview = format === 'print' ? window.open('', '_blank') : null;
        if (preview) {
            preview.document.title = 'Preparing report…';
            preview.document.body.textContent = 'Preparing report…';
        }
        try {
            const cutoff = data.header.as_of_date;
            await exportRentalReport('lessee-outstanding', { ...appliedFilters, as_of_date: cutoff }, format, preview, `lessee-outstanding-${cutoff}.${format === 'pdf' ? 'pdf' : 'html'}`);
        } catch (e) {
            preview?.close();
            setError(toApiError(e));
        } finally {
            setBusyExport(null);
        }
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        run(params);
    };

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Lessee's Outstanding Age Analysis"
                description="Receivables aging analysis for commercial vehicle rentals grouped by customer, agreement, and individual vehicle."
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <LinkButton
                            to="/vehicle-rental/reports"
                            variant="secondary"
                            size="sm"
                        >
                            &larr; Reports Hub
                        </LinkButton>
                        {data && (
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    disabled={busyExport !== null || pendingFilters}
                                    loading={busyExport === 'print'}
                                    onClick={() => void handleExport('print')}
                                >
                                    Print Preview
                                </Button>
                                <Button
                                    type="button"
                                    disabled={busyExport !== null || pendingFilters}
                                    loading={busyExport === 'pdf'}
                                    onClick={() => void handleExport('pdf')}
                                >
                                    Download PDF
                                </Button>
                            </>
                        )}
                    </div>
                }
            />

            {/* Filter Parameter Form */}
            <Panel title="Report As-Of Date & Filter">
                <form onSubmit={handleSubmit} className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 items-end">
                    <Input
                        type="date"
                        label="As-Of Date"
                        value={params.as_of_date ?? data?.header.as_of_date ?? ''}
                        onChange={e => setParams(p => ({ ...p, as_of_date: e.target.value }))}
                        max={data?.header.report_today}
                        error={error?.fields.as_of_date?.[0]}
                        required
                    />
                    <Select
                        label="Aging Category"
                        value={params.aging_bucket}
                        onChange={e => setParams(p => ({ ...p, aging_bucket: e.target.value as LesseeOutstandingReportParams['aging_bucket'] }))}
                        options={[
                            { value: 'all', label: 'All Outstanding Invoices' },
                            { value: '0_30', label: '0–30 days' },
                            { value: '31_60', label: '31–60 days' },
                            { value: '61_90', label: '61–90 days' },
                            { value: '90_plus', label: '91 days or more' },
                        ]}
                        placeholder={null}
                    />
                    <LookupSelect label="Customer" value={customer} search={lookupApi.customers} onChange={item => {
                        setCustomer(item);
                        setParams(filters => ({ ...filters, customer_id: item?.id }));
                    }} />
                    <LookupSelect label="Customer agreement" value={agreement} search={searchCustomerAgreements} onChange={item => {
                        setAgreement(item);
                        setParams(filters => ({ ...filters, agreement_id: item?.id }));
                    }} />
                    <div className="flex items-end">
                        <Button
                            type="submit"
                            disabled={loading}
                            loading={loading}
                            className="w-full"
                        >
                            Recalculate Aging
                        </Button>
                    </div>
                </form>
            </Panel>

            <ErrorAlert error={error} inline />
            {data && pendingFilters && <p className="text-sm text-slate-600">Generate the report to apply the edited filters before exporting.</p>}

            {data && (
                <>
                    {/* KPI Metrics */}
                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Lessees with Open Balances</div>
                            <div className="mt-1 text-2xl font-bold text-slate-900">{data.summary.total_lessees_count}</div>
                        </div>
                        <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-blue-700">Open Invoices</div>
                            <div className="mt-1 text-2xl font-bold text-blue-900">{data.summary.total_invoices_count}</div>
                        </div>
                    </div>
                    <Panel title="Total Outstanding">
                        <p className="mb-3 text-sm text-slate-600">Open balances are aged from the invoice date. The due date is shown separately.</p>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead><tr>{['Currency', 'Invoiced', 'Outstanding', '0–30 days', '31–60 days', '61–90 days', '91+ days'].map(label =>
                                    <th key={label} scope="col" className="px-3 py-2">{label}</th>)}</tr></thead>
                                <tbody>{data.summary.by_currency.map(row => <tr key={row.currency_code} className="border-t border-slate-200">
                                    {[row.currency_code || 'Unknown', row.original_amount, row.balance_amount, row.buckets['0_30'],
                                        row.buckets['31_60'], row.buckets['61_90'], row.buckets['90_plus']].map((value, index) =>
                                        <td key={index} className="px-3 py-2 tabular-nums">{value}</td>)}
                                </tr>)}</tbody>
                            </table>
                        </div>
                    </Panel>

                    {/* Grouped Tables per Lessee */}
                    <div className="space-y-4">
                        {(data.groups ?? []).length === 0 ? (
                            <Panel>
                                <div className="py-8 text-center text-sm text-slate-500">
                                    No outstanding lessee balances found for the selected as-of date.
                                </div>
                            </Panel>
                        ) : (
                            (data.groups ?? []).map(grp => (
                                <div key={`${grp.customer_id}-${grp.currency_code}`} className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between border-b border-slate-200 bg-slate-50 px-4 py-3">
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono text-xs font-bold text-slate-500">{grp.lessee_code}</span>
                                            <span className="text-sm font-bold text-slate-900">{grp.lessee_name} · {grp.currency_code || 'Unknown currency'}</span>
                                        </div>
                                        <div className="text-xs text-slate-500 flex items-center gap-3 mt-1 sm:mt-0">
                                            {grp.phone && <span>Tel: <strong className="text-slate-700">{grp.phone}</strong></span>}
                                            {grp.contact_person && <span>Contact: <strong className="text-slate-700">{grp.contact_person}</strong></span>}
                                        </div>
                                    </div>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-200 bg-slate-100/50 text-slate-600">
                                                    <th className="py-2 px-3 font-semibold">Txn. Type</th>
                                                    <th className="py-2 px-3 font-semibold text-center">Invoice date / due date</th>
                                                    <th className="py-2 px-3 font-semibold">Invoice No</th>
                                                    <th className="py-2 px-3 font-semibold">Agreement / Duration</th>
                                                    <th className="py-2 px-3 font-semibold">Vehicle No</th>
                                                    <th className="py-2 px-3 font-semibold text-right">Original Amount</th>
                                                    <th className="py-2 px-3 font-semibold text-right">Balance Amount</th>
                                                    <th className="py-2 px-3 font-semibold text-center">Invoice age</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {(grp.invoices ?? []).map(inv => (
                                                    <tr key={inv.invoice_id} className="hover:bg-slate-50/60">
                                                        <td className="py-2 px-3 text-slate-600">{inv.txn_type}</td>
                                                        <td className="py-2 px-3 text-center text-slate-700">{inv.invoice_date}{inv.due_date && <span className="block text-slate-500">{inv.due_date}</span>}</td>
                                                        <td className="py-2 px-3 font-bold text-blue-600">
                                                            <Link to={`/invoices/${inv.invoice_id}`} className="hover:underline">
                                                                {inv.invoice_number}
                                                            </Link>
                                                        </td>
                                                        <td className="py-2 px-3 text-slate-700">{inv.agreement_reference}<span className="block text-slate-500">{inv.agreement_duration !== inv.agreement_reference ? inv.agreement_duration : null}</span></td>
                                                        <td className="py-2 px-3 font-semibold text-slate-800">{inv.vehicle_no}</td>
                                                        <td className="py-2 px-3 text-right font-mono text-slate-700">
                                                            {inv.original_amount}
                                                        </td>
                                                        <td className="py-2 px-3 text-right font-mono font-bold text-slate-900">
                                                            {inv.balance_amount}
                                                        </td>
                                                        <td className="py-2 px-3 text-center font-semibold">
                                                            <span className={inv.age_days > 90 ? 'text-rose-600 font-bold' : inv.age_days > 30 ? 'text-amber-600' : 'text-slate-700'}>
                                                                {inv.age_days}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                ))}
                                                <tr className="bg-slate-50 font-bold border-t border-slate-300">
                                                    <td colSpan={5} className="py-2.5 px-3 text-right uppercase text-slate-600 text-[11px]">
                                                        Subtotal for {grp.lessee_name}:
                                                    </td>
                                                    <td className="py-2.5 px-3 text-right font-mono text-slate-700">
                                                        {grp.subtotal_original_amount}
                                                    </td>
                                                    <td className="py-2.5 px-3 text-right font-mono text-rose-700">
                                                        {grp.subtotal_balance_amount}
                                                    </td>
                                                    <td></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            ))
                        )}

                    </div>
                </>
            )}
        </div>
    );
}
