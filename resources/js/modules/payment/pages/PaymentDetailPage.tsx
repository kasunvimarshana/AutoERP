/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { exportDocument } from '@/shared/utils/reportExport';
import { useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import {
    approvePayment,
    deletePayment,
    getPayment,
    getPaymentAllocations,
    getPaymentReceiptUrl,
    getPaymentUnappliedBalance,
    postPayment,
    reversePayment,
    submitPayment,
    voidPayment as voidPaymentAction,
} from '../paymentApi';
import { hasPaymentPermission, paymentPermissions } from '../paymentPermissions';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { useApi } from '@/shared/hooks/useApi';
import { useOnDemandTab } from '@/shared/hooks/useOnDemandTab';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Tabs } from '@/shared/components/Tabs';
import { Panel } from '@/shared/components/Panel';
import { DetailGrid } from '@/shared/components/DetailGrid';
import { RecordTable } from '@/shared/components/RecordTable';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { LoadingState } from '@/shared/components/LoadingState';
import { formatDate } from '@/shared/utils/formatDate';
import { humanize, readableRelation } from '@/shared/utils/object';
import { Button, LinkButton } from '@/shared/components/Button';
import { ConfirmDialog } from '@/shared/components/ConfirmDialog';
import { Input } from '@/shared/components/Input';
import { useDetailResourceStore } from '@/shared/state/useDetailResourceStore';
import type { PaymentLine } from '../paymentApi';
import { PaymentAllocationPanel } from '../components/PaymentAllocationPanel';
import { PaymentAllocationReversalPanel } from '../components/PaymentAllocationReversalPanel';
import { PaymentRefundPanel } from '../components/PaymentRefundPanel';
import { PaymentSettlementPanel } from '../components/PaymentSettlementPanel';

type Tab = 'summary' | 'lines' | 'allocations' | 'unapplied' | 'refunds' | 'reversals' | 'history';
const tabs = [
    { id: 'summary' as Tab, label: 'Summary' },
    { id: 'lines' as Tab, label: 'Methods' },
    { id: 'allocations' as Tab, label: 'Allocations' },
    { id: 'unapplied' as Tab, label: 'Unapplied' },
    { id: 'refunds' as Tab, label: 'Refunds' },
    { id: 'reversals' as Tab, label: 'Reversals' },
    { id: 'history' as Tab, label: 'History' },
];

const today = () => businessDateInputValue();

export default function PaymentDetailPage() {
    const id = Number(useParams().id);
    const location = useLocation();
    const navigate = useNavigate();
    const auth = useAuth();
    const tabState = useOnDemandTab<Tab>('summary');
    const payment = useApi((signal) => getPayment(id, signal), [id]);
    const allocations = useApi((signal) => getPaymentAllocations(id, signal), [id], tabState.openedTabs.has('allocations'));
    const unapplied = useApi((signal) => getPaymentUnappliedBalance(id, signal), [id], tabState.openedTabs.has('unapplied'));
    const paymentState = useDetailResourceStore(payment.data);
    const [actionError, setActionError] = useState<ApiError | null>(null);
    const [busy, setBusy] = useState(false);
    const [reversalDate, setReversalDate] = useState(today());
    const [reversalReason, setReversalReason] = useState('');
    const [voidReason, setVoidReason] = useState('');
    const [deleteConfirmOpen, setDeleteConfirmOpen] = useState(false);

    if (payment.loading && paymentState.data === null) return <LoadingState />;
    if (!paymentState.data) return <ErrorAlert error={payment.error} />;

    const value = paymentState.data;
    const fromPurchase = location.pathname.startsWith('/purchase/payments/');
    const chequeLine = value.lines?.find((line) => line.payment_method?.method_type === 'cheque') ?? null;
    const capabilities = value.capabilities ?? {};
    const canAllocate = Boolean(capabilities.can_allocate) && hasPaymentPermission(auth, paymentPermissions.allocate);
    const canReverseAllocation = Boolean(capabilities.can_reverse_allocation) && hasPaymentPermission(auth, paymentPermissions.allocate);
    const canSettle = Boolean(capabilities.can_settle) && hasPaymentPermission(auth, paymentPermissions.settle);
    const canRefund = Boolean(capabilities.can_refund) && hasPaymentPermission(auth, paymentPermissions.refund);
    const canReverse = Boolean(capabilities.can_reverse) && hasPaymentPermission(auth, paymentPermissions.reverse);
    const canSubmit = Boolean(capabilities.can_submit) && hasPaymentPermission(auth, paymentPermissions.submit);
    const canApprove = Boolean(capabilities.can_approve) && hasPaymentPermission(auth, paymentPermissions.approve);
    const canPost = Boolean(capabilities.can_post) && hasPaymentPermission(auth, paymentPermissions.post);
    const canVoid = Boolean(capabilities.can_void) && hasPaymentPermission(auth, paymentPermissions.void);
    const canEdit = Boolean(capabilities.can_edit) && hasPaymentPermission(auth, paymentPermissions.update);
    const canDeleteDraft = value.document_status === 'draft' && hasPaymentPermission(auth, paymentPermissions.void);
    const canPrintCheque = Boolean(capabilities.can_print_cheque) && chequeLine?.id && (hasPaymentPermission(auth, paymentPermissions.chequesPrint) || hasPaymentPermission(auth, paymentPermissions.chequesPreview));
    const reversalValid = reversalReason.trim() !== '';

    const lineColumns: DataColumn<PaymentLine>[] = [
        {
            key: 'payment_method',
            header: 'Method',
            render: (row) => row.payment_method?.name ?? '-',
        },
        {
            key: 'amount',
            header: 'Amount',
            className: 'text-right',
            render: (row) => <MoneyDisplay value={row.amount} currency={value.currency?.code ?? undefined} />,
        },
        {
            key: 'payee_reference',
            header: 'Payee / Ref',
            render: (row) => {
                const meta = (row as unknown as { metadata?: Record<string, unknown> }).metadata;
                const payee = (meta?.payee_name as string) || value.payee_name;
                return (
                    <div>
                        {payee && <div className="font-medium text-slate-800">{payee}</div>}
                        {row.reference_number && <div className="text-xs text-slate-500">{row.reference_number}</div>}
                        {!payee && !row.reference_number && '-'}
                    </div>
                );
            },
        },
        {
            key: 'instrument_number',
            header: 'Cheque / Inst #',
            render: (row) => row.instrument_number ?? '-',
        },
        {
            key: 'instrument_date',
            header: 'Cheque Date',
            render: (row) => row.instrument_date ? formatDate(row.instrument_date) : '-',
        },
        {
            key: 'external_bank_name',
            header: 'Bank',
            render: (row) => row.external_bank_name ?? '-',
        },
        {
            key: 'status',
            header: 'Status',
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            render: (row) => {
                if (row.payment_method?.method_type === 'cheque' && canPrintCheque) {
                    return (
                        <LinkButton to={`/payments/${id}/lines/${row.id}/cheque-print`} variant="secondary">
                            Print cheque
                        </LinkButton>
                    );
                }
                return null;
            },
        },
    ];

    async function refreshPaymentState() {
        const refreshed = await getPayment(id);
        paymentState.setData(refreshed);

        if (tabState.openedTabs.has('allocations')) {
            allocations.reload();
        }
        if (tabState.openedTabs.has('unapplied')) {
            unapplied.reload();
        }
    }

    async function runPaymentAction(action: 'submit' | 'approve' | 'post' | 'void') {
        if (busy) return;
        setBusy(true);
        setActionError(null);
        try {
            if (action === 'submit') paymentState.setData(await submitPayment(id, value.row_version));
            if (action === 'approve') paymentState.setData(await approvePayment(id, value.row_version));
            if (action === 'post') paymentState.setData(await postPayment(id, value.row_version));
            if (action === 'void') paymentState.setData(await voidPaymentAction(id, value.row_version, voidReason.trim() || undefined));
            if (tabState.openedTabs.has('allocations')) {
                allocations.reload();
            }
            if (tabState.openedTabs.has('unapplied')) {
                unapplied.reload();
            }
        } catch (error) {
            setActionError(toApiError(error));
        } finally {
            setBusy(false);
        }
    }

    async function submitReversal() {
        if (busy || !reversalValid) return;
        setBusy(true);
        setActionError(null);
        try {
            await reversePayment(id, {
                expected_version: value.row_version,
                reversal_date: reversalDate,
                reason: reversalReason.trim(),
            });
            await refreshPaymentState();
            setReversalReason('');
        } catch (error) {
            setActionError(toApiError(error));
        } finally {
            setBusy(false);
        }
    }

    async function handleDeleteDraft() {
        setBusy(true);
        setActionError(null);
        try {
            await deletePayment(id, value.row_version);
            setDeleteConfirmOpen(false);
            navigate('/payments');
        } catch (error) {
            setActionError(toApiError(error));
            setDeleteConfirmOpen(false);
        } finally {
            setBusy(false);
        }
    }

    return <>
        <ContentHeader
            title={value.payment_number ?? 'Payment'}
            description={formatDate(value.payment_date)}
            actions={<div className="flex flex-wrap justify-end gap-2">
                {fromPurchase && <LinkButton to="/purchase/payments" variant="secondary">Back to Purchase</LinkButton>}
                {canEdit && <LinkButton to={`/payments/${id}/edit`} variant="secondary">Edit draft</LinkButton>}
                {canSubmit && <Button variant="secondary" loading={busy} onClick={() => void runPaymentAction('submit')}>Submit</Button>}
                {canApprove && <Button variant="secondary" loading={busy} onClick={() => void runPaymentAction('approve')}>Approve</Button>}
                {canPost && <Button loading={busy} onClick={() => void runPaymentAction('post')}>Post</Button>}
                {canVoid && <Button variant="danger" loading={busy} onClick={() => void runPaymentAction('void')}>Void</Button>}
                {canDeleteDraft && <Button variant="danger" loading={busy} onClick={() => setDeleteConfirmOpen(true)}>Delete draft</Button>}
                {canPrintCheque && <LinkButton to={`/payments/${id}/lines/${chequeLine.id}/cheque-print`}>Print cheque</LinkButton>}
                <Button variant="secondary" onClick={() => exportDocument(getPaymentReceiptUrl(id, 'print'), 'print')}>Print receipt</Button>
                <Button variant="secondary" onClick={() => exportDocument(getPaymentReceiptUrl(id, 'html'), 'html')}>View receipt</Button>
                <Button variant="secondary" onClick={() => exportDocument(getPaymentReceiptUrl(id, 'pdf'), 'pdf')}>PDF receipt</Button>
            </div>}
        />
        <Panel className="p-0">
            <Tabs tabs={tabs} active={tabState.activeTab} onChange={tabState.openTab} />
            <div className="p-5">
                <ErrorAlert error={actionError} />
                {canPrintCheque && (
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-blue-200 bg-blue-50 p-3.5 text-blue-900">
                        <div className="text-sm">
                            <span className="font-semibold">Approved Cheque Payment:</span> Cheque instrument details are ready for physical cheque printing onto bank stationery.
                        </div>
                        <LinkButton to={`/payments/${id}/lines/${chequeLine.id}/cheque-print`}>
                            Print physical cheque
                        </LinkButton>
                    </div>
                )}
                {canVoid && <div className="mb-4 max-w-xl"><Input label="Void reason" value={voidReason} onChange={(event) => setVoidReason(event.target.value)} /></div>}
                {tabState.activeTab === 'summary' && <DetailGrid items={[
                    { label: 'Document', value: <StatusBadge status={value.document_status} /> },
                    { label: 'Posting', value: <StatusBadge status={value.posting_status} /> },
                    { label: 'Allocation', value: <StatusBadge status={value.allocation_status} /> },
                    { label: 'Instrument', value: <StatusBadge status={value.instrument_status} /> },
                    { label: 'Party', value: readableRelation(value.party) },
                    { label: 'Type', value: humanize(value.payment_type) },
                    { label: 'Direction', value: humanize(value.direction) },
                    { label: 'Currency', value: value.currency?.code ?? '-' },
                    { label: 'Exchange rate', value: value.exchange_rate ?? '-' },
                    { label: 'Total', value: <MoneyDisplay value={value.total_amount} currency={value.currency?.code ?? undefined} /> },
                    { label: 'Allocated', value: <MoneyDisplay value={value.allocated_amount} currency={value.currency?.code ?? undefined} /> },
                    { label: 'Unapplied', value: <MoneyDisplay value={value.unapplied_amount} currency={value.currency?.code ?? undefined} /> },
                    { label: 'Refunded', value: <MoneyDisplay value={value.refunded_amount} currency={value.currency?.code ?? undefined} /> },
                    { label: 'Finance posting', value: value.finance_posting_reference ?? '-' },
                    { label: 'Source', value: humanize(value.source_type) },
                ]} />}
                {tabState.activeTab === 'lines' && <div className="space-y-4">
                    <DataTable rows={value.lines ?? []} columns={lineColumns} rowKey={(row) => row.id} />
                    <PaymentSettlementPanel payment={value} enabled={canSettle} onChanged={refreshPaymentState} />
                </div>}
                {tabState.activeTab === 'allocations' && <div>
                    {allocations.loading ? <LoadingState /> : allocations.error ? <ErrorAlert error={allocations.error} /> : <RecordTable rows={allocations.data ?? []} fields={['invoice', 'allocation_date', 'allocated_amount', 'invoice_balance_after', 'allocation_method', 'status']} rowKey={(row, index) => String(row.id ?? `${String(row.invoice ?? 'invoice')}-${String(row.allocation_date ?? index)}`)} />}
                    <PaymentAllocationPanel payment={value} enabled={canAllocate} onChanged={refreshPaymentState} />
                    <PaymentAllocationReversalPanel
                        payment={value}
                        allocations={allocations.data ?? []}
                        enabled={canReverseAllocation}
                        onChanged={refreshPaymentState}
                    />
                </div>}
                {tabState.activeTab === 'unapplied' && (unapplied.loading ? <LoadingState /> : unapplied.error ? <ErrorAlert error={unapplied.error} /> : <RecordTable rows={unapplied.data ? [unapplied.data] : []} fields={['balance_type', 'original_amount', 'allocated_amount', 'refunded_amount', 'remaining_amount', 'allocation_status', 'status']} rowKey={() => 'unapplied-balance'} />)}
                {tabState.activeTab === 'refunds' && <div className="space-y-5">
                    <RecordTable rows={(value.refunds ?? []) as Record<string, unknown>[]} fields={['refund_number', 'refund_date', 'amount', 'refund_payment_number', 'refund_payment_status', 'reason']} rowKey={(row, index) => String(row.id ?? row.refund_number ?? `refund-${index}`)} />
                    <PaymentRefundPanel payment={value} enabled={canRefund} onChanged={refreshPaymentState} />
                </div>}
                {tabState.activeTab === 'reversals' && <div className="space-y-5">
                    <RecordTable rows={(value.reversals ?? []) as Record<string, unknown>[]} fields={['reversal_number', 'reversal_date', 'original_amount', 'reversed_amount', 'finance_reversal_reference', 'reason']} rowKey={(row, index) => String(row.id ?? row.reversal_number ?? `reversal-${index}`)} />
                    {canReverse && <div className="grid gap-4 md:grid-cols-[180px_minmax(0,1fr)_auto] md:items-end">
                        <Input label="Reversal date" type="date" value={reversalDate} onChange={(event) => setReversalDate(event.target.value)} />
                        <Input label="Reason *" value={reversalReason} onChange={(event) => setReversalReason(event.target.value)} />
                        <Button variant="danger" loading={busy} disabled={!reversalValid} onClick={() => void submitReversal()}>Reverse</Button>
                    </div>}
                </div>}
                {tabState.activeTab === 'history' && <RecordTable rows={(value.lifecycle_events ?? []) as Record<string, unknown>[]} fields={['occurred_at', 'dimension', 'from_state', 'to_state', 'reason']} rowKey={(row, index) => String(row.id ?? row.occurred_at ?? `lifecycle-${index}`)} />}
            </div>
        </Panel>
        <ConfirmDialog
            open={deleteConfirmOpen}
            title="Delete draft payment?"
            message="Are you sure you want to delete this draft payment? This action cannot be undone."
            confirmLabel="Delete draft"
            danger
            loading={busy}
            onCancel={() => !busy && setDeleteConfirmOpen(false)}
            onConfirm={() => void handleDeleteDraft()}
        />
    </>;
}
