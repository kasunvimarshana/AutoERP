/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import type { PaginationMeta } from '@/shared/types/pagination';
import { formatMoney } from '@/shared/utils/formatMoney';
import { PayslipStatement } from './components/PayslipStatement';
import { getPayslip, getPayslipPage } from './payrollApi';
import type { Payslip } from './payrollTypes';

export default function EmployeePayslipPage() {
    const [payslips, setPayslips] = useState<Payslip[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [page, setPage] = useState(1);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [refresh, setRefresh] = useState(0);
    const [loading, setLoading] = useState(true);
    const [listError, setListError] = useState<string>();
    const [selectedId, setSelectedId] = useState<number>();
    const [detailRefresh, setDetailRefresh] = useState(0);
    const [payslip, setPayslip] = useState<Payslip>();
    const [detailError, setDetailError] = useState<string>();
    const statement = useRef<HTMLElement>(null);

    useEffect(() => {
        const request = new AbortController();
        getPayslipPage({ search: search || undefined, page }, request.signal)
            .then(({ data, meta }) => {
                if (request.signal.aborted) return;
                setPayslips(data);
                setMeta(meta);
            })
            .catch((error: unknown) => {
                if (request.signal.aborted) return;
                setListError(toApiError(error).message);
                setMeta(undefined);
            })
            .finally(() => {
                if (!request.signal.aborted) setLoading(false);
            });
        return () => request.abort();
    }, [page, search, refresh]);

    useEffect(() => {
        if (selectedId === undefined) return;
        const request = new AbortController();
        getPayslip(selectedId, request.signal)
            .then((result) => {
                if (!request.signal.aborted) setPayslip(result);
            })
            .catch((error: unknown) => {
                if (!request.signal.aborted) setDetailError(toApiError(error).message);
            });
        return () => request.abort();
    }, [selectedId, detailRefresh]);

    useEffect(() => {
        if (payslip) statement.current?.focus();
    }, [payslip]);

    function changeList(nextPage: number, query: string) {
        setSelectedId(undefined);
        setPayslip(undefined);
        setDetailError(undefined);
        setListError(undefined);
        setLoading(true);
        setPage(nextPage);
        setSearch(query);
        setRefresh((current) => current + 1);
    }

    function submitSearch(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        changeList(1, searchInput.trim());
    }

    function viewPayslip(id: number) {
        if (selectedId === id) {
            if (payslip) statement.current?.focus();
            return;
        }
        setPayslip(undefined);
        setDetailError(undefined);
        setSelectedId(id);
    }

    return (
        <div className="min-w-0 space-y-6 p-4 sm:p-6 print:p-0">
            <h1 className="text-2xl font-semibold tracking-tight text-slate-900 print:hidden">Employee payslips</h1>

            <div className="grid min-w-0 gap-6 lg:grid-cols-[minmax(15rem,1fr)_minmax(0,2fr)] print:block">
                <section aria-label="Payslip search results" className="min-w-0 self-start rounded-lg border border-slate-200 bg-white shadow-sm print:hidden">
                    <form onSubmit={submitSearch} className="space-y-3 border-b border-slate-200 p-4">
                        <Input label="Search payslips" value={searchInput} maxLength={100}
                            onChange={(event) => setSearchInput(event.target.value)}
                            hint="Enter an employee name, employee number, pay run, or payslip number." />
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" size="sm">Search</Button>
                            {search && <Button size="sm" variant="secondary" onClick={() => {
                                setSearchInput('');
                                changeList(1, '');
                            }}>Clear search</Button>}
                        </div>
                    </form>

                    {loading ? <p role="status" className="p-4 text-sm text-slate-600">Loading payslips…</p>
                        : listError ? (
                            <div role="alert" className="space-y-3 p-4 text-sm text-rose-700">
                                <p>{listError}</p>
                                <Button size="sm" variant="secondary" onClick={() => changeList(page, search)}>Retry search</Button>
                            </div>
                        ) : payslips.length === 0 ? (
                            <p className="p-4 text-sm text-slate-600">No payslips found.</p>
                        ) : (
                            <ul className="max-h-96 divide-y divide-slate-200 overflow-y-auto">
                                {payslips.map((slip) => (
                                    <li key={slip.id}>
                                        <button type="button" aria-current={selectedId === slip.id ? 'true' : undefined}
                                            onClick={() => viewPayslip(slip.id)}
                                            className="block w-full space-y-1 px-4 py-3 text-left text-sm hover:bg-slate-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600 aria-[current=true]:bg-blue-50">
                                            <span className="block break-words font-semibold text-slate-900">{slip.employee?.display_name ?? 'Employee record unavailable'}</span>
                                            <span className="flex flex-wrap justify-between gap-1 text-xs text-slate-600">
                                                <span className="break-words font-mono">{slip.payslip_number}</span>
                                                <span className="capitalize">{slip.status}</span>
                                            </span>
                                            <span className="block text-xs tabular-nums text-slate-700">Net pay {formatMoney(slip.net_pay, '')}</span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    {meta && meta.last_page > 1 && (
                        <div className="border-t border-slate-200 px-4 pb-4">
                            <Pagination meta={meta} disabled={loading} onPageChange={(next) => changeList(next, search)} />
                        </div>
                    )}
                </section>

                {payslip ? <article ref={statement} tabIndex={-1} aria-labelledby="payslip-heading" className="min-w-0 scroll-mt-20">
                    <div className="mb-3 flex justify-end print:hidden">
                        <Button variant="secondary" onClick={() => window.print()}>Print payslip</Button>
                    </div>
                    <PayslipStatement payslip={payslip} />
                </article> : (
                    <div className="self-start rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600 print:hidden">
                        {detailError ? <div role="alert" className="space-y-3 text-rose-700">
                            <p>{detailError}</p>
                            <Button size="sm" variant="secondary" onClick={() => {
                                setDetailError(undefined);
                                setDetailRefresh((current) => current + 1);
                            }}>Retry payslip</Button>
                        </div>
                            : selectedId !== undefined ? <p role="status">Loading payslip…</p>
                                : <p>Select a payslip to view the statement.</p>}
                    </div>
                )}
            </div>
        </div>
    );
}
