/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { exportDocument } from '@/shared/utils/reportExport';
import React, { useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Textarea } from '@/shared/components/Textarea';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { compareDecimalStrings, isPositiveDecimal, subtractDecimal, sumDecimals } from '@/shared/utils/decimal';
import { useApi } from '@/shared/hooks/useApi';
import { listUsablePaymentMethods } from '@/modules/payment/paymentApi';
import { PAYMENT_RECORD_FRACTION_DIGITS, PaymentLineTable, type PaymentLineDraft } from '@/modules/payment/components/PaymentLineTable';
import { linePayload, lineIsValid, paymentMethodKind } from '@/modules/payment/paymentLineInput';
import { AgreementKind, AgreementStatus, type Agreement } from './agreements';
import {
    recordAgreementPayment,
    allocateAgreementPayment,
    getPartyOpenRentalDocuments,
    recordPartyRentalPayment,
    allocatePartyRentalPayment,
    getPaymentReceiptPrintUrl,
    type AgreementPayment,
    type PartyOpenDocument,
    type RecordRentalPaymentPayload,
} from './agreementApi';

interface OpenInvoiceDoc {
    id: number;
    invoice_number: string;
    invoice_date: string;
    due_date?: string | null;
    invoice_type: string;
    document_kind: string;
    status: string;
    grand_total: string;
    paid_total: string;
    balance_due: string;
    currency_id?: number | null;
    exchange_rate?: string;
    agreement_reference?: string | null;
    vehicle_registration?: string | null;
}

interface Props {
    open: boolean;
    onClose: () => void;
    kind: AgreementKind;
    agreement: Agreement;
    openInvoices?: OpenInvoiceDoc[];
    initialInvoiceId?: number | null;
    initialPayment?: AgreementPayment | null;
    canAllocate?: boolean;
    canViewReceipts?: boolean;
    onPaymentSuccess: () => void;
}

const FIRST_LINE = 1;
const METHOD_PAGE_SIZE = 100;
const NO_INVOICES: OpenInvoiceDoc[] = [];
const POSTED_DOCUMENT_STATUSES = ['posted', 'partially_paid', 'paid'];
const ALLOCATION_AMOUNT = /^(?:0|[1-9]\d{0,13})(?:\.\d{1,6})?$/;

const emptyLine = (key: number): PaymentLineDraft => ({
    key,
    paymentMethodId: '',
    amount: '',
    reference: '',
    metadata: {},
});

export function AgreementPaymentModal({
    open,
    onClose,
    kind,
    agreement,
    openInvoices = NO_INVOICES,
    initialInvoiceId,
    initialPayment,
    canAllocate = true,
    canViewReceipts = true,
    onPaymentSuccess,
}: Props) {
    const isCustomer = kind === AgreementKind.Customer;
    const direction = isCustomer ? 'inbound' : 'outbound';
    const isAllocateMode = Boolean(initialPayment);
    const cur = initialPayment ? (initialPayment.currency_code ?? '') : agreement.currency?.code;
    const currencyId = initialPayment?.currency_id === undefined ? agreement.currency?.id : initialPayment.currency_id;
    const canCrossAgreements = canAllocate && canViewReceipts
        && initialPayment?.source_type !== 'vehicle_rental_customer_agreement_deposit';
    const today = businessDateInputValue();

    const [paymentDate, setPaymentDate] = useState(businessDateInputValue);
    const [exchangeRateOverride, setExchangeRateOverride] = useState<string | null>(null);
    const [referenceNumber, setReferenceNumber] = useState('');
    const [notes, setNotes] = useState('');
    const [lines, setLines] = useState<PaymentLineDraft[]>([emptyLine(FIRST_LINE)]);
    const nextLineKey = useRef(FIRST_LINE + 1);
    const requestKeys = useRef(new Map<string, string>());

    // Allocations map: invoiceId -> amount string
    const [allocations, setAllocations] = useState<Record<number, string>>({});
    const [showCrossAgreement, setShowCrossAgreement] = useState(false);

    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [completedPayment, setCompletedPayment] = useState<AgreementPayment | null>(null);
    const feedbackRef = useRef<HTMLDivElement>(null);

    // Fetch usable payment methods
    const methodsApi = useApi(
        signal => listUsablePaymentMethods({ direction, per_page: METHOD_PAGE_SIZE }, signal),
        [direction],
        open && !isAllocateMode
    );
    const paymentMethods = methodsApi.data?.data ?? [];

    const partyDocsApi = useApi(
        signal => getPartyOpenRentalDocuments(kind, agreement.party.id, signal),
        [kind, agreement.party.id],
        open && showCrossAgreement && canCrossAgreements
    );

    const crossInvoices = useMemo<OpenInvoiceDoc[]>(() => (partyDocsApi.data?.documents ?? []).map((doc: PartyOpenDocument) => ({
        id: doc.id,
        invoice_number: doc.invoice_number,
        invoice_date: doc.invoice_date ?? '',
        due_date: doc.due_date,
        invoice_type: doc.invoice_type,
        document_kind: 'invoice',
        status: doc.status,
        grand_total: doc.total_amount,
        paid_total: '0.00',
        balance_due: doc.remaining_amount,
        currency_id: doc.currency_id,
        exchange_rate: doc.exchange_rate,
        agreement_reference: doc.agreement_reference,
        vehicle_registration: doc.vehicle_registration,
    })), [partyDocsApi.data?.documents]);

    const sourceInvoices = showCrossAgreement && partyDocsApi.data ? crossInvoices : openInvoices;

    // Filter candidate invoices with positive balance
    const eligibleInvoices = useMemo(
        () => canAllocate ? sourceInvoices.filter(
            d => d.invoice_type !== 'credit' && isPositiveDecimal(d.balance_due)
                && POSTED_DOCUMENT_STATUSES.includes(d.status)
                && (d.currency_id === undefined || d.currency_id === currencyId)
        ) : [],
        [sourceInvoices, currencyId, canAllocate]
    );

    const resetForm = useEffectEvent(() => {
        const target = canAllocate ? openInvoices.find(inv => inv.id === initialInvoiceId
            && POSTED_DOCUMENT_STATUSES.includes(inv.status) && inv.invoice_type !== 'credit'
            && isPositiveDecimal(inv.balance_due)
            && (inv.currency_id === undefined || inv.currency_id === currencyId)) : undefined;
        setCompletedPayment(null);
        setError(null);
        setShowCrossAgreement(false);
        setPaymentDate(businessDateInputValue());
        setExchangeRateOverride(null);
        setReferenceNumber('');
        setNotes('');
        setAllocations(target ? { [target.id]: target.balance_due } : {});
        setLines([{ ...emptyLine(FIRST_LINE), amount: target?.balance_due ?? '' }]);
    });
    useEffect(() => {
        if (!open) return;
        let current = true;
        queueMicrotask(() => {
            if (current) resetForm();
        });
        return () => { current = false; };
    }, [open, agreement.id, initialInvoiceId, initialPayment?.id]);
    useEffect(() => {
        if (error || completedPayment) feedbackRef.current?.focus();
    }, [error, completedPayment]);

    // Payment totals calculation
    const totalLinesAmount = isAllocateMode
        ? (initialPayment?.unapplied_amount ?? '0.000000')
        : sumDecimals(lines.map(l => l.amount || '0'));

    const selectedAllocations = eligibleInvoices
        .filter(inv => isPositiveDecimal(allocations[inv.id] ?? ''))
        .map(inv => ({ invoice_id: inv.id, amount: allocations[inv.id], invoice: inv }));
    const totalAllocatedAmount = sumDecimals(selectedAllocations.map(item => item.amount));
    const earliestInvoice = selectedAllocations.reduce<OpenInvoiceDoc | undefined>((earliest, { invoice }) =>
        !earliest || invoice.invoice_date < earliest.invoice_date
            || (invoice.invoice_date === earliest.invoice_date && invoice.id < earliest.id) ? invoice : earliest, undefined);
    const exchangeRate = exchangeRateOverride ?? earliestInvoice?.exchange_rate ?? '1.000000';
    const targetIsAllocated = !initialInvoiceId || selectedAllocations.some(({ invoice_id }) => invoice_id === initialInvoiceId);
    const hasUnavailableAllocation = Object.entries(allocations).some(([id, amount]) =>
        isPositiveDecimal(amount) && !selectedAllocations.some(({ invoice_id }) => String(invoice_id) === id));
    const hasInvalidAllocationAmount = Object.values(allocations).some(amount =>
        amount !== '' && !ALLOCATION_AMOUNT.test(amount));
    const allocationsAreValid = !hasUnavailableAllocation && !hasInvalidAllocationAmount && selectedAllocations.every(({ amount, invoice }) =>
        compareDecimalStrings(amount, invoice.balance_due) <= 0 && paymentDate >= invoice.invoice_date);
    const earliestPaymentDate = selectedAllocations.reduce(
        (latest, { invoice }) => invoice.invoice_date > latest ? invoice.invoice_date : latest,
        initialPayment?.payment_date ?? '',
    );
    const dateIsValid = paymentDate !== '' && paymentDate <= today && paymentDate >= earliestPaymentDate;
    const requiresBackdateReason = isCustomer && !isAllocateMode && paymentDate < today
        && lines.some(line => paymentMethodKind(paymentMethods.find(m => String(m.id) === line.paymentMethodId)) === 'cash');

    const isLinesValid = isAllocateMode || (
        lines.length > 0 &&
        lines.every(line => lineIsValid(line, paymentMethods.find(m => String(m.id) === line.paymentMethodId), referenceNumber, direction))
    );

    const agreementCanReceivePayment = agreement.status === AgreementStatus.Active
        || (agreement.status === AgreementStatus.Closed && selectedAllocations.some(({ invoice_id }) =>
            openInvoices.some(invoice => invoice.id === invoice_id)));
    const canSubmit = !submitting && !completedPayment && dateIsValid && allocationsAreValid && targetIsAllocated
        && (!requiresBackdateReason || notes.trim() !== '')
        && (!showCrossAgreement || (!!partyDocsApi.data && !partyDocsApi.loading && !partyDocsApi.error))
        && compareDecimalStrings(totalAllocatedAmount, totalLinesAmount) <= 0
        && (isAllocateMode
            ? isPositiveDecimal(totalAllocatedAmount)
            : isPositiveDecimal(totalLinesAmount) && isPositiveDecimal(exchangeRate)
                && isLinesValid && agreementCanReceivePayment);

    function handleAllocationChange(invoiceId: number, val: string) {
        setAllocations(prev => ({
            ...prev,
            [invoiceId]: val,
        }));
    }

    function handlePayFull(inv: OpenInvoiceDoc) {
        setAllocations(prev => ({
            ...prev,
            [inv.id]: inv.balance_due,
        }));
    }

    function handlePayAll() {
        const next: Record<number, string> = {};
        for (const inv of eligibleInvoices) {
            if (inv.invoice_date <= paymentDate) next[inv.id] = inv.balance_due;
        }
        setAllocations(next);

        // Conveniently set lines amount to total if single line exists
        if (lines.length === 1 && (!lines[0].amount || lines[0].amount === '0')) {
            const total = sumDecimals(Object.values(next));
            setLines([{ ...lines[0], amount: total }]);
        }
    }

    function handleClearAllocations() {
        setAllocations({});
    }

    function handleCrossAgreementChange(includeOthers: boolean) {
        if (!includeOthers) {
            const agreementInvoiceIds = new Set(openInvoices.map(invoice => String(invoice.id)));
            setAllocations(previous => Object.fromEntries(Object.entries(previous).filter(([id]) => agreementInvoiceIds.has(id))));
        }
        setShowCrossAgreement(includeOthers);
    }

    function handleFillLineTotal() {
        if (lines.length === 1) {
            setLines([{ ...lines[0], amount: totalAllocatedAmount }]);
        }
    }

    function handleAddLine() {
        const key = nextLineKey.current++;
        setLines(prev => [...prev, emptyLine(key)]);
    }

    function handleRemoveLine(key: number) {
        setLines(prev => prev.filter(l => l.key !== key));
    }

    function handleLineChange(key: number, patch: Partial<PaymentLineDraft>) {
        setLines(prev => prev.map(l => (l.key === key ? { ...l, ...patch } : l)));
    }

    function handleMetadataChange(key: number, field: string, val: string) {
        setLines(prev => prev.map(l => {
            if (l.key !== key) return l;
            return {
                ...l,
                metadata: {
                    ...l.metadata,
                    [field]: val,
                },
            };
        }));
    }

    async function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        if (!canSubmit || submitting) return;

        setSubmitting(true);
        setError(null);

        try {
            const allocationItems = selectedAllocations.map(({ invoice_id, amount }) => ({ invoice_id, amount }));

            if (isAllocateMode && initialPayment) {
                if (showCrossAgreement) {
                    await allocatePartyRentalPayment(kind, agreement.party.id, initialPayment.id, {
                        expected_version: initialPayment.row_version,
                        allocations: allocationItems,
                        allocation_date: paymentDate,
                    });
                } else {
                    await allocateAgreementPayment(kind, agreement.id, initialPayment.id, {
                        expected_version: initialPayment.row_version,
                        allocations: allocationItems,
                        allocation_date: paymentDate,
                    });
                }
                onPaymentSuccess();
                onClose();
            } else {
                const lineData = lines.map(line =>
                    linePayload(line, paymentMethods.find(m => String(m.id) === line.paymentMethodId)!, direction)
                );

                const payload: RecordRentalPaymentPayload = {
                    expected_version: agreement.row_version,
                    agreement_id: agreement.id,
                    agreement_reference: agreement.reference,
                    currency_id: agreement.currency?.id ?? null,
                    payment_date: paymentDate,
                    exchange_rate: exchangeRate,
                    reference_number: referenceNumber.trim() || null,
                    notes: notes.trim() || null,
                    lines: lineData,
                    allocations: allocationItems.length > 0 ? allocationItems : undefined,
                };
                const signature = JSON.stringify([showCrossAgreement, kind, agreement.id, payload]);
                const key = requestKeys.current.get(signature) ?? globalThis.crypto.randomUUID();
                requestKeys.current.set(signature, key);
                payload.idempotency_key = key;

                const res = showCrossAgreement
                    ? await recordPartyRentalPayment(kind, agreement.party.id, payload)
                    : await recordAgreementPayment(kind, agreement.id, payload);
                requestKeys.current.delete(signature);
                setCompletedPayment(res);
                onPaymentSuccess();
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    const modalTitle = isAllocateMode
        ? `Allocate Payment · ${initialPayment?.payment_number}`
        : isCustomer
            ? `Receive Customer Payment · ${agreement.reference}`
            : `Disburse Owner Payment · ${agreement.reference}`;

    return (
        <Modal open={open} title={modalTitle} onClose={onClose} closeDisabled={submitting} closeOnBackdrop={false} wide>
            <div className="space-y-5">
                {error && <div ref={feedbackRef} tabIndex={-1}><ErrorAlert error={error} inline /></div>}

                {completedPayment ? (
                    <div ref={feedbackRef} tabIndex={-1} className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-center space-y-4 sm:p-6">
                        <h4 className="text-lg font-bold text-slate-900">
                            {isCustomer ? 'Customer receipt posted' : 'Owner disbursement posted'}
                        </h4>
                        <p className="text-sm text-slate-600">
                            {completedPayment.payment_number} was posted.
                            {isPositiveDecimal(completedPayment.unapplied_amount ?? '') && (
                                <> <MoneyDisplay value={completedPayment.unapplied_amount} currency={cur} preservePrecision /> remains unapplied.</>
                            )}
                        </p>
                        <div className="flex flex-wrap justify-center gap-3 pt-2">
                            {canViewReceipts && <Button
                                variant="secondary"
                                onClick={() => exportDocument(getPaymentReceiptPrintUrl(completedPayment.id), 'print')}
                            >
                                {isCustomer ? 'Print receipt' : 'Print voucher'}
                            </Button>}
                            <Button variant="primary" onClick={onClose}>
                                Done
                            </Button>
                        </div>
                    </div>
                ) : (
                    <form onSubmit={handleSubmit}>
                        <fieldset disabled={submitting} className="min-w-0 space-y-6">
                        <p className="break-words text-sm text-slate-700">
                            <strong>{agreement.party.name}</strong>{cur && <> · {cur}</>}
                        </p>
                        {/* Transaction Header Info */}
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3 bg-slate-50 p-4 rounded-xl border border-slate-200">
                            <Input
                                label={isAllocateMode ? 'Allocation Date' : 'Payment Date'}
                                type="date"
                                min={earliestPaymentDate || undefined}
                                max={today}
                                value={paymentDate}
                                onChange={e => setPaymentDate(e.target.value)}
                                required
                                hint={earliestPaymentDate ? `Earliest date is ${formatBusinessDate(earliestPaymentDate)}.` : undefined}
                                error={paymentDate && !dateIsValid ? 'Enter a date within the allowed range.' : undefined}
                            />
                            {!isAllocateMode && (
                                <>
                                    <Input
                                        label="Exchange Rate"
                                        hint={cur ? `${cur} to the workspace base currency` : 'Payment currency to the workspace base currency'}
                                        type="number"
                                        step="0.000001"
                                        min="0.000001"
                                        value={exchangeRate}
                                        onChange={e => setExchangeRateOverride(e.target.value)}
                                        required
                                    />
                                    <Input
                                        label="Payment reference"
                                        value={referenceNumber}
                                        onChange={e => setReferenceNumber(e.target.value)}
                                        maxLength={150}
                                    />
                                </>
                            )}
                            {isAllocateMode && (
                                <div className="sm:col-span-2 flex flex-col justify-center">
                                    <span className="text-xs font-semibold text-slate-500 uppercase">Available to allocate</span>
                                    <div className="text-xl font-bold text-emerald-700">
                                        <MoneyDisplay value={initialPayment?.unapplied_amount || '0'} currency={cur} preservePrecision />
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Open Invoices Allocation Section */}
                        {canAllocate && <div className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h4 className="text-sm font-bold text-slate-900 uppercase tracking-wider">
                                        {isCustomer ? 'Apply to Open Customer Invoices' : 'Apply to Open Owner Bills'}
                                    </h4>
                                    <p className="text-xs text-slate-500">
                                        Posted documents in the payment currency are available here.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-3">
                                    {canCrossAgreements && <label className="inline-flex items-center gap-2 cursor-pointer rounded-lg bg-blue-50/70 border border-blue-200 px-3 py-1.5 text-xs font-semibold text-blue-900 hover:bg-blue-100/60 transition">
                                        <input
                                            type="checkbox"
                                            checked={showCrossAgreement}
                                            onChange={e => handleCrossAgreementChange(e.target.checked)}
                                            className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                        />
                                        <span>Include other agreements</span>
                                    </label>}
                                    {eligibleInvoices.length > 0 && (
                                        <div className="flex gap-2">
                                            <Button type="button" variant="ghost" onClick={handleClearAllocations}>
                                                Clear
                                            </Button>
                                            <Button type="button" variant="secondary" onClick={handlePayAll} disabled={!eligibleInvoices.some(invoice => invoice.invoice_date <= paymentDate)}>
                                                Fill open balances
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            </div>

                            {showCrossAgreement && partyDocsApi.error && (
                                <div className="space-y-2">
                                    <ErrorAlert error={partyDocsApi.error} inline />
                                    <Button type="button" variant="secondary" onClick={partyDocsApi.reload}>Retry loading documents</Button>
                                </div>
                            )}
                            {hasUnavailableAllocation && (
                                <div role="alert" className="flex items-center gap-2 text-xs text-rose-700">
                                    A selected document is no longer available. Clear allocations and review the open balances.
                                    <Button type="button" variant="ghost" onClick={handleClearAllocations}>Clear allocations</Button>
                                </div>
                            )}
                            {hasInvalidAllocationAmount && <p role="alert" className="text-xs text-rose-700">Enter positive allocation amounts with up to six decimal places, or clear the amount.</p>}
                            {!hasUnavailableAllocation && !hasInvalidAllocationAmount && !allocationsAreValid
                                && <p role="alert" className="text-xs text-rose-700">Each allocation must fit the open balance, and the transaction date must be on or after the document date.</p>}
                            {!targetIsAllocated && <p role="alert" className="text-xs text-rose-700">Enter an allocation for the document you opened.</p>}
                            {!isAllocateMode && agreement.status === AgreementStatus.Closed && !agreementCanReceivePayment && targetIsAllocated
                                && <p role="alert" className="text-xs text-rose-700">Select an outstanding document on this closed agreement.</p>}
                            {partyDocsApi.loading && showCrossAgreement ? (
                                <LoadingState />
                            ) : eligibleInvoices.length > 0 ? (
                                <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white" aria-label={isCustomer ? 'Customer invoice allocations' : 'Owner bill allocations'}>
                                    {eligibleInvoices.map(inv => (
                                        <li key={inv.id} className="grid gap-3 px-3 py-3 text-sm sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1.5fr)] sm:items-end">
                                            <div className="space-y-1">
                                                <p className="break-words font-semibold text-slate-900">{inv.invoice_number}</p>
                                                {showCrossAgreement && (inv.agreement_reference || inv.vehicle_registration) && (
                                                    <p className="break-words text-xs text-slate-600">
                                                        {[inv.agreement_reference, inv.vehicle_registration].filter(Boolean).join(' · ')}
                                                    </p>
                                                )}
                                                <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                                                    <span>{formatBusinessDate(inv.invoice_date)}</span>
                                                    <StatusBadge status={inv.status} />
                                                </div>
                                            </div>
                                            <div>
                                                <div className="text-xs text-slate-600">Balance due</div>
                                                <div className="break-words font-semibold">
                                                    <MoneyDisplay value={inv.balance_due} currency={cur} preservePrecision />
                                                </div>
                                            </div>
                                            <div className="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-2">
                                                <Input
                                                    label="Apply amount"
                                                    aria-label={`Allocation for ${inv.invoice_number}`}
                                                    inputMode="decimal"
                                                    maxLength={21}
                                                    value={allocations[inv.id] || ''}
                                                    onChange={e => handleAllocationChange(inv.id, e.target.value)}
                                                    placeholder="0.00"
                                                    className="text-right"
                                                />
                                                <Button type="button" variant="secondary" onClick={() => handlePayFull(inv)}
                                                    disabled={inv.invoice_date > paymentDate} aria-label={`Fill open balance for ${inv.invoice_number}`}>
                                                    Full
                                                </Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <div className="rounded-xl border border-dashed border-slate-200 p-4 text-center text-xs text-slate-500">
                                    {isCustomer ? 'No open customer invoices in this currency.' : 'No open owner bills in this currency.'}
                                </div>
                            )}
                        </div>}

                        {/* Payment Lines Table (Only in New Payment Mode) */}
                        {!isAllocateMode && (
                            <div className="space-y-3">
                                <ErrorAlert error={methodsApi.error} inline />
                                {methodsApi.error ? (
                                    <Button type="button" variant="secondary" onClick={methodsApi.reload}>Retry loading methods</Button>
                                ) : !methodsApi.loading && paymentMethods.length === 0 && (
                                    <p role="status" className="text-sm text-amber-800">No active payment methods are available for this transaction direction.</p>
                                )}
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h4 className="text-sm font-bold text-slate-900 uppercase tracking-wider">
                                            Payment methods
                                        </h4>
                                        <p className="text-xs text-slate-500">
                                            Add a line for each payment method used.
                                        </p>
                                    </div>
                                    {lines.length === 1 && isPositiveDecimal(totalAllocatedAmount) && (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={handleFillLineTotal}
                                            className="text-xs"
                                        >
                                            Set amount to allocated total
                                        </Button>
                                    )}
                                </div>

                                <PaymentLineTable
                                    lines={lines}
                                    methods={paymentMethods}
                                    methodsLoading={methodsApi.loading}
                                    total={totalLinesAmount}
                                    maxFractionDigits={PAYMENT_RECORD_FRACTION_DIGITS}
                                    hideTotal
                                    onLineChange={handleLineChange}
                                    onMetadataChange={handleMetadataChange}
                                    onAddLine={handleAddLine}
                                    onRemoveLine={handleRemoveLine}
                                />
                            </div>
                        )}

                        {/* Notes */}
                        {!isAllocateMode && (
                            <Textarea
                                label={requiresBackdateReason ? 'Reason for backdating' : 'Notes'}
                                value={notes}
                                onChange={e => setNotes(e.target.value)}
                                required={requiresBackdateReason}
                                maxLength={5000}
                                rows={2}
                            />
                        )}

                        {/* Summary / Reconciliation Footer */}
                        <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-2">
                            <div className="flex justify-between text-xs text-slate-600">
                                <span>{isAllocateMode ? 'Available before allocation' : 'Payment total'}</span>
                                <span className="font-bold text-slate-900">
                                    <MoneyDisplay value={totalLinesAmount} currency={cur} preservePrecision />
                                </span>
                            </div>
                            <div className="flex justify-between text-xs text-slate-600">
                                <span>{isCustomer ? 'Applied to customer invoices' : 'Applied to owner bills'}</span>
                                <span className="font-bold text-emerald-700">
                                    <MoneyDisplay value={totalAllocatedAmount} currency={cur} preservePrecision />
                                </span>
                            </div>
                            {compareDecimalStrings(totalLinesAmount, totalAllocatedAmount) > 0 && (
                                <div className="flex justify-between text-xs text-indigo-700 font-semibold pt-1 border-t border-slate-200">
                                    <span>Remaining unapplied</span>
                                    <span>
                                        <MoneyDisplay
                                            value={subtractDecimal(totalLinesAmount, totalAllocatedAmount)}
                                            currency={cur}
                                            preservePrecision
                                        />
                                    </span>
                                </div>
                            )}
                            {compareDecimalStrings(totalAllocatedAmount, totalLinesAmount) > 0 && (
                                <div role="alert" className="text-xs text-rose-700 font-semibold pt-1">
                                    Reduce the allocation or increase the payment amount.
                                </div>
                            )}
                        </div>

                        {/* Modal Action Buttons */}
                        <div className="sticky bottom-0 z-10 -mx-6 grid grid-cols-[auto_minmax(0,1fr)] gap-2 border-t border-slate-200 bg-white px-3 py-3 sm:flex sm:justify-end sm:px-6">
                            <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                loading={submitting}
                                disabled={!canSubmit}
                            >
                                {isAllocateMode
                                    ? 'Confirm Allocation'
                                    : isCustomer
                                        ? 'Record Customer Receipt'
                                        : 'Record Owner Disbursement'}
                            </Button>
                        </div>
                        </fieldset>
                    </form>
                )}
            </div>
        </Modal>
    );
}
