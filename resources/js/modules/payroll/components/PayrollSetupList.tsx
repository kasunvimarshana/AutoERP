/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { ReactNode } from 'react';
import type { ApiError } from '@/shared/api/apiError';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import type { PaginationMeta } from '@/shared/types/pagination';

export function PayrollSetupList<T extends { id: number }>({ response, loading, error, empty, onPageChange, render }: {
    response: { data: T[]; meta: PaginationMeta } | null;
    loading: boolean;
    error: ApiError | null;
    empty: string;
    onPageChange: (page: number) => void;
    render: (record: T) => ReactNode;
}) {
    if (loading) return <LoadingState label="Loading payroll setup…" />;
    if (error) return <ErrorAlert error={error} inline />;
    if (!response?.data.length) return <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">{empty}</p>;

    return (
        <>
            <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
                {response.data.map((record) => <li key={record.id}>{render(record)}</li>)}
            </ul>
            <Pagination meta={response.meta} onPageChange={onPageChange} />
        </>
    );
}

export function PayrollSetupRecord({ title, detail, active, actions, children }: {
    title: string;
    detail: string;
    active: boolean;
    actions?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <article className="p-4 sm:p-5">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="wrap-anywhere font-semibold text-slate-900">{title}</h3>
                        <StatusBadge status={active ? 'active' : 'inactive'} />
                    </div>
                    <p className="mt-1 wrap-anywhere text-sm text-slate-600">{detail}</p>
                </div>
                {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
            </div>
            {children}
        </article>
    );
}
