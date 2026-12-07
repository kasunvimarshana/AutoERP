/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type ReactNode } from 'react';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import type { ApiCollection } from '@/shared/types/api';
import { hrPermissions } from '../hrPermissions';
import { EmployeeRelationTab } from './EmployeeRelationTab';
import { useEmployeeRelationCrud } from './useEmployeeRelationCrud';

type Field = {
    key: string;
    label: string;
    type?: 'text' | 'date' | 'checkbox' | 'select' | 'file';
    options?: string[];
    accept?: string;
    hint?: string;
};

export function SimpleEmployeeRelationTab<T extends { id: number; row_version: number }, P extends object>({
    employeeId,
    title,
    api,
    fields,
    defaults,
    tableFields,
    rowAction,
}: {
    employeeId: number;
    title: string;
    fields: Field[];
    defaults: P;
    tableFields: string[];
    rowAction?: (row: T) => ReactNode;
    api: {
        list: (id: number, page: number, signal: AbortSignal) => Promise<ApiCollection<T>>;
        create: (id: number, payload: P) => Promise<T>;
        update: (id: number, rowId: number, payload: P, expectedVersion: number) => Promise<T>;
        remove: (id: number, rowId: number, expectedVersion: number) => Promise<unknown>;
    };
}) {
    const auth = useAuth();
    const canManage = hasPermission(auth, hrPermissions.employeesUpdate);
    const crud = useEmployeeRelationCrud<T, P>(employeeId, api);
    const [draft, setDraft] = useState<P>(defaults);

    const startCreate = () => {
        setDraft({ ...defaults });
        crud.startCreate();
    };

    const startEdit = (row: T) => {
        const rowValues = row as Record<string, unknown>;
        const nextDraft = { ...defaults } as Record<string, unknown>;
        for (const field of fields) {
            if (field.key in rowValues) nextDraft[field.key] = rowValues[field.key];
        }
        setDraft(nextDraft as P);
        crud.startEdit(row);
    };

    const values = draft as Record<string, unknown>;

    return (
        <EmployeeRelationTab
            title={title}
            fields={tableFields}
            result={crud}
            open={crud.open}
            editing={crud.editing}
            submitting={crud.submitting}
            actionError={crud.actionError}
            canManage={canManage}
            onCreate={startCreate}
            onEdit={startEdit}
            onDelete={crud.destroy}
            rowAction={rowAction}
            onClose={crud.close}
            onSubmit={() => void crud.submit(draft)}
        >
            <div className="grid gap-3 md:grid-cols-2">
                {fields.map((field) => field.type === 'checkbox'
                    ? (
                        <label key={field.key} className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={Boolean(values[field.key])}
                                onChange={(event) => setDraft({ ...draft, [field.key]: event.target.checked })}
                            />
                            {field.label}
                        </label>
                    )
                    : field.type === 'select'
                        ? (
                            <Select
                                key={field.key}
                                label={field.label}
                                value={String(values[field.key] ?? '')}
                                options={(field.options ?? []).map((value) => ({ value, label: value.replaceAll('_', ' ') }))}
                                onChange={(event) => setDraft({ ...draft, [field.key]: event.target.value })}
                            />
                        )
                        : field.type === 'file' ? (
                            <Input key={field.key} label={field.label} type="file" accept={field.accept} hint={field.hint}
                                onChange={(event) => setDraft({ ...draft, [field.key]: event.target.files?.[0] ?? null })}
                            />
                        ) : (
                            <Input
                                key={field.key}
                                label={field.label}
                                type={field.type === 'date' ? 'date' : 'text'}
                                value={String(values[field.key] ?? '')}
                                onChange={(event) => setDraft({ ...draft, [field.key]: event.target.value })}
                            />
                        ))}
            </div>
        </EmployeeRelationTab>
    );
}
