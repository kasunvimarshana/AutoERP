/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { ReactNode } from 'react';
import { Button } from '@/shared/components/Button';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { FormDrawer } from '@/shared/components/Drawer';
import { Pagination } from '@/shared/components/Pagination';
import type { ApiError } from '@/shared/api/apiError';
import type { ApiCollection } from '@/shared/types/api';
import { humanize, readableRelation } from '@/shared/utils/object';

export function EmployeeRelationTab<T extends { id: number }>({ title, fields, result, open, editing, submitting, actionError, canManage, onCreate, onEdit, onDelete, rowAction, onClose, onSubmit, children }: {
    title: string; fields: string[]; result: { data: ApiCollection<T> | null; loading: boolean; error: ApiError | null; page: number; setPage: (page: number) => void; confirmDialog?: ReactNode };
    open: boolean; editing: T | null; submitting: boolean; actionError: ApiError | null; canManage: boolean; onCreate: () => void; onEdit?: (row: T) => void; onDelete?: (row: T) => void; rowAction?: (row: T) => ReactNode; onClose: () => void; onSubmit: () => void; children: ReactNode;
}) {
    const columns: DataColumn<T>[] = fields.map((field) => ({
        key: field,
        header: humanize(field),
        render: (row: T) => renderRelationValue((row as Record<string, unknown>)[field]),
    }));

    if (rowAction || (canManage && (onEdit || onDelete))) {
        columns.push({
            key: 'actions',
            header: 'Actions',
            className: 'text-right',
            render: (row: T) => <div className="flex flex-wrap items-center justify-end gap-2">
                {rowAction?.(row)}
                {canManage && <RelationActions edit={onEdit ? () => onEdit(row) : undefined} remove={onDelete ? () => onDelete(row) : undefined} />}
            </div>,
        });
    }

    return <div className="space-y-4">
        {canManage && <div className="flex justify-end"><Button onClick={onCreate}>Add {title}</Button></div>}
        <ErrorAlert error={result.error ?? (!open ? actionError : null)} inline />
        {result.loading ? <LoadingState label={`Loading ${title.toLowerCase()}...`} /> : <>
            <DataTable rows={result.data?.data ?? []} columns={columns} rowKey={(row) => row.id} emptyMessage={`No ${title.toLowerCase()} records yet.`} />
            <Pagination meta={result.data?.meta} onPageChange={result.setPage} />
        </>}
        {canManage && <FormDrawer open={open} title={`${editing ? 'Edit' : 'Add'} ${title}`} onClose={onClose}><div className="space-y-4"><ErrorAlert error={actionError} inline />{children}<div className="flex justify-end"><Button loading={submitting} onClick={onSubmit}>Save {title.toLowerCase()}</Button></div></div></FormDrawer>}
        {result.confirmDialog}
    </div>;
}

function renderRelationValue(value: unknown): string {
    if (value === null || value === undefined || value === '') return '-';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'object') return readableRelation(value);
    return String(value);
}

function RelationActions({ edit, remove }: { edit?: () => void; remove?: () => void }) {
    return <div className="flex items-center justify-end gap-2">{edit && <button type="button" className="rounded-md px-2.5 py-1 text-xs font-semibold text-blue-600 transition hover:bg-blue-50 hover:text-blue-700 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-blue-500" onClick={edit}>Edit</button>}{remove && <button type="button" className="rounded-md px-2.5 py-1 text-xs font-semibold text-rose-600 transition hover:bg-rose-50 hover:text-rose-700 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-rose-500" onClick={remove}>Delete</button>}</div>;
}
