/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState, type FormEvent } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import type { PaginationMeta } from '@/shared/types/pagination';
import { formatMoney } from '@/shared/utils/formatMoney';
import { createOffCyclePayRun, getAdjustmentPage } from '../payrollApi';
import type { OffCyclePayRunType, PayrollAdjustment, PayPeriod, PayRun } from '../payrollTypes';
import { PayPeriodSelect } from './PayPeriodSelect';
import { PayrollEmployeeSelect } from './PayrollEmployeeSelect';

export function OffCyclePayRunForm({ initialPeriod, onClose, onSaved }: {
    initialPeriod: PayPeriod | null;
    onClose: () => void;
    onSaved: (run: PayRun) => void;
}) {
    const [type, setType] = useState<OffCyclePayRunType>('supplementary');
    const [employee, setEmployee] = useState<EmployeeIdentity | null>(null);
    const [period, setPeriod] = useState<PayPeriod | null>(initialPeriod?.is_closed ? null : initialPeriod);
    const [page, setPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const [options, setOptions] = useState<PayrollAdjustment[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [selected, setSelected] = useState<PayrollAdjustment[]>([]);
    const [withholding, setWithholding] = useState('');
    const [employeeContribution, setEmployeeContribution] = useState('');
    const [employerContribution, setEmployerContribution] = useState('');
    const [reference, setReference] = useState('');
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [listError, setListError] = useState<string>();
    const [error, setError] = useState<ApiError | null>(null);

    const employeeId = employee?.id;
    const periodId = period?.id;
    useEffect(() => {
        if (employeeId === undefined || periodId === undefined) return;
        const controller = new AbortController();
        getAdjustmentPage({ employee_id: employeeId, pay_period_id: periodId, status: 'pending', off_cycle_type: type, page }, controller.signal)
            .then(({ data, meta }) => {
                if (controller.signal.aborted) return;
                setOptions(data);
                setMeta(meta);
            })
            .catch((failure: unknown) => {
                if (!controller.signal.aborted) setListError(toApiError(failure).message);
            })
            .finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [employeeId, periodId, type, page, refresh]);

    function resetSelection(ready: boolean) {
        setSelected([]);
        setOptions([]);
        setMeta(undefined);
        setListError(undefined);
        setLoading(ready);
        setPage(1);
        setRefresh((key) => key + 1);
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!period || selected.length === 0) return;
        setBusy(true);
        setError(null);
        try {
            const run = await createOffCyclePayRun({
                pay_period_id: period.id,
                pay_run_type: type,
                adjustments: selected.map((adjustment) => ({ id: adjustment.id, expected_version: adjustment.row_version })),
                employee_contribution: employeeContribution,
                employer_contribution: employerContribution,
                withholding_tax: withholding,
                assessment_reference: reference.trim(),
            });
            onSaved(run);
        } catch (failure: unknown) {
            const conflict = toApiError(failure);
            setError(conflict);
            if (conflict.status === 409) resetSelection(true);
        } finally {
            setBusy(false);
        }
    }

    return (
        <Modal open title="Start off-cycle run" wide closeDisabled={busy} onClose={onClose}>
            <form onSubmit={submit} className="space-y-4">
                {error && <p role="alert" className="text-sm text-rose-700">{error.message}</p>}
                <div className="grid gap-4 sm:grid-cols-2">
                    <Select label="Run type" value={type} placeholder={null} options={[
                        { value: 'supplementary', label: 'Supplementary' }, { value: 'bonus', label: 'Bonus' },
                    ]} onChange={(event) => { setType(event.target.value as OffCyclePayRunType); resetSelection(Boolean(employee && period)); }} />
                    <PayPeriodSelect label="Pay period" value={period} error={fieldError(error, 'pay_period_id')} required openOnly
                        onChange={(value) => { setPeriod(value); resetSelection(Boolean(employee && value)); }} />
                    <PayrollEmployeeSelect value={employee} onChange={(value) => { setEmployee(value); resetSelection(Boolean(value && period)); }} />
                </div>
                {employee && period && <fieldset className="min-w-0 space-y-2 rounded-lg border border-slate-200 p-3">
                    <legend className="px-1 text-sm font-semibold text-slate-900">Pending adjustments</legend>
                    {listError && <div role="alert" className="flex flex-wrap items-center gap-2 text-sm text-rose-700">
                        <span>{listError}</span><Button size="sm" variant="secondary" onClick={() => resetSelection(true)}>Refresh adjustments</Button>
                    </div>}
                    {loading ? <p role="status" className="text-sm text-slate-600">Loading adjustments…</p> : options.map((option) => (
                        <label key={option.id} className="flex items-start gap-3 rounded-md p-2 text-sm hover:bg-slate-50">
                            <input type="checkbox" className="mt-1" checked={selected.some((current) => current.id === option.id)}
                                onChange={(event) => setSelected((previous) => event.target.checked ? [...previous, option] : previous.filter((current) => current.id !== option.id))} />
                            <span className="min-w-0 break-words">
                                <span className="block font-medium">{option.reason}</span>
                                <span className="text-slate-600 capitalize">{option.adjustment_type.replaceAll('_', ' ')} {formatMoney(option.amount, '')}</span>
                            </span>
                        </label>
                    ))}
                    {!loading && !listError && options.length === 0 && <p className="text-sm text-slate-600">No eligible pending adjustments.</p>}
                    {selected.length > 0 && <p className="text-sm text-slate-700">{selected.length} selected</p>}
                    {fieldError(error, 'adjustments') && <p className="text-sm text-rose-700">{fieldError(error, 'adjustments')}</p>}
                    <Pagination meta={meta} disabled={loading || busy} onPageChange={(value) => { setLoading(true); setPage(value); }} />
                </fieldset>}

                <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3">
                    <legend className="px-1 text-sm font-semibold text-slate-900">Reviewed withholding and contributions</legend>
                    <Input label="Withholding tax" value={withholding} type="number" min="0" step="0.01" required
                        onChange={(event) => setWithholding(event.target.value)} error={fieldError(error, 'withholding_tax')} />
                    <Input label="Employee contributions" value={employeeContribution} type="number" min="0" step="0.01" required
                        onChange={(event) => setEmployeeContribution(event.target.value)} error={fieldError(error, 'employee_contribution')} />
                    <Input label="Employer contributions" value={employerContribution} type="number" min="0" step="0.01" required
                        onChange={(event) => setEmployerContribution(event.target.value)} error={fieldError(error, 'employer_contribution')} />
                    <div className="sm:col-span-3">
                        <Input label="Assessment reference" value={reference} maxLength={200} required
                            onChange={(event) => setReference(event.target.value)} error={fieldError(error, 'assessment_reference')} />
                    </div>
                </fieldset>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" disabled={busy} onClick={onClose}>Cancel</Button>
                    <Button type="submit" loading={busy} disabled={selected.length === 0 || !reference.trim()}>Create draft for approval</Button>
                </div>
            </form>
        </Modal>
    );
}
