/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { LoadingState } from '@/shared/components/LoadingState';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { DataTable } from '@/shared/components/DataTable';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { useApi } from '@/shared/hooks/useApi';
import { useState } from 'react';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { listEmployeeStatusHistory } from '../hrApi';

export function EmployeeStatusHistoryTab({ employeeId, employeeVersion }: { employeeId: number; employeeVersion: number }) {
    const [page, setPage] = useState(1);
    const result = useApi((signal) => listEmployeeStatusHistory(employeeId, page, signal), [employeeId, employeeVersion, page]);

    if (result.loading) return <LoadingState label="Loading status history..." />;

    return (
        <>
            <ErrorAlert error={result.error} inline />
            <DataTable
                rows={result.data?.data ?? []}
                rowKey={(row) => row.id}
                emptyMessage="No employment status changes recorded."
                columns={[
                    { key: 'changed_at', header: 'Changed at', render: (row) => formatBusinessDateTime(row.changed_at) },
                    { key: 'old_status', header: 'Previous status', render: (row) => row.old_status ? <StatusBadge status={row.old_status} /> : '—' },
                    { key: 'new_status', header: 'New status', render: (row) => <StatusBadge status={row.new_status} /> },
                    { key: 'reason', header: 'Reason', render: (row) => row.reason || '—' },
                ]}
            />
            <Pagination meta={result.data?.meta} onPageChange={setPage} />
        </>
    );
}
