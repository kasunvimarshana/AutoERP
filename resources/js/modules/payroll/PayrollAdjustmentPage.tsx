/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState, type FormEvent } from 'react';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import type { PaginationMeta } from '@/shared/types/pagination';
import { formatMoney } from '@/shared/utils/formatMoney';
import { PayPeriodSelect } from './components/PayPeriodSelect';
import { PayrollEmployeeSelect } from './components/PayrollEmployeeSelect';
import { cancelAdjustment, createAdjustment, getAdjustmentPage } from './payrollApi';
import type { AdjustmentType, PayrollAdjustment, PayPeriod } from './payrollTypes';

const typeLabels: Record<AdjustmentType, string> = {
    addition: 'Addition', deduction: 'Deduction', reimbursement: 'Reimbursement', correction: 'Deduction correction', retro_pay: 'Retroactive pay', bonus: 'Bonus',
};

export default function PayrollAdjustmentPage() {
    const canManage = hasPermission(useAuth(), 'payroll.adjustments.manage');
    const { confirm, confirmDialog } = useConfirmDialog();
    const [rows, setRows] = useState<PayrollAdjustment[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [reload, setReload] = useState(0);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string>();
    const [formError, setFormError] = useState<ApiError | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [employee, setEmployee] = useState<EmployeeIdentity | null>(null);
    const [period, setPeriod] = useState<PayPeriod | null>(null);
    const [adjustmentType, setAdjustmentType] = useState<AdjustmentType>('addition');
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('');

    useEffect(() => {
        const request = new AbortController();
        getAdjustmentPage({ page, status: status || undefined }, request.signal)
            .then(({ data, meta }) => {
                if (request.signal.aborted) return;
                setRows(data);
                setMeta(meta);
            })
            .catch((failure: unknown) => {
                if (request.signal.aborted) return;
                setRows([]);
                setMeta(undefined);
                setError(toApiError(failure).message);
            })
            .finally(() => { if (!request.signal.aborted) setLoading(false); });
        return () => request.abort();
    }, [page, status, reload]);

    function refreshList() {
        setError(undefined);
        setLoading(true);
        setPage(1);
        setReload((value) => value + 1);
    }

    async function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!employee || !amount || !reason.trim()) return;
        setBusy(true);
        setFormError(null);
        try {
            await createAdjustment({ employee_id: employee.id, adjustment_type: adjustmentType, amount,
                effective_pay_period_id: period?.id ?? null, reason: reason.trim() });
            setShowForm(false);
            setEmployee(null);
            setPeriod(null);
            setAdjustmentType('addition');
            setAmount('');
            setReason('');
            setStatus('pending');
            refreshList();
        } catch (failure: unknown) {
            setFormError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function cancel(row: PayrollAdjustment) {
        if (!await confirm({ title: 'Cancel payroll adjustment', message: `Cancel the ${typeLabels[row.adjustment_type].toLowerCase()} for ${row.employee?.display_name ?? 'this employee'}?`, confirmLabel: 'Cancel adjustment' })) return;
        setBusy(true);
        try {
            await cancelAdjustment(row.id, row.row_version);
            refreshList();
        } catch (failure: unknown) {
            setError(toApiError(failure).message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="min-w-0 space-y-4 p-4 sm:p-6">
            {confirmDialog}
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold text-slate-900">Payroll adjustments</h1>
                {canManage && <Button disabled={busy} onClick={() => { setFormError(null); setShowForm(true); }}>New adjustment</Button>}
            </header>
            {error && <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-md bg-rose-50 p-3 text-sm text-rose-800">
                <p>{error}</p><Button size="sm" variant="secondary" onClick={refreshList}>Refresh list</Button>
            </div>}
            <div className="max-w-xs">
                <Select label="Status" value={status} options={[
                    { value: '', label: 'All statuses' }, { value: 'pending', label: 'Pending' },
                    { value: 'applied', label: 'Applied' }, { value: 'cancelled', label: 'Cancelled' },
                ]} onChange={(event) => { setStatus(event.target.value); refreshList(); }} />
            </div>
            {loading ? <p role="status" className="text-sm text-slate-600">Loading adjustments…</p> : rows.length === 0 ? (
                !error && <p className="rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600">No adjustments found.</p>
            ) : (
                <ul aria-label="Adjustments" className="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white shadow-sm">
                    {rows.map((row) => <li key={row.id} className="grid gap-2 p-4 text-sm sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto] sm:items-start">
                        <div className="min-w-0">
                            <p className="break-words font-semibold text-slate-900">{row.employee?.display_name ?? 'Employee record unavailable'}</p>
                            <p className="break-words text-slate-600">{row.employee?.employee_number}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-medium text-slate-900">{typeLabels[row.adjustment_type]} <span className="tabular-nums">{formatMoney(row.amount, '')}</span></p>
                            <p className="break-words text-slate-600">{row.reason}</p>
                            <p className="text-slate-600">{row.pay_period?.name ?? (row.adjustment_type === 'bonus' ? 'Available for a bonus run' : 'Next eligible pay period')}</p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                            <span className="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium capitalize text-slate-700">{row.status}</span>
                            {canManage && row.status === 'pending' && <Button variant="secondary" size="sm" disabled={busy} onClick={() => cancel(row)}>Cancel</Button>}
                        </div>
                    </li>)}
                </ul>
            )}
            <Pagination meta={meta} disabled={loading || busy} onPageChange={(value) => { setLoading(true); setPage(value); }} />

            <Modal open={showForm} title="New payroll adjustment" closeDisabled={busy} onClose={() => setShowForm(false)}>
                <form onSubmit={save} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{formError.message}</p>}
                    <PayrollEmployeeSelect value={employee} onChange={setEmployee} error={fieldError(formError, 'employee_id')} />
                    <Select label="Type" value={adjustmentType} placeholder={null} options={[
                        { value: 'addition', label: 'Addition' }, { value: 'deduction', label: 'Deduction' }, { value: 'reimbursement', label: 'Reimbursement' }, { value: 'bonus', label: 'Bonus' },
                    ]} onChange={(event) => setAdjustmentType(event.target.value as AdjustmentType)} />
                    <Input label="Amount" value={amount} onChange={(event) => setAmount(event.target.value)} required type="number" min="0.01" step="0.01" error={fieldError(formError, 'amount')} />
                    <PayPeriodSelect label="Pay period" value={period} onChange={setPeriod} openOnly hint="Leave blank to include this in the next eligible run." error={fieldError(formError, 'effective_pay_period_id')} />
                    <Textarea label="Reason" value={reason} onChange={(event) => setReason(event.target.value)} required maxLength={500} rows={2} error={fieldError(formError, 'reason')} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={busy} onClick={() => setShowForm(false)}>Cancel</Button>
                        <Button type="submit" disabled={!employee || !reason.trim()} loading={busy}>Save adjustment</Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
