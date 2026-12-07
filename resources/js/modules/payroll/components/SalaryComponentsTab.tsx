/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { useDebounce } from '@/shared/hooks/useDebounce';
import { humanize } from '@/shared/utils/object';
import { createComponent, deleteComponent, searchPayrollComponents, updateComponent } from '../payrollApi';
import type { SalaryComponent, SalaryComponentType } from '../payrollTypes';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type Draft = Pick<SalaryComponent, 'code' | 'name' | 'type' | 'calculation_type' | 'is_taxable' | 'is_statutory_base' | 'is_active'>;

const initialDraft: Draft = {
    code: '', name: '', type: 'earning', calculation_type: 'fixed', is_taxable: true, is_statutory_base: true, is_active: true,
};

export function SalaryComponentsTab({ canManage }: { canManage: boolean }) {
    const [search, setSearch] = useState('');
    const query = useDebounce(search.trim(), 250);
    const [page, setPage] = useState(1);
    const results = useApi((signal) => searchPayrollComponents({ search: query, page, perPage: 20, signal }), [query, page]);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [editing, setEditing] = useState<SalaryComponent | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [actionError, setActionError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');
    const { confirm, confirmDialog } = useConfirmDialog();

    function edit(component: SalaryComponent | null) {
        setEditing(component);
        setDraft(component ? {
            code: component.code, name: component.name, type: component.type, calculation_type: component.calculation_type,
            is_taxable: component.is_taxable, is_statutory_base: component.is_statutory_base, is_active: component.is_active,
        } : initialDraft);
        setError(null);
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving) return;
        setSaving(true);
        setError(null);
        try {
            if (editing) {
                await updateComponent(editing.id, { ...draft, expected_version: editing.row_version });
            } else {
                await createComponent(draft);
            }
            setDraft(null);
            setNotice(editing ? 'Salary component updated.' : 'Salary component created.');
            results.reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    async function remove(component: SalaryComponent) {
        if (!await confirm({ title: 'Delete salary component', message: `Delete ${component.name}?`, confirmLabel: 'Delete component', danger: true })) return;
        setActionError(null);
        try {
            await deleteComponent(component.id, component.row_version);
            setNotice('Salary component deleted.');
            if (page > 1 && results.data?.data.length === 1) setPage(page - 1);
        } catch (failure) {
            setActionError(toApiError(failure));
        } finally {
            results.reload();
        }
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <Input label="Search salary components" type="search" value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                {canManage && <Button onClick={() => edit(null)}>New component</Button>}
            </div>
            <ErrorAlert error={actionError} inline />
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No salary components found." onPageChange={setPage}
                render={(component) => <PayrollSetupRecord title={component.name} detail={`${component.code} · ${humanize(component.type)} · ${humanize(component.calculation_type)}`}
                    active={component.is_active} actions={canManage && <>
                        <Button variant="secondary" onClick={() => edit(component)}>Edit</Button>
                        {!component.structure_items_exists && !component.percentage_basis_items_exists && <Button variant="ghost" onClick={() => void remove(component)}>Delete</Button>}
                    </>}>
                    {component.type === 'earning' && <p className="mt-2 text-sm text-slate-600">
                        {component.is_taxable ? 'Taxable' : 'Tax exempt'} · {component.is_statutory_base ? 'Included in contributions' : 'Excluded from contributions'}
                    </p>}
                </PayrollSetupRecord>} />
            {confirmDialog}
            <Modal open={draft !== null} title={editing ? 'Edit salary component' : 'New salary component'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline />
                    <Input label="Code" required maxLength={32} disabled={Boolean(editing)} value={draft.code}
                        onChange={(event) => setDraft({ ...draft, code: event.target.value.toUpperCase() })} error={fieldError(error, 'code')} />
                    <Input label="Name" required maxLength={100} value={draft.name}
                        onChange={(event) => setDraft({ ...draft, name: event.target.value })} error={fieldError(error, 'name')} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Select label="Type" value={draft.type} required options={['earning', 'deduction', 'statutory', 'employer_contribution'].map((value) => ({ value, label: humanize(value) }))}
                            onChange={(event) => setDraft({ ...draft, type: event.target.value as SalaryComponentType })} />
                        <Select label="Default calculation" value={draft.calculation_type} required options={[
                            { value: 'fixed', label: 'Fixed amount' }, { value: 'percentage', label: 'Percentage' },
                            ...(draft.calculation_type === 'hourly_rate' || draft.calculation_type === 'formula'
                                ? [{ value: draft.calculation_type, label: `${humanize(draft.calculation_type)} (legacy)` }] : []),
                        ]} onChange={(event) => setDraft({ ...draft, calculation_type: event.target.value as Draft['calculation_type'] })} />
                    </div>
                    <fieldset className="space-y-3 text-sm text-slate-700">
                        <legend className="sr-only">Component settings</legend>
                        {draft.type === 'earning' && <>
                            <label className="flex min-h-8 items-center gap-3"><input type="checkbox" checked={draft.is_taxable}
                                onChange={(event) => setDraft({ ...draft, is_taxable: event.target.checked })} /> Taxable earning</label>
                            <label className="flex min-h-8 items-center gap-3"><input type="checkbox" checked={draft.is_statutory_base}
                                onChange={(event) => setDraft({ ...draft, is_statutory_base: event.target.checked })} /> Include in contributions</label>
                        </>}
                        <label className="flex min-h-8 items-center gap-3"><input type="checkbox" checked={draft.is_active}
                            onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>
                    </fieldset>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving}>Save component</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}
