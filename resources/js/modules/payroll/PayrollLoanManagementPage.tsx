/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useCallback, useEffect, useRef, useState } from 'react';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { toApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import type { PaginationMeta } from '@/shared/types/pagination';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { PayPeriodSelect } from './components/PayPeriodSelect';
import { PayrollEmployeeSelect } from './components/PayrollEmployeeSelect';
import {
    approveLoan,
    cancelLoan,
    createLoan,
    disburseLoan,
    getLoan,
    getLoanPage,
} from './payrollApi';
import type {
    LoanStatus,
    LoanType,
    PayPeriod,
    PayrollLoan,
} from './payrollTypes';

export function PayrollLoanManagementPage() {
    const canManage = hasPermission(useAuth(), 'payroll.loans.manage');
    const { confirm, confirmDialog } = useConfirmDialog();
    const [loans, setLoans] = useState<PayrollLoan[]>([]);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = useState(1);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [refreshKey, setRefreshKey] = useState(0);
    const [listError, setListError] = useState<string | null>(null);
    const [statusFilter, setStatusFilter] = useState<string>('all');
    const [typeFilter, setTypeFilter] = useState<string>('all');

    // Dialog & Form State
    const [isApplyModalOpen, setIsApplyModalOpen] = useState(false);
    const [selectedEmployee, setSelectedEmployee] = useState<EmployeeIdentity | null>(null);
    const [loanType, setLoanType] = useState<LoanType>('loan');
    const [principalAmount, setPrincipalAmount] = useState('');
    const [interestRate, setInterestRate] = useState('0');
    const [termMonths, setTermMonths] = useState(0);
    const [startPeriod, setStartPeriod] = useState<PayPeriod | null>(null);
    const [notes, setNotes] = useState<string>('');
    const [formSubmitting, setFormSubmitting] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    const [cancelTarget, setCancelTarget] = useState<PayrollLoan | null>(null);
    const [cancelReason, setCancelReason] = useState('');

    // Detail & Disbursement Dialogs
    const [activeLoanDetail, setActiveLoanDetail] = useState<PayrollLoan | null>(null);
    const detailRequest = useRef<AbortController | null>(null);
    const [disburseTarget, setDisburseTarget] = useState<PayrollLoan | null>(null);
    const [disburseDate, setDisburseDate] = useState<string>(() => businessDateInputValue());
    const [disbursePeriod, setDisbursePeriod] = useState<PayPeriod | null>(null);

    const loadLoans = useCallback(() => {
        setLoading(true);
        setListError(null);
        setPage(1);
        setRefreshKey((key) => key + 1);
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        getLoanPage({
            status: statusFilter === 'all' ? undefined : statusFilter,
            loan_type: typeFilter === 'all' ? undefined : typeFilter,
            page,
        }, controller.signal)
            .then(({ data, meta }) => {
                if (controller.signal.aborted) return;
                setLoans(data);
                setMeta(meta);
            })
            .catch((error: unknown) => {
                if (controller.signal.aborted) return;
                setLoans([]);
                setMeta(undefined);
                setListError(toApiError(error).message);
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [statusFilter, typeFilter, page, refreshKey]);

    useEffect(() => () => detailRequest.current?.abort(), []);

    // Estimated Installment calculation preview
    const calculateEstimatedEMI = () => {
        const principal = parseFloat(principalAmount) || 0;
        if (principal <= 0) return '0.00';
        if (loanType === 'advance') {
            return principal.toFixed(2);
        }
        const rate = parseFloat(interestRate) || 0;
        const months = termMonths > 0 ? termMonths : 1;
        const totalInterest = principal * (rate / 100) * (months / 12);
        const totalPayable = principal + totalInterest;
        return (totalPayable / months).toFixed(2);
    };

    const handleApplyLoan = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedEmployee) {
            setFormError('Please select an employee.');
            return;
        }

        const principal = parseFloat(principalAmount);
        if (isNaN(principal) || principal <= 0) {
            setFormError('Please enter a valid principal amount.');
            return;
        }

        setFormSubmitting(true);
        setFormError(null);

        try {
            await createLoan({
                employee_id: selectedEmployee.id,
                loan_type: loanType,
                principal_amount: principalAmount,
                annual_interest_rate: loanType === 'advance' ? '0.00' : interestRate,
                term_months: loanType === 'advance' ? 1 : termMonths,
                deduction_start_period_id: startPeriod?.id ?? null,
                notes: notes.trim() || undefined,
            });
            setIsApplyModalOpen(false);
            // Reset form
            setSelectedEmployee(null);
            setPrincipalAmount('');
            setInterestRate('0');
            setTermMonths(0);
            setStartPeriod(null);
            setNotes('');
            loadLoans();
        } catch (err: unknown) {
            setFormError(toApiError(err).message);
        } finally {
            setFormSubmitting(false);
        }
    };

    const handleApprove = async (loan: PayrollLoan) => {
        if (!await confirm({ title: 'Approve loan application', message: `Approve ${loan.loan_reference}?`, confirmLabel: 'Approve' })) return;
        setFormSubmitting(true);
        setActionError(null);
        try {
            await approveLoan(loan.id, loan.row_version);
            loadLoans();
        } catch (error: unknown) {
            setActionError(toApiError(error).message);
            loadLoans();
        } finally {
            setFormSubmitting(false);
        }
    };

    const handleDisburse = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!disburseTarget || !disburseDate) return;
        setFormSubmitting(true);
        setActionError(null);
        setFormError(null);
        try {
            const disbursed = await disburseLoan(disburseTarget.id, {
                disbursed_date: disburseDate,
                deduction_start_period_id: disbursePeriod?.id,
                expected_version: disburseTarget.row_version,
            });
            setDisburseTarget(null);
            loadLoans();
            setActiveLoanDetail(disbursed);
        } catch (error: unknown) {
            const failure = toApiError(error);
            if (failure.status === 409) {
                setDisburseTarget(null);
                setActionError(failure.message);
                loadLoans();
            } else {
                setFormError(failure.message);
            }
        } finally {
            setFormSubmitting(false);
        }
    };

    const handleCancel = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!cancelTarget || !cancelReason.trim()) return;
        setFormSubmitting(true);
        setFormError(null);
        setActionError(null);
        try {
            await cancelLoan(cancelTarget.id, cancelReason.trim(), cancelTarget.row_version);
            setCancelTarget(null);
            loadLoans();
        } catch (error: unknown) {
            const failure = toApiError(error);
            if (failure.status === 409) {
                setCancelTarget(null);
                setActionError(failure.message);
                loadLoans();
            } else {
                setFormError(failure.message);
            }
        } finally {
            setFormSubmitting(false);
        }
    };

    const openLoanDetail = async (loan: PayrollLoan) => {
        detailRequest.current?.abort();
        const request = new AbortController();
        detailRequest.current = request;
        setActionError(null);
        try {
            const fullLoan = await getLoan(loan.id, request.signal);
            if (!request.signal.aborted) setActiveLoanDetail(fullLoan);
        } catch (error: unknown) {
            if (!request.signal.aborted) setActionError(toApiError(error).message);
        }
    };

    const getStatusBadge = (status: LoanStatus) => {
        switch (status) {
            case 'draft':
                return <span className="inline-flex rounded-full bg-yellow-100 px-2.5 py-0.5 text-xs font-semibold text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-400">Draft</span>;
            case 'approved':
                return <span className="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-800 dark:bg-blue-900/40 dark:text-blue-400">Approved</span>;
            case 'active':
                return <span className="inline-flex rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-900/40 dark:text-green-400">Active</span>;
            case 'completed':
                return <span className="inline-flex rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-400">Completed</span>;
            case 'cancelled':
                return <span className="inline-flex rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-800 dark:bg-red-900/40 dark:text-red-400">Cancelled</span>;
            default:
                return <span>{status}</span>;
        }
    };

    return (
        <div className="flex min-w-0 flex-col gap-6 p-4 sm:p-6">
            {confirmDialog}
            {actionError && <p role="alert" className="rounded-md bg-rose-50 p-3 text-sm text-rose-800">{actionError}</p>}
            {listError && <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-md bg-rose-50 p-3 text-sm text-rose-800">
                <p>{listError}</p>
                <Button variant="secondary" size="sm" onClick={loadLoans}>Refresh list</Button>
            </div>}
            {/* Header */}
            <div className="flex flex-wrap items-center justify-between gap-4 border-b border-gray-200 pb-4 dark:border-gray-800">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-gray-900 dark:text-white">
                        Employee Loans & Salary Advances
                    </h1>
                </div>
                <div className="flex items-center gap-3">
                    {canManage && <Button onClick={() => { setFormError(null); setIsApplyModalOpen(true); }}>New loan or advance</Button>}
                </div>
            </div>

            {/* Filters */}
            <div className="grid gap-4 sm:max-w-md sm:grid-cols-2">
                <Select label="Status" value={statusFilter} placeholder={null} options={[
                    { value: 'all', label: 'All statuses' }, { value: 'draft', label: 'Draft' }, { value: 'approved', label: 'Approved' },
                    { value: 'active', label: 'Active' }, { value: 'completed', label: 'Completed' }, { value: 'cancelled', label: 'Cancelled' },
                ]} onChange={(event) => { setStatusFilter(event.target.value); loadLoans(); }} />
                <Select label="Type" value={typeFilter} placeholder={null} options={[
                    { value: 'all', label: 'All types' }, { value: 'loan', label: 'Term loan' }, { value: 'advance', label: 'Salary advance' },
                ]} onChange={(event) => { setTypeFilter(event.target.value); loadLoans(); }} />
            </div>

            {/* Table */}
            <div className="rounded-lg border border-slate-200 bg-white shadow-sm xl:overflow-x-auto">
                <table role="table" aria-label="Loans and advances" className="block w-full text-left text-sm xl:table">
                    <thead role="rowgroup" className="sr-only border-b border-slate-200 bg-slate-50 text-xs font-semibold text-slate-600 xl:not-sr-only xl:table-header-group">
                        <tr role="row">
                            <th role="columnheader" scope="col" className="p-3">Reference</th>
                            <th role="columnheader" scope="col" className="p-3">Employee</th>
                            <th role="columnheader" scope="col" className="p-3">Type</th>
                            <th role="columnheader" scope="col" className="p-3">Principal</th>
                            <th role="columnheader" scope="col" className="p-3">Rate and term</th>
                            <th role="columnheader" scope="col" className="p-3">Installment</th>
                            <th role="columnheader" scope="col" className="p-3">Balance</th>
                            <th role="columnheader" scope="col" className="p-3">Status</th>
                            <th role="columnheader" scope="col" className="p-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup" className="block divide-y divide-slate-200 xl:table-row-group">
                        {loading ? (
                            <tr>
                                <td colSpan={9} className="block p-4 text-sm text-slate-600 xl:table-cell"><span role="status">Loading loans…</span></td>
                            </tr>
                        ) : loans.length === 0 ? (
                            <tr>
                                <td colSpan={9} className="block p-4 text-sm text-slate-600 xl:table-cell">{listError ? 'Loan records are unavailable.' : 'No loans or advances found.'}</td>
                            </tr>
                        ) : (
                            loans.map((loan) => (
                                <tr key={loan.id} role="row" className="grid grid-cols-2 gap-3 p-4 hover:bg-slate-50 xl:table-row xl:p-0">
                                    <th role="rowheader" scope="row" className="col-span-2 break-words font-mono text-xs font-semibold text-blue-700 xl:p-3">
                                        {loan.loan_reference}
                                    </th>
                                    <td role="cell" className="col-span-2 break-words text-slate-900 xl:p-3">
                                        <div className="font-medium">{loan.employee?.display_name ?? '—'}</div>
                                        <div className="text-xs text-gray-500">{loan.employee?.employee_number}</div>
                                    </td>
                                    <td role="cell" className="col-span-2 xl:p-3">
                                        <span className={`inline-flex rounded px-2 py-0.5 text-xs font-medium ${
                                            loan.loan_type === 'advance' ? 'bg-purple-100 text-purple-800 dark:bg-purple-900/40 dark:text-purple-300' : 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300'
                                        }`}>
                                            {loan.loan_type === 'advance' ? 'Salary Advance' : 'Term Loan'}
                                        </span>
                                    </td>
                                    <td role="cell" className="break-words text-xs tabular-nums xl:p-3">
                                        <span aria-hidden="true" className="block text-slate-600 xl:hidden">Principal</span>
                                        {formatMoney(loan.principal_amount, '')}
                                    </td>
                                    <td role="cell" className="text-xs text-slate-700 xl:p-3">
                                        <span aria-hidden="true" className="block text-slate-600 xl:hidden">Rate and term</span>
                                        {loan.loan_type === 'advance' ? 'One installment' : `${loan.annual_interest_rate}% / ${loan.term_months} months`}
                                    </td>
                                    <td role="cell" className="break-words text-xs tabular-nums xl:p-3">
                                        <span aria-hidden="true" className="block text-slate-600 xl:hidden">Installment</span>
                                        {formatMoney(loan.monthly_installment, '')}
                                    </td>
                                    <td role="cell" className="break-words text-xs font-semibold tabular-nums xl:p-3">
                                        <span aria-hidden="true" className="block font-normal text-slate-600 xl:hidden">Balance</span>
                                        {formatMoney(loan.balance_remaining, '')}
                                    </td>
                                    <td role="cell" className="col-span-2 xl:p-3">
                                        {getStatusBadge(loan.status)}
                                    </td>
                                    <td role="cell" className="col-span-2 xl:p-3">
                                        <div className="flex flex-wrap items-center gap-2 xl:justify-end">
                                            <Button size="sm" variant="secondary" disabled={formSubmitting}
                                                onClick={() => openLoanDetail(loan)}
                                            >
                                                Details
                                            </Button>
                                            {canManage && loan.status === 'draft' && (
                                                <Button size="sm"
                                                    onClick={() => handleApprove(loan)}
                                                    disabled={formSubmitting}
                                                >
                                                    Approve
                                                </Button>
                                            )}
                                            {canManage && loan.status === 'approved' && (
                                                <Button size="sm"
                                                    onClick={() => {
                                                        setFormError(null);
                                                        setDisbursePeriod(null);
                                                        setDisburseDate(businessDateInputValue());
                                                        setDisburseTarget(loan);
                                                    }}
                                                    disabled={formSubmitting}
                                                >
                                                    Disburse
                                                </Button>
                                            )}
                                            {canManage && (loan.status === 'draft' || loan.status === 'approved') && (
                                                <Button size="sm" variant="secondary"
                                                    onClick={() => {
                                                        setCancelReason('');
                                                        setFormError(null);
                                                        setCancelTarget(loan);
                                                    }}
                                                    disabled={formSubmitting}
                                                >
                                                    Cancel
                                                </Button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination meta={meta} disabled={loading || formSubmitting} onPageChange={(nextPage) => {
                setLoading(true);
                setPage(nextPage);
            }} />

            {cancelTarget && (
                <Modal open title={'Cancel loan ' + cancelTarget.loan_reference} closeDisabled={formSubmitting} onClose={() => setCancelTarget(null)}>
                    <form onSubmit={handleCancel} className="space-y-4">
                        {formError && <p role="alert" className="text-sm text-rose-700">{formError}</p>}
                        <Textarea label="Cancellation reason" value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} required maxLength={500} />
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" disabled={formSubmitting} onClick={() => setCancelTarget(null)}>Keep loan</Button>
                            <Button variant="danger" type="submit" loading={formSubmitting} disabled={!cancelReason.trim()}>Cancel loan</Button>
                        </div>
                    </form>
                </Modal>
            )}

            <Modal open={isApplyModalOpen} title="New loan or advance" closeDisabled={formSubmitting} onClose={() => setIsApplyModalOpen(false)}>
                <form onSubmit={handleApplyLoan} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{formError}</p>}
                    <PayrollEmployeeSelect value={selectedEmployee} onChange={setSelectedEmployee} />
                    <Select label="Type" value={loanType} placeholder={null} options={[
                        { value: 'loan', label: 'Term loan' }, { value: 'advance', label: 'Salary advance' },
                    ]} onChange={(event) => setLoanType(event.target.value as LoanType)} />
                    <Input label="Principal amount" type="number" min="0.01" step="0.01" required
                        value={principalAmount} onChange={(event) => setPrincipalAmount(event.target.value)} />
                    {loanType === 'loan' && <div className="grid gap-4 sm:grid-cols-2">
                        <Input label="Annual interest (%)" type="number" min={0} max={100} step="0.01" required
                            value={interestRate} onChange={(event) => setInterestRate(event.target.value)} />
                        <Input label="Term in months" type="number" min={1} max={120} required
                            value={termMonths || ''} onChange={(event) => setTermMonths(Number(event.target.value))} />
                    </div>}
                    <PayPeriodSelect label="Deduction start period" value={startPeriod} onChange={setStartPeriod} />
                    {Number(principalAmount) > 0 && (loanType === 'advance' || termMonths > 0) && (
                        <p className="text-sm text-slate-600">Estimated installment <strong className="tabular-nums">{calculateEstimatedEMI()}</strong></p>
                    )}
                    <Textarea label="Notes" rows={2} maxLength={1000} value={notes} onChange={(event) => setNotes(event.target.value)} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={formSubmitting} onClick={() => setIsApplyModalOpen(false)}>Cancel</Button>
                        <Button type="submit" loading={formSubmitting}>Save application</Button>
                    </div>
                </form>
            </Modal>

            {disburseTarget && (
                <Modal open title={'Disburse ' + disburseTarget.loan_reference} closeDisabled={formSubmitting} onClose={() => setDisburseTarget(null)}>
                    <form onSubmit={handleDisburse} className="space-y-4">
                        {formError && <p role="alert" className="text-sm text-rose-700">{formError}</p>}
                        <p className="text-sm text-slate-600">{disburseTarget.employee?.display_name}</p>
                        <Input label="Disbursement date" type="date" value={disburseDate} required
                            onChange={(event) => setDisburseDate(event.target.value)} />
                        <PayPeriodSelect label="Deduction start period" value={disbursePeriod} onChange={setDisbursePeriod} />
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" disabled={formSubmitting} onClick={() => setDisburseTarget(null)}>Cancel</Button>
                            <Button type="submit" loading={formSubmitting} disabled={!disburseDate}>Confirm disbursement</Button>
                        </div>
                    </form>
                </Modal>
            )}

            {activeLoanDetail && (
                <Modal open wide title={activeLoanDetail.loan_reference} onClose={() => setActiveLoanDetail(null)}>
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-3 text-sm text-slate-700">
                        <p>{activeLoanDetail.employee?.display_name} ({activeLoanDetail.employee?.employee_number})</p>
                        {getStatusBadge(activeLoanDetail.status)}
                    </div>

                    <div className="mt-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                        <div className="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/40">
                            <div className="text-xs text-gray-500">Principal</div>
                            <div className="text-base font-bold text-gray-900 dark:text-white">
                                {formatMoney(activeLoanDetail.principal_amount, '')}
                            </div>
                        </div>
                        <div className="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/40">
                            <div className="text-xs text-gray-500">Monthly Installment</div>
                            <div className="text-base font-bold text-gray-900 dark:text-white">
                                {formatMoney(activeLoanDetail.monthly_installment, '')}
                            </div>
                        </div>
                        <div className="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/40">
                            <div className="text-xs text-gray-500">Total Paid</div>
                            <div className="text-base font-bold text-blue-600 dark:text-blue-400">
                                {formatMoney(activeLoanDetail.total_paid, '')}
                            </div>
                        </div>
                        <div className="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/40">
                            <div className="text-xs text-gray-500">Remaining Balance</div>
                            <div className="text-base font-bold text-emerald-600 dark:text-emerald-400">
                                {formatMoney(activeLoanDetail.balance_remaining, '')}
                            </div>
                        </div>
                    </div>

                    <div className="mt-6">
                        <h3 className="text-sm font-semibold text-slate-800">Repayment history</h3>
                        <div role="region" aria-label="Repayment history" tabIndex={0} className="mt-3 overflow-x-auto rounded-lg border border-slate-200 focus-visible:outline-blue-600">
                            <table className="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                                <thead className="bg-gray-50 dark:bg-gray-800/50">
                                    <tr>
                                        <th className="px-3 py-2 text-left text-xs font-medium text-gray-500">Date</th>
                                        <th className="px-3 py-2 text-right text-xs font-medium text-gray-500">Principal Repaid</th>
                                        <th className="px-3 py-2 text-right text-xs font-medium text-gray-500">Total Repaid</th>
                                        <th className="px-3 py-2 text-right text-xs font-medium text-gray-500">Balance After</th>
                                        <th className="px-3 py-2 text-center text-xs font-medium text-gray-500">Status</th>
                                        <th className="px-3 py-2 text-left text-xs font-medium text-gray-500">Payslip</th>
                                        <th className="px-3 py-2 text-left text-xs font-medium text-gray-500">Notes</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200 dark:divide-gray-800">
                                    {(activeLoanDetail.repayments?.length ?? 0) === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="py-4 text-center text-xs text-gray-500">No repayments recorded.</td>
                                        </tr>
                                    ) : (
                                        activeLoanDetail.repayments?.map((rep) => (
                                            <tr key={rep.id}>
                                                <td className="px-3 py-2 text-xs text-gray-900 dark:text-gray-100">{formatBusinessDate(rep.repayment_date.slice(0, 10))}</td>
                                                <td className="px-3 py-2 text-right text-xs tabular-nums">{formatMoney(rep.principal_amount, '')}</td>
                                                <td className="px-3 py-2 text-right text-xs font-semibold tabular-nums">{formatMoney(rep.total_repaid, '')}</td>
                                                <td className="px-3 py-2 text-right text-xs tabular-nums">{formatMoney(rep.balance_after, '')}</td>
                                                <td className="px-3 py-2 text-center text-xs">
                                                    <span className={`inline-flex rounded px-2 py-0.5 text-xs font-medium ${
                                                        rep.status === 'deducted' ? 'bg-green-100 text-green-800' : rep.status === 'reversed' ? 'bg-red-100 text-red-800' : 'bg-gray-100 text-gray-800'
                                                    }`}>
                                                        {rep.status}
                                                    </span>
                                                </td>
                                                <td className="px-3 py-2 text-xs font-mono text-slate-700">{rep.payslip?.payslip_number ?? '—'}</td>
                                                <td className="px-3 py-2 text-xs text-slate-600">{rep.notes?.replace(/^Payroll deduction via PayRun #\d+ Payslip #\d+\s*/, '') || '—'}</td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
