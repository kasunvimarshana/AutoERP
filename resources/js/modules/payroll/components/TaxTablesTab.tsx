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
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { createTaxTable, getTaxTablePage, updateTaxTable } from '../payrollApi';
import type { TaxBracket, TaxTable } from '../payrollTypes';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type DraftBracket = Omit<TaxBracket, 'bracket_order'> & { key: number };
type Draft = Pick<TaxTable, 'code' | 'name' | 'standard_personal_relief' | 'is_active'> & { year: string; brackets: DraftBracket[] };

export function TaxTablesTab({ canManage }: { canManage: boolean }) {
    const [page, setPage] = useState(1);
    const results = useApi((signal) => getTaxTablePage(page, signal), [page]);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [editing, setEditing] = useState<TaxTable | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');
    const nextBracketKey = useRef(1);

    function edit(table: TaxTable | null) {
        setEditing(table);
        setError(null);
        setDraft({
            code: table?.code ?? '', name: table?.name ?? '',
            year: table ? String(table.effective_year) : businessDateInputValue().slice(0, 4),
            standard_personal_relief: table?.standard_personal_relief ?? '0', is_active: table?.is_active ?? true,
            brackets: table?.brackets?.map((bracket) => ({ ...bracket, key: nextBracketKey.current++ }))
                ?? [{ key: nextBracketKey.current++, threshold_from: '0', threshold_to: null, rate_percentage: '' }],
        });
    }

    function revise(key: number, patch: Partial<DraftBracket>) {
        setDraft((current) => current && { ...current, brackets: current.brackets.map((bracket) => bracket.key === key ? { ...bracket, ...patch } : bracket) });
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving || draft.brackets.length === 0) return;
        setSaving(true);
        setError(null);
        const payload = {
            code: draft.code, name: draft.name, effective_year: Number(draft.year),
            standard_personal_relief: draft.standard_personal_relief || 0, is_active: draft.is_active,
            brackets: draft.brackets.map((bracket, index) => ({
                bracket_order: index + 1, threshold_from: bracket.threshold_from,
                threshold_to: bracket.threshold_to === '' ? null : bracket.threshold_to, rate_percentage: bracket.rate_percentage,
            })),
        };
        try {
            if (editing) await updateTaxTable(editing.id, { ...payload, expected_version: editing.row_version });
            else await createTaxTable(payload);
            setNotice(editing ? 'Tax table updated.' : 'Tax table created.');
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
            {canManage && <div className="flex flex-col sm:items-end"><Button onClick={() => edit(null)}>New tax table</Button></div>}
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No tax tables found." onPageChange={setPage}
                render={(table) => <PayrollSetupRecord title={table.name} detail={`${table.code} · Effective ${table.effective_year}`} active={table.is_active}
                    actions={canManage && <Button variant="secondary" onClick={() => edit(table)}>Edit</Button>}>
                    <details className="mt-3 text-sm text-slate-700">
                        <summary className="cursor-pointer font-medium">Tax brackets</summary>
                        <p className="mt-2">Personal relief {table.standard_personal_relief}</p>
                        <ul className="mt-1 space-y-1">
                            {table.brackets?.map((bracket) => <li key={bracket.bracket_order}>
                                {bracket.threshold_from} to {bracket.threshold_to ?? 'no upper limit'} · {bracket.rate_percentage}%
                            </li>)}
                        </ul>
                    </details>
                </PayrollSetupRecord>} />
            <Modal open={draft !== null} title={editing ? 'Edit tax table' : 'New tax table'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Code" required maxLength={32} disabled={Boolean(editing)} value={draft.code}
                            onChange={(event) => setDraft({ ...draft, code: event.target.value.toUpperCase() })} error={fieldError(error, 'code')} />
                        <Input label="Name" required maxLength={100} value={draft.name}
                            onChange={(event) => setDraft({ ...draft, name: event.target.value })} error={fieldError(error, 'name')} />
                        <Input label="Effective year" type="number" min={1} max={9999} required value={draft.year}
                            onChange={(event) => setDraft({ ...draft, year: event.target.value })} error={fieldError(error, 'effective_year')} />
                        <Input label="Personal relief" type="number" min={0} step="0.000001" value={draft.standard_personal_relief}
                            onChange={(event) => setDraft({ ...draft, standard_personal_relief: event.target.value })} error={fieldError(error, 'standard_personal_relief')} />
                    </div>
                    <label className="flex min-h-8 items-center gap-3 text-sm text-slate-700"><input type="checkbox" checked={draft.is_active}
                        onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>
                    <section aria-label="Tax brackets" className="space-y-3">
                        {draft.brackets.map((bracket, index) => <fieldset key={bracket.key} className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend className="px-1 text-sm font-medium">Tax bracket {index + 1}</legend>
                            <div className="grid gap-3 sm:grid-cols-3">
                                <Input label="Lower threshold" type="number" min={0} step="0.000001" required value={bracket.threshold_from}
                                    onChange={(event) => revise(bracket.key, { threshold_from: event.target.value })} error={fieldError(error, `brackets.${index}.threshold_from`)} />
                                <Input label="Upper threshold" type="number" min={0} step="0.000001" value={bracket.threshold_to ?? ''}
                                    hint="Leave blank for an unbounded last bracket" onChange={(event) => revise(bracket.key, { threshold_to: event.target.value })}
                                    error={fieldError(error, `brackets.${index}.threshold_to`)} />
                                <Input label="Rate (%)" type="number" min={0} max={100} step="0.01" required value={bracket.rate_percentage}
                                    onChange={(event) => revise(bracket.key, { rate_percentage: event.target.value })} error={fieldError(error, `brackets.${index}.rate_percentage`)} />
                            </div>
                            {draft.brackets.length > 1 && <Button variant="ghost" onClick={() => setDraft({ ...draft, brackets: draft.brackets.filter(({ key }) => key !== bracket.key) })}>Remove bracket</Button>}
                        </fieldset>)}
                        <Button variant="secondary" onClick={() => setDraft({ ...draft, brackets: [...draft.brackets, {
                            key: nextBracketKey.current++, threshold_from: draft.brackets.at(-1)?.threshold_to ?? '', threshold_to: null, rate_percentage: '',
                        }] })}>Add bracket</Button>
                    </section>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving} disabled={draft.brackets.length === 0}>Save tax table</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}
