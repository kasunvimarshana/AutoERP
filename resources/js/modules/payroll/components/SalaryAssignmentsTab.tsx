/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { createAssignment, getPayrollAssignment, paginatePayrollAssignments, updateAssignment } from '../payrollApi';
import type { EmployeeSalaryAssignment, SalaryStructure } from '../payrollTypes';
import { PayrollEmployeeSelect } from './PayrollEmployeeSelect';
import { PayrollSalaryStructureSelect } from './PayrollSalaryStructureSelect';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type Draft = Pick<EmployeeSalaryAssignment, 'base_salary' | 'hourly_rate' | 'payment_method' | 'effective_from' | 'is_active'> & {
    employee: EmployeeIdentity | null;
    structure: SalaryStructure | null;
    effective_to: string;
    bank_name: string;
    bank_account_number: string;
};

export function SalaryAssignmentsTab({ canManage }: { canManage: boolean }) {
    const [filter, setFilter] = useState<EmployeeIdentity | null>(null);
    const [page, setPage] = useState(1);
    const results = useApi((signal) => paginatePayrollAssignments(page, filter?.id, signal), [page, filter?.id]);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [editing, setEditing] = useState<EmployeeSalaryAssignment | null>(null);
    const [openingId, setOpeningId] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [listError, setListError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');

    function open(assignment: EmployeeSalaryAssignment | null) {
        setEditing(assignment);
        setError(null);
        setDraft({
            employee: assignment?.employee ?? filter, structure: assignment?.structure ?? null,
            base_salary: assignment?.base_salary ?? '', hourly_rate: assignment?.hourly_rate ?? '',
            effective_from: assignment?.effective_from.slice(0, 10) ?? businessDateInputValue(),
            effective_to: assignment?.effective_to?.slice(0, 10) ?? '', is_active: assignment?.is_active ?? true,
            payment_method: assignment?.payment_method ?? 'bank_transfer',
            bank_name: assignment?.bank_name ?? '', bank_account_number: assignment?.bank_account_number ?? '',
        });
    }

    async function loadForEdit(assignment: EmployeeSalaryAssignment) {
        if (openingId !== null) return;
        setOpeningId(assignment.id);
        setListError(null);
        try {
            open(await getPayrollAssignment(assignment.id));
        } catch (failure) {
            setListError(toApiError(failure));
        } finally {
            setOpeningId(null);
        }
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving || (!editing && (!draft.employee || !draft.structure))) return;
        setSaving(true);
        setError(null);
        const payload = {
            base_salary: draft.base_salary, hourly_rate: draft.hourly_rate || 0, effective_from: draft.effective_from,
            effective_to: draft.effective_to || null, is_active: draft.is_active, payment_method: draft.payment_method,
            bank_name: draft.bank_name.trim() || null, bank_account_number: draft.bank_account_number.trim() || null,
        };
        try {
            if (editing) {
                const changedStructure = draft.structure && draft.structure.id !== editing.salary_structure_id
                    ? { salary_structure_id: draft.structure.id } : {};
                await updateAssignment(editing.id, { ...payload, ...changedStructure, expected_version: editing.row_version });
            } else {
                await createAssignment({ ...payload, employee_id: draft.employee?.id, salary_structure_id: draft.structure?.id });
            }
            setNotice(editing ? 'Salary assignment updated.' : 'Salary assigned.');
            setDraft(null);
            results.reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    return (
        <div className="space-y-4">
            {canManage && <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <PayrollEmployeeSelect label="Filter by employee" assignmentScope value={filter} onChange={(employee) => { setFilter(employee); setPage(1); }} />
                <Button onClick={() => open(null)} disabled={openingId !== null}>Assign salary</Button>
            </div>}
            <ErrorAlert error={listError} inline />
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No salary assignments found." onPageChange={setPage}
                render={(assignment) => <PayrollSetupRecord title={assignment.employee?.display_name ?? 'Archived employee'}
                    detail={`${assignment.employee?.employee_number ?? ''} · ${assignment.structure?.name ?? 'Archived salary structure'}`}
                    active={assignment.is_active} actions={canManage && <Button variant="secondary" loading={openingId === assignment.id}
                        disabled={openingId !== null} onClick={() => void loadForEdit(assignment)}>Edit</Button>}>
                    <p className="mt-2 text-sm text-slate-700">{formatBusinessDate(assignment.effective_from.slice(0, 10))} to {assignment.effective_to
                        ? formatBusinessDate(assignment.effective_to.slice(0, 10)) : 'present'}</p>
                    <p className="mt-1 text-sm text-slate-700">Base salary {assignment.base_salary}</p>
                </PayrollSetupRecord>} />
            <Modal open={draft !== null} title={editing ? 'Edit salary assignment' : 'Assign salary'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline />
                    {editing ? <p className="font-medium">{editing.employee?.display_name ?? 'Archived employee'}</p>
                        : <PayrollEmployeeSelect assignmentScope value={draft.employee} onChange={(employee) => setDraft({ ...draft, employee })} error={fieldError(error, 'employee_id')} />}
                    <PayrollSalaryStructureSelect value={draft.structure} onChange={(structure) => setDraft({ ...draft, structure })}
                        error={fieldError(error, 'salary_structure_id')} required={!editing} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Base salary" type="number" value={draft.base_salary} min={0} step="0.000001" required
                            onChange={(event) => setDraft({ ...draft, base_salary: event.target.value })} error={fieldError(error, 'base_salary')} />
                        <Input label="Hourly rate" type="number" value={draft.hourly_rate} min={0} step="0.000001"
                            onChange={(event) => setDraft({ ...draft, hourly_rate: event.target.value })} error={fieldError(error, 'hourly_rate')} />
                        <Input label="Effective from" type="date" required value={draft.effective_from} max={draft.effective_to || undefined}
                            onChange={(event) => setDraft({ ...draft, effective_from: event.target.value })} error={fieldError(error, 'effective_from')} />
                        <Input label="Effective through" type="date" value={draft.effective_to} min={draft.effective_from}
                            onChange={(event) => setDraft({ ...draft, effective_to: event.target.value })} error={fieldError(error, 'effective_to')} />
                    </div>
                    <p className="text-sm text-slate-600">For a pay change, end the previous assignment the day before the new one begins. Align the change with a pay period boundary.</p>
                    <Select label="Payment method" value={draft.payment_method} options={[
                        { value: 'bank_transfer', label: 'Bank transfer' }, { value: 'cash', label: 'Cash' }, { value: 'cheque', label: 'Cheque' },
                    ]} onChange={(event) => setDraft({ ...draft, payment_method: event.target.value })} />
                    {draft.payment_method === 'bank_transfer' && <details className="space-y-3 rounded-lg border border-slate-200 p-3">
                        <summary className="cursor-pointer text-sm font-medium">Bank details</summary>
                        <Input label="Bank name" maxLength={100} value={draft.bank_name} onChange={(event) => setDraft({ ...draft, bank_name: event.target.value })} />
                        <Input label="Bank account number" maxLength={50} value={draft.bank_account_number} onChange={(event) => setDraft({ ...draft, bank_account_number: event.target.value })} />
                    </details>}
                    <label className="flex min-h-8 items-center gap-3 text-sm text-slate-700"><input type="checkbox" checked={draft.is_active}
                        onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving} disabled={!editing && (!draft.employee || !draft.structure)}>Save assignment</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}
