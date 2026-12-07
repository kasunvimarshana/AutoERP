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
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { createStatutoryRule, getStatutoryRulePage, updateStatutoryRule } from '../payrollApi';
import type { StatutoryRule } from '../payrollTypes';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type Draft = Omit<StatutoryRule, 'id' | 'row_version' | 'tenant_id'>;

const basisOptions = [
    { value: 'basic', label: 'Basic salary and eligible earnings' },
    { value: 'base_salary', label: 'Basic salary only' },
];

export function StatutoryRulesTab({ canManage }: { canManage: boolean }) {
    const [page, setPage] = useState(1);
    const results = useApi((signal) => getStatutoryRulePage(page, signal), [page]);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [editing, setEditing] = useState<StatutoryRule | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');

    function edit(rule: StatutoryRule | null) {
        setEditing(rule);
        setError(null);
        setDraft({
            code: rule?.code ?? '', name: rule?.name ?? '', employee_rate_percentage: rule?.employee_rate_percentage ?? '',
            employer_rate_percentage: rule?.employer_rate_percentage ?? '', is_active: rule?.is_active ?? true,
            applies_to_component_types: rule?.applies_to_component_types === 'base_salary' ? 'base_salary' : 'basic',
        });
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving) return;
        setSaving(true);
        setError(null);
        try {
            if (editing) await updateStatutoryRule(editing.id, { ...draft, expected_version: editing.row_version });
            else await createStatutoryRule(draft);
            setNotice(editing ? 'Contribution rule updated.' : 'Contribution rule created.');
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
            {canManage && <div className="flex flex-col sm:items-end"><Button onClick={() => edit(null)}>New contribution rule</Button></div>}
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No contribution rules found." onPageChange={setPage}
                render={(rule) => <PayrollSetupRecord title={rule.name} detail={rule.code} active={rule.is_active}
                    actions={canManage && <Button variant="secondary" onClick={() => edit(rule)}>Edit</Button>}>
                    <p className="mt-2 text-sm text-slate-700">Employee {rule.employee_rate_percentage}% · Employer {rule.employer_rate_percentage}%</p>
                    <p className="mt-1 text-sm text-slate-600">{rule.applies_to_component_types === 'base_salary' ? basisOptions[1].label : basisOptions[0].label}</p>
                </PayrollSetupRecord>} />
            <Modal open={draft !== null} title={editing ? 'Edit contribution rule' : 'New contribution rule'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline />
                    <Input label="Code" required maxLength={32} disabled={Boolean(editing)} value={draft.code}
                        onChange={(event) => setDraft({ ...draft, code: event.target.value.toUpperCase() })} error={fieldError(error, 'code')} />
                    <Input label="Name" required maxLength={100} value={draft.name}
                        onChange={(event) => setDraft({ ...draft, name: event.target.value })} error={fieldError(error, 'name')} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Employee rate (%)" type="number" min={0} max={100} step="0.01" required value={draft.employee_rate_percentage}
                            onChange={(event) => setDraft({ ...draft, employee_rate_percentage: event.target.value })} error={fieldError(error, 'employee_rate_percentage')} />
                        <Input label="Employer rate (%)" type="number" min={0} max={100} step="0.01" required value={draft.employer_rate_percentage}
                            onChange={(event) => setDraft({ ...draft, employer_rate_percentage: event.target.value })} error={fieldError(error, 'employer_rate_percentage')} />
                    </div>
                    <Select label="Contribution basis" value={draft.applies_to_component_types} required options={basisOptions}
                        onChange={(event) => setDraft({ ...draft, applies_to_component_types: event.target.value })}
                        error={fieldError(error, 'applies_to_component_types')} />
                    <label className="flex min-h-8 items-center gap-3 text-sm text-slate-700"><input type="checkbox" checked={draft.is_active}
                        onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving}>Save rule</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}
