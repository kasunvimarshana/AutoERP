/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { humanize } from '@/shared/utils/object';
import { listAttendanceAdjustments } from '../../hrApi';

export function AttendanceAdjustmentHistory({ recordId }: { recordId: number }) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState(1);
    const history = useApi((signal) => listAttendanceAdjustments(recordId, page, signal), [recordId, page], open);

    return (
        <details className="rounded-lg border border-slate-200 p-3" onToggle={(event) => setOpen(event.currentTarget.open)}>
            <summary className="cursor-pointer rounded-sm text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-blue-600">Adjustment history</summary>
            {open && <div className="mt-3">
                <ErrorAlert error={history.error} inline />
                {history.loading && <LoadingState label="Loading adjustment history…" />}
                {history.data && (
                    <>
                        <ol className="divide-y divide-slate-200">
                            {history.data.data.map((adjustment) => (
                                <li key={adjustment.id} className="space-y-1 py-3 text-sm text-slate-700">
                                    <p className="wrap-anywhere font-medium text-slate-900">{adjustment.adjustment_reason}</p>
                                    <p>{formatBusinessDateTime(adjustment.created_at)}</p>
                                    {adjustment.adjuster && <p>{[adjustment.adjuster.first_name, adjustment.adjuster.last_name].filter(Boolean).join(' ')}</p>}
                                    <p>{humanize(adjustment.previous_status)} → {humanize(adjustment.new_status)}</p>
                                    <p>Worked {adjustment.previous_worked_minutes} → {adjustment.new_worked_minutes} min</p>
                                    <p>Overtime {adjustment.previous_overtime_minutes} → {adjustment.new_overtime_minutes} min</p>
                                </li>
                            ))}
                        </ol>
                        <Pagination meta={history.data.meta} onPageChange={setPage} disabled={history.loading} />
                    </>
                )}
            </div>}
        </details>
    );
}
