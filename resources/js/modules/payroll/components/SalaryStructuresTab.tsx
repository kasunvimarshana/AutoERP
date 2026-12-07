/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useRef, useState, type FormEvent } from 'react';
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
import { createStructure, deleteStructure, searchPayrollStructures, updateStructure } from '../payrollApi';
import type { PayrollCycleType, SalaryStructure, SalaryStructureItem } from '../payrollTypes';
import { PayrollComponentSelect } from './PayrollComponentSelect';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type DraftItem = SalaryStructureItem & { key: number };
type Draft = Pick<SalaryStructure, 'code' | 'name' | 'cycle_type' | 'is_active'> & { items: DraftItem[] };

const cycles = ['monthly', 'bi_weekly', 'weekly'].map((value) => ({ value, label: humanize(value) }));

export function SalaryStructuresTab({ canManage }: { canManage: boolean }) {
    const [search, setSearch] = useState('');
    const query = useDebounce(search.trim(), 250);
    const [page, setPage] = useState(1);
    const results = useApi((signal) => searchPayrollStructures({ search: query, page, perPage: 20, signal }), [query, page]);
    const [editing, setEditing] = useState<SalaryStructure | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [actionError, setActionError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');
    const nextItemKey = useRef(1);
    const { confirm, confirmDialog } = useConfirmDialog();

    function edit(structure: SalaryStructure | null) {
        setEditing(structure);
        setDraft(structure ? {
            code: structure.code, name: structure.name, cycle_type: structure.cycle_type, is_active: structure.is_active,
            items: (structure.items ?? []).map((item) => ({ ...item, key: nextItemKey.current++ })),
        } : { code: '', name: '', cycle_type: 'monthly', is_active: true, items: [] });
        setError(null);
    }

    function reviseItem(key: number, patch: Partial<DraftItem>) {
        setDraft((current) => current && { ...current, items: current.items.map((item) => item.key === key ? { ...item, ...patch } : item) });
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving || draft.items.some((item) => !item.salary_component_id)) return;
        setSaving(true);
        setError(null);
        const payload = {
            code: draft.code, name: draft.name, cycle_type: draft.cycle_type, is_active: draft.is_active,
            items: draft.items.map((item, index) => ({
                salary_component_id: item.salary_component_id, calculation_type: item.calculation_type,
                amount_or_rate: item.amount_or_rate, percentage_basis_component_id: item.percentage_basis_component_id ?? null,
                sort_order: index + 1,
            })),
        };
        try {
            if (editing) {
                await updateStructure(editing.id, { ...payload, expected_version: editing.row_version });
            } else {
                await createStructure(payload);
            }
            setDraft(null);
            setNotice(editing ? 'Salary structure updated.' : 'Salary structure created.');
            results.reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    async function remove(structure: SalaryStructure) {
        if (!await confirm({ title: 'Delete salary structure', message: `Delete ${structure.name}?`, confirmLabel: 'Delete structure', danger: true })) return;
        setActionError(null);
        try {
            await deleteStructure(structure.id, structure.row_version);
            setNotice('Salary structure deleted.');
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
                <Input label="Search salary structures" type="search" value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                {canManage && <Button onClick={() => edit(null)}>New structure</Button>}
            </div>
            <ErrorAlert error={actionError} inline />
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No salary structures found." onPageChange={setPage}
                render={(structure) => <PayrollSetupRecord title={structure.name} detail={`${structure.code} · ${humanize(structure.cycle_type)}`}
                    active={structure.is_active} actions={canManage && <>
                        <Button variant="secondary" onClick={() => edit(structure)}>Edit</Button>
                        {!structure.assignments_exists && !structure.pay_runs_exists && <Button variant="ghost" onClick={() => void remove(structure)}>Delete</Button>}
                    </>}>
                    {Boolean(structure.items?.length) && <details className="mt-3 text-sm text-slate-700">
                        <summary className="cursor-pointer font-medium">Salary components</summary>
                        <ul className="mt-2 space-y-2">
                            {structure.items?.map((item) => <li key={item.id} className="wrap-anywhere">
                                {item.component?.name ?? 'Unavailable component'} · {item.calculation_type === 'percentage' ? `${item.amount_or_rate}%` : item.amount_or_rate}
                            </li>)}
                        </ul>
                    </details>}
                </PayrollSetupRecord>} />
            {confirmDialog}
            <Modal open={draft !== null} title={editing ? 'Edit salary structure' : 'New salary structure'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Code" required maxLength={32} disabled={Boolean(editing)} value={draft.code}
                            onChange={(event) => setDraft({ ...draft, code: event.target.value.toUpperCase() })} error={fieldError(error, 'code')} />
                        <Input label="Name" required maxLength={100} value={draft.name}
                            onChange={(event) => setDraft({ ...draft, name: event.target.value })} error={fieldError(error, 'name')} />
                    </div>
                    <Select label="Pay cycle" value={draft.cycle_type} required options={cycles}
                        onChange={(event) => setDraft({ ...draft, cycle_type: event.target.value as PayrollCycleType })} />
                    {editing && <label className="flex min-h-8 items-center gap-3 text-sm text-slate-700"><input type="checkbox" checked={draft.is_active}
                        onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>}
                    <section className="space-y-3" aria-label="Structure components">
                        {draft.items.map((item, index) => (
                            <fieldset key={item.key} className="min-w-0 space-y-3 rounded-xl border border-slate-200 p-3">
                                <legend className="px-1 text-sm font-medium">Salary component</legend>
                                <PayrollComponentSelect value={item.component ?? null} onChange={(component) => reviseItem(item.key, {
                                    component: component ?? undefined, salary_component_id: component?.id ?? 0,
                                    calculation_type: component?.calculation_type === 'percentage' ? 'percentage' : 'fixed',
                                    percentage_basis_component_id: null,
                                })} error={fieldError(error, `items.${index}.salary_component_id`)} />
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Select label="Calculation" value={item.calculation_type} required options={[
                                        { value: 'fixed', label: 'Fixed amount' }, { value: 'percentage', label: 'Percentage' },
                                    ]} onChange={(event) => reviseItem(item.key, {
                                        calculation_type: event.target.value as SalaryStructureItem['calculation_type'], percentage_basis_component_id: null,
                                    })} error={fieldError(error, `items.${index}.calculation_type`)} />
                                    <Input label={item.calculation_type === 'percentage' ? 'Rate (%)' : 'Amount'} type="number" min={0} step="0.000001" required
                                        value={item.amount_or_rate} onChange={(event) => reviseItem(item.key, { amount_or_rate: event.target.value })}
                                        error={fieldError(error, `items.${index}.amount_or_rate`)} />
                                </div>
                                {item.calculation_type === 'percentage' && <Select label="Percentage of" value={item.percentage_basis_component_id ?? ''}
                                    options={[{ value: '', label: 'Basic salary' }, ...draft.items.slice(0, index).flatMap((earlier) => earlier.component
                                        ? [{ value: earlier.component.id, label: earlier.component.name }] : [])]}
                                    onChange={(event) => reviseItem(item.key, { percentage_basis_component_id: Number(event.target.value) || null })}
                                    error={fieldError(error, `items.${index}.percentage_basis_component_id`)} />}
                                <Button variant="ghost" onClick={() => setDraft({ ...draft, items: draft.items.filter(({ key }) => key !== item.key) })}>Remove component</Button>
                            </fieldset>
                        ))}
                        <Button variant="secondary" onClick={() => setDraft({ ...draft, items: [...draft.items, {
                            key: nextItemKey.current++, salary_component_id: 0, calculation_type: 'fixed', amount_or_rate: '', sort_order: draft.items.length + 1,
                        }] })}>Add component</Button>
                    </section>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving} disabled={draft.items.some((item) => !item.salary_component_id)}>Save structure</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}
