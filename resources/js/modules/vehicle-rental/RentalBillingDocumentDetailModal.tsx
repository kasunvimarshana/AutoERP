/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { openSameOriginPreview } from '@/shared/utils/safeNavigation';
import { exportDocument } from '@/shared/utils/reportExport';
import React, { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Textarea } from '@/shared/components/Textarea';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay as CurrencyMoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { resolveCurrencyDecimalPlaces } from '@/shared/utils/currency';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { getInvoiceSignedPrintLink } from '@/modules/invoice/invoiceApi';
import { AgreementKind, type Agreement } from './agreements';
import { getAgreement } from './agreementApi';
import { AgreementPaymentModal } from './AgreementPaymentModal';
import {
    getRentalBillingDetail,
    updateRentalBillingDocument,
    cancelRentalBillingDocument,
    type RentalBillingDetail,
} from './rentalBillingApi';

function MoneyDisplay(props: React.ComponentProps<typeof CurrencyMoneyDisplay>) {
    const recordedPrecision = (String(props.value ?? '').split('.')[1] ?? '').replace(/0+$/, '').length;
    return <CurrencyMoneyDisplay {...props} decimalPlaces={Math.max(resolveCurrencyDecimalPlaces(props.currency), recordedPrecision)} />;
}

interface Props {
    open: boolean;
    onClose: () => void;
    documentId: number | null;
    onDocumentUpdated?: () => void;
}

export function RentalBillingDocumentDetailModal({
    open,
    onClose,
    documentId,
    onDocumentUpdated,
}: Props) {
    const [detail, setDetail] = useState<RentalBillingDetail | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    // Editing draft
    const [editing, setEditing] = useState(false);
    const [editDueDate, setEditDueDate] = useState('');
    const [editNotes, setEditNotes] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);

    // Cancellation prompt
    const [cancelling, setCancelling] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [submittingCancel, setSubmittingCancel] = useState(false);

    // Printing
    const [printing, setPrinting] = useState(false);

    // Recording Payment
    const [openPaymentModal, setOpenPaymentModal] = useState(false);
    const [linkedAgreement, setLinkedAgreement] = useState<Agreement | null>(null);
    const [loadingPaymentContext, setLoadingPaymentContext] = useState(false);

    useEffect(() => {
        if (!open || !documentId) {
            queueMicrotask(() => {
                setDetail(null);
                setEditing(false);
                setCancelling(false);
                setError(null);
            });
            return;
        }

        let active = true;
        queueMicrotask(() => {
            if (!active) return;
            setLoading(true);
            setError(null);
        });

        getRentalBillingDetail(documentId)
            .then(data => {
                if (active) {
                    setDetail(data);
                    setEditDueDate(data.due_date ?? '');
                    setEditNotes(data.notes ?? '');
                }
            })
            .catch(err => {
                if (active) {
                    setError(toApiError(err));
                }
            })
            .finally(() => {
                if (active) {
                    setLoading(false);
                }
            });

        return () => {
            active = false;
        };
    }, [open, documentId]);

    async function handleSaveEdit(e: React.FormEvent) {
        e.preventDefault();
        if (!detail) return;

        setSavingEdit(true);
        setError(null);

        try {
            const updated = await updateRentalBillingDocument(detail.id, {
                expected_version: detail.row_version,
                due_date: editDueDate || null,
                notes: editNotes || null,
            });
            setDetail(updated);
            setEditing(false);
            if (onDocumentUpdated) {
                onDocumentUpdated();
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSavingEdit(false);
        }
    }

    async function handleConfirmCancel(e: React.FormEvent) {
        e.preventDefault();
        if (!detail) return;

        if (cancelReason.trim().length < 5) {
            setError(toApiError(new Error('Cancellation reason must be at least 5 characters.')));
            return;
        }

        setSubmittingCancel(true);
        setError(null);

        try {
            const updated = await cancelRentalBillingDocument(detail.id, {
                expected_version: detail.row_version,
                reason: cancelReason.trim(),
            });
            setDetail(updated);
            setCancelling(false);
            if (onDocumentUpdated) {
                onDocumentUpdated();
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmittingCancel(false);
        }
    }

    async function handlePrint(format: 'print' | 'pdf' = 'print') {
        if (!detail?.can_print) return;
        setError(null);
        setPrinting(true);
        try {
            await openSameOriginPreview(async () => {
                const links = await getInvoiceSignedPrintLink(detail.id);
                return format === 'pdf' ? links.pdf_url : links.print_url;
            });
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setPrinting(false);
        }
    }

    async function handleLaunchPayment() {
        if (!detail || !detail.agreement?.id) {
            setError(toApiError(new Error('This document does not have a linked agreement for payment allocation.')));
            return;
        }

        setLoadingPaymentContext(true);
        setError(null);

        try {
            const kind = detail.direction === 'outbound' ? AgreementKind.Customer : AgreementKind.Owner;
            const ag = await getAgreement(kind, detail.agreement.id);
            setLinkedAgreement(ag);
            setOpenPaymentModal(true);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setLoadingPaymentContext(false);
        }
    }

    if (!open) return null;

    const title = detail
        ? `${detail.direction === 'outbound' ? 'Customer Invoice' : 'Vehicle Owner Bill'} · ${detail.invoice_number}`
        : 'Billing Document Details';
    const hasLineDiscounts = detail?.lines.some(line => Number(line.discount_amount) !== 0);
    const hasInclusiveTax = detail?.lines.some(line => Number(line.included_tax ?? 0) !== 0);
    const currency = detail ? { ...detail.currency, id: detail.currency.id ?? detail.currency.code } : undefined;

    return (
        <>
            <Modal
                open={open}
                title={title}
                onClose={onClose}
                closeDisabled={savingEdit || submittingCancel || printing || loadingPaymentContext}
            >
            {loading && <LoadingState label="Loading document details..." />}

            {!loading && detail && (
                <div className="space-y-6">
                    <ErrorAlert error={error} inline />

                    {/* Document Header & Status Strip */}
                    <div className="flex flex-wrap items-center justify-between gap-4 p-4 rounded-xl bg-slate-50 border border-slate-200">
                        <div className="space-y-1">
                            <div className="flex items-center gap-2">
                                <span className="font-mono text-base font-bold text-slate-900">
                                    {detail.invoice_number}
                                </span>
                                <span className="text-xs uppercase px-2 py-0.5 rounded font-semibold bg-slate-200 text-slate-700">
                                    {detail.direction === 'outbound' ? 'Accounts Receivable' : 'Accounts Payable'}
                                </span>
                            </div>
                            <div className="text-xs text-slate-500">
                                {detail.balance_status === 'unposted' ? 'Document date' : 'Issued'}{' '}
                                <span className="font-medium text-slate-700">{detail.invoice_date ?? '-'}</span>
                                {detail.due_date && (
                                    <> &bull; Due: <span className="font-medium text-slate-700">{detail.due_date}</span></>
                                )}
                            </div>
                        </div>

                        <div className="flex items-center gap-2">
                            <StatusBadge status={detail.status} />
                            {!['draft', 'approved', 'cancelled', 'void', 'reversed'].includes(detail.status) && (
                                <StatusBadge status={detail.balance_status} label={{
                                    paid: 'Settled',
                                    overdue: 'Overdue',
                                    partially_paid: 'Partially settled',
                                    cancelled: 'Closed',
                                    unposted: 'Awaiting posting',
                                    credit_available: 'Credit available',
                                    credit_applied: 'Credit applied',
                                    overpaid: 'Overpaid',
                                    unpaid: 'Unpaid',
                                }[detail.balance_status]} />
                            )}
                        </div>
                    </div>

                    {['cancelled', 'void', 'reversed'].includes(detail.status) && (
                        <div className="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-xs">
                            <div className="font-bold">This document is closed.</div>
                            {detail.cancellation_reason && (
                                <div className="mt-1">
                                    <span className="font-semibold">Reason:</span> {detail.cancellation_reason}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Party & Agreement Context Card */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div className="p-4 rounded-xl border border-slate-200 bg-white space-y-2">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-400">
                                {detail.direction === 'outbound' ? 'Customer Information' : 'Vehicle Owner Information'}
                            </h4>
                            <div className="font-semibold text-slate-900">{detail.party.name}</div>
                            <div className="text-xs text-slate-500 flex flex-wrap gap-x-4">
                                <span>Code: <span className="text-slate-700">{detail.party.code}</span></span>
                                {detail.party.phone && (
                                    <span>Phone: <span className="text-slate-700">{detail.party.phone}</span></span>
                                )}
                            </div>
                            {detail.party.address && <div className="text-xs text-slate-700">{detail.party.address}</div>}
                            {detail.party.email && <div className="text-xs text-slate-700">{detail.party.email}</div>}
                            {detail.party.tin && <div className="text-xs text-slate-700">TIN {detail.party.tin}</div>}
                            {detail.party.vat_registration_number && <div className="text-xs text-slate-700">VAT registration {detail.party.vat_registration_number}</div>}
                            {detail.party.svat_registration_number && <div className="text-xs text-slate-700">SVAT registration {detail.party.svat_registration_number}</div>}
                        </div>

                        <div className="p-4 rounded-xl border border-slate-200 bg-white space-y-2">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-400">
                                Rental & Vehicle Context
                            </h4>
                            <div className="text-xs space-y-1">
                                <div>
                                    <span className="text-slate-500">Agreement Ref:</span>{' '}
                                    <span className="font-medium text-slate-800">
                                        {detail.agreement?.reference ?? 'Direct Billing'}
                                    </span>
                                </div>
                                {(detail.supply_period_start || detail.supply_period_end) ? (
                                    <div>
                                        <span className="text-slate-500">Rental period</span>{' '}
                                        <span className="font-medium text-slate-800">
                                            {[detail.supply_period_start, detail.supply_period_end].filter(Boolean).join(' to ')}
                                        </span>
                                    </div>
                                ) : detail.supply_date && (
                                    <div>
                                        <span className="text-slate-500">Supply date</span>{' '}
                                        <span className="font-medium text-slate-800">{detail.supply_date}</span>
                                    </div>
                                )}
                                <div>
                                    <span className="text-slate-500">Vehicle:</span>{' '}
                                    <span className="font-medium text-slate-800">
                                        {detail.vehicle?.registration_number
                                            ? `${detail.vehicle.registration_number} (${detail.vehicle.make_model ?? 'Vehicle'})`
                                            : 'Fleet / Multiple'}
                                    </span>
                                </div>
                                {detail.driver_name && (
                                    <div>
                                        <span className="text-slate-500">Assigned Driver:</span>{' '}
                                        <span className="font-medium text-slate-800">{detail.driver_name}</span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Telematics & Operations Summary Strip */}
                    {detail.telematics && detail.telematics.has_charts && (
                        <div className="p-4 rounded-xl border border-indigo-100 bg-indigo-50/50 space-y-2">
                            <div className="flex items-center justify-between">
                                <h4 className="text-xs font-bold uppercase tracking-wider text-indigo-900">
                                    Operational & Telematics Summary
                                </h4>
                                <span className="text-2xs font-semibold px-2 py-0.5 rounded bg-indigo-100 text-indigo-800">
                                    {detail.telematics.trips_count} Running {detail.telematics.trips_count === 1 ? 'Chart' : 'Charts'} Attached
                                </span>
                            </div>
                            <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                                <div className="p-2.5 rounded-lg bg-white border border-indigo-100/80">
                                    <div className="text-2xs text-slate-500 font-medium">Commercial Distance</div>
                                    <div className="font-mono font-bold text-slate-900 text-sm mt-0.5">
                                        {Number(detail.telematics.commercial_km).toLocaleString()} km
                                    </div>
                                </div>
                                <div className="p-2.5 rounded-lg bg-white border border-indigo-100/80">
                                    <div className="text-2xs text-slate-500 font-medium">Normal OT</div>
                                    <div className="font-mono font-bold text-slate-900 text-sm mt-0.5">
                                        {detail.telematics.normal_ot_hours} hrs
                                    </div>
                                </div>
                                <div className="p-2.5 rounded-lg bg-white border border-indigo-100/80">
                                    <div className="text-2xs text-slate-500 font-medium">Double OT</div>
                                    <div className="font-mono font-bold text-slate-900 text-sm mt-0.5">
                                        {detail.telematics.double_ot_hours} hrs
                                    </div>
                                </div>
                                <div className="p-2.5 rounded-lg bg-white border border-indigo-100/80">
                                    <div className="text-2xs text-slate-500 font-medium">Triple OT</div>
                                    <div className="font-mono font-bold text-slate-900 text-sm mt-0.5">
                                        {detail.telematics.triple_ot_hours} hrs
                                    </div>
                                </div>
                                <div className="p-2.5 rounded-lg bg-white border border-indigo-100/80">
                                    <div className="text-2xs text-slate-500 font-medium">Night Outs</div>
                                    <div className="font-mono font-bold text-slate-900 text-sm mt-0.5">
                                        {detail.telematics.night_outs} nights
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Itemized Lines */}
                    <div className="space-y-2">
                        <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">
                            {detail.invoice_type === 'credit' ? 'Itemized credits' : 'Itemized charges'}
                        </h4>
                        {hasInclusiveTax && <p className="text-xs text-slate-600">Tax shown as included is already part of the unit rate.</p>}
                        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-2xs">
                            <table className="min-w-full text-xs text-left">
                                <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold">
                                    <tr>
                                        <th className="py-2.5 px-3 w-12 text-center">#</th>
                                        <th className="py-2.5 px-3">Description</th>
                                        <th className="py-2.5 px-3 text-right">Qty</th>
                                        <th className="py-2.5 px-3 text-right">Unit Price</th>
                                        {hasLineDiscounts && (
                                            <th className="py-2.5 px-3 text-right">Discount</th>
                                        )}
                                        <th className="py-2.5 px-3 text-right">Other charge</th>
                                        <th className="py-2.5 px-3 text-right">Tax</th>
                                        <th className="py-2.5 px-3 text-right">Total</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 text-slate-800">
                                    {detail.lines.map((line, idx) => {
                                        return (
                                            <tr key={line.id || idx} className="hover:bg-slate-50/50">
                                                <td className="py-2 px-3 text-center text-slate-400">{line.line_number}</td>
                                                <td className="py-2 px-3 font-medium text-slate-900">
                                                    {line.description}
                                                    {line.deductions?.map((deduction, index) => (
                                                        <p key={index} className="mt-1 text-xs text-slate-600">
                                                            {deduction.offset ? 'Offset by charge' : 'Included in discount'} · {deduction.label} (<MoneyDisplay value={deduction.amount} currency={currency} />)
                                                            {deduction.reason && <> · {deduction.reason}</>}
                                                        </p>
                                                    ))}
                                                    {line.formula && <p className="mt-1 text-xs text-slate-600">{line.formula}</p>}
                                                    {line.override_reason && (
                                                        <p className="mt-1 text-xs text-slate-600">
                                                            Calculated amount {line.generated_amount}. Changed because {line.override_reason}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="py-2 px-3 text-right font-mono">
                                                    {line.quantity.includes('.') ? line.quantity.replace(/\.?0+$/, '') : line.quantity}
                                                    {line.unit && <> {line.unit}</>}
                                                </td>
                                                <td className="py-2 px-3 text-right font-mono">
                                                    <MoneyDisplay value={line.unit_price} currency={currency} />
                                                </td>
                                                {hasLineDiscounts && (
                                                    <td className="py-2 px-3 text-right font-mono text-amber-700">
                                                        {Number(line.discount_amount) > 0 ? (
                                                            <>- <MoneyDisplay value={line.discount_amount} currency={currency} /></>
                                                        ) : (
                                                            '-'
                                                        )}
                                                    </td>
                                                )}
                                                <td className="py-2 px-3 text-right font-mono"><MoneyDisplay value={line.charge_amount ?? '0'} currency={currency} /></td>
                                                <td className="py-2 px-3 text-right font-mono text-slate-500">
                                                    <MoneyDisplay value={line.tax_total} currency={currency} />
                                                    {Number(line.included_tax ?? 0) !== 0 && (
                                                        <div>Included <MoneyDisplay value={line.included_tax} currency={currency} /></div>
                                                    )}
                                                    {line.tax_components?.map((tax, index) => (
                                                        <div key={index} className="text-2xs text-slate-500">
                                                            {tax.label}{tax.fixed ? '' : ` ${Number(tax.rate)}%`} · <MoneyDisplay value={tax.amount} currency={currency} />{tax.included && ' included'}
                                                        </div>
                                                    ))}
                                                </td>
                                                <td className="py-2 px-3 text-right font-mono font-semibold text-slate-900"><MoneyDisplay value={line.grand_total} currency={currency} /></td>
                                            </tr>
                                        );
                                    })}
                                    {detail.lines.length === 0 && (
                                        <tr>
                                            <td colSpan={hasLineDiscounts ? 8 : 7} className="py-4 text-center text-slate-400">
                                                No itemized lines recorded.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {/* Adjustments & Deductions Section */}
                    {detail.adjustments.length > 0 && (
                        <div className="space-y-2">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">
                                Adjustments & Statutory Deductions
                            </h4>
                            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                <table className="min-w-full text-xs text-left">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold">
                                        <tr>
                                            <th className="py-2 px-3">Adjustment Description</th>
                                            <th className="py-2 px-3">Type</th>
                                            <th className="py-2 px-3 text-center">Effect</th>
                                            <th className="py-2 px-3 text-right">Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 text-slate-800">
                                        {detail.adjustments.map((adj, idx) => (
                                            <tr key={adj.id || idx}>
                                                <td className="py-2 px-3 font-medium">
                                                    {adj.name}
                                                    {adj.description && <div className="text-slate-500">{adj.description}</div>}
                                                </td>
                                                <td className="py-2 px-3 capitalize text-slate-600">{adj.adjustment_type}</td>
                                                <td className="py-2 px-3 text-center">
                                                    <span className={`px-2 py-0.5 rounded text-2xs font-bold uppercase ${
                                                        adj.effect === 'decrease' ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800'
                                                    }`}>
                                                        {adj.effect}
                                                    </span>
                                                </td>
                                                <td className="py-2 px-3 text-right font-mono font-bold text-slate-900">
                                                    {adj.effect === 'decrease' ? '- ' : '+ '}
                                                    <MoneyDisplay value={adj.amount} currency={currency} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    <div className="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
                        <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">Document totals</h4>
                        <dl className="space-y-1.5 text-sm">
                            {[
                                { label: hasInclusiveTax ? 'Charges at stated rates before allowances' : 'Charges before allowances and tax', amount: detail.document_totals?.price_subtotal ?? detail.subtotal },
                                { label: 'Line allowances', amount: detail.document_totals?.line_discounts, optional: true },
                                { label: 'Additional line charges', amount: detail.document_totals?.line_charges, optional: true },
                                { label: 'Tax already included in prices', amount: detail.document_totals?.included_tax, optional: true },
                                { label: 'Recorded line variance', amount: detail.document_totals?.recorded_line_difference, optional: true },
                                { label: 'Line subtotal before tax', amount: detail.document_totals?.lines_before_tax, optional: true },
                                { label: 'Net document adjustments before tax', amount: detail.document_totals?.document_adjustments_before_tax, optional: true },
                                { label: 'Net amount before tax', amount: Number(detail.document_totals?.document_adjustments_before_tax ?? 0) !== 0 ? detail.document_totals?.net_before_tax : undefined, optional: true },
                                { label: 'Tax', amount: detail.document_totals?.ordinary_tax ?? detail.tax_total, optional: true },
                                { label: 'Withholding deducted', amount: detail.document_totals?.withholding, optional: true },
                                { label: 'Recorded total variance', amount: detail.document_totals?.recorded_total_difference, optional: true },
                                { label: detail.invoice_type === 'credit' ? 'Credit note total' : detail.direction === 'outbound' ? 'Invoice total' : 'Net bill total', amount: detail.grand_total },
                                { label: 'Payments applied', amount: detail.paid_total, optional: detail.invoice_type === 'credit' },
                                { label: detail.invoice_type === 'credit' ? 'Credit used' : 'Credits applied', amount: detail.credit_total },
                                {
                                    label: ['draft', 'approved'].includes(detail.status) ? 'Balance after posting'
                                        : ['cancelled', 'void', 'reversed'].includes(detail.status) ? 'Closed balance'
                                        : detail.invoice_type === 'credit' ? 'Credit remaining'
                                        : detail.balance_status === 'overpaid' ? 'Overpayment balance'
                                        : detail.direction === 'outbound' ? 'Amount due from customer' : 'Amount payable to owner',
                                    amount: detail.balance_due,
                                },
                            ].filter(row => !row.optional || Number(row.amount) !== 0 && row.amount !== undefined).map(row => (
                                <div key={row.label} className="flex justify-between gap-3">
                                    <dt>{row.label}</dt>
                                    <dd><MoneyDisplay value={row.amount ?? '0'} currency={currency} /></dd>
                                </div>
                            ))}
                        </dl>
                    </div>

                    {!!detail.credits?.length && (
                        <div className="space-y-2">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">
                                {detail.invoice_type === 'credit' ? 'Credit applied to documents' : 'Applied credit notes'}
                            </h4>
                            <dl className="divide-y rounded-xl border border-slate-200 bg-white px-3 text-sm">
                                {detail.credits.map((credit, index) => (
                                    <div key={index} className="flex justify-between gap-3 py-2">
                                        <dt>{credit.label}</dt>
                                        <dd><MoneyDisplay value={credit.amount} currency={currency} /></dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    )}

                    {/* Payment History & Allocations */}
                    {detail.invoice_type !== 'credit' && <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">
                                {detail.direction === 'outbound' ? 'Customer receipt allocations' : 'Owner disbursement allocations'}
                            </h4>
                            {detail.can_record_payment && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={handleLaunchPayment}
                                    loading={loadingPaymentContext}
                                >
                                    + Record Payment
                                </Button>
                            )}
                        </div>

                        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                            <table className="min-w-full text-xs text-left">
                                <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold">
                                    <tr>
                                        <th className="py-2 px-3">Date</th>
                                        <th className="py-2 px-3">Payment #</th>
                                        <th className="py-2 px-3">Method</th>
                                        <th className="py-2 px-3">Reference</th>
                                        <th className="py-2 px-3">Status</th>
                                        <th className="py-2 px-3 text-right">Allocated Amount</th>
                                        <th className="py-2 px-3 text-center">Receipt</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 text-slate-800">
                                    {detail.payments.map((p, idx) => (
                                        <tr key={p.id || idx}>
                                            <td className="py-2 px-3 text-slate-600">{p.payment_date ?? '-'}</td>
                                            <td className="py-2 px-3 font-mono font-medium text-slate-900">{p.payment_number}</td>
                                            <td className="py-2 px-3 capitalize">{p.method_name}</td>
                                            <td className="py-2 px-3 text-slate-500">{p.reference}</td>
                                            <td className="py-2 px-3 capitalize text-slate-600">{p.applied ? 'Applied' : p.status === 'active' ? 'Awaiting posting' : p.status}</td>
                                            <td className="py-2 px-3 text-right font-mono font-semibold">
                                                <MoneyDisplay value={p.allocated_amount} currency={currency} />
                                            </td>
                                            <td className="py-2 px-3 text-center">
                                                {p.receipt_url && (
                                                    <button
                                                        type="button"
                                                        onClick={() => exportDocument(p.receipt_url!, 'print')}
                                                        className="text-xs text-blue-600 hover:text-blue-800 font-medium underline"
                                                    >
                                                        Print Receipt
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {detail.payments.length === 0 && (
                                        <tr>
                                            <td colSpan={7} className="py-4 text-center text-slate-400">
                                                No payments have been allocated to this document yet.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>}

                    {/* Inline Edit Form for Draft Document */}
                    {editing && (
                        <form onSubmit={handleSaveEdit} className="p-4 rounded-xl border border-blue-200 bg-blue-50/50 space-y-3">
                            <h4 className="text-xs font-bold text-blue-900">Edit Draft Terms</h4>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <Input
                                    label="Payment Due Date"
                                    type="date"
                                    value={editDueDate}
                                    onChange={e => setEditDueDate(e.target.value)}
                                />
                            </div>
                            <Textarea
                                label="Internal Notes"
                                value={editNotes}
                                onChange={e => setEditNotes(e.target.value)}
                                rows={2}
                            />
                            <div className="flex justify-end gap-2 pt-1">
                                <Button type="button" variant="secondary" onClick={() => setEditing(false)} disabled={savingEdit}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="primary" loading={savingEdit}>
                                    Save Changes
                                </Button>
                            </div>
                        </form>
                    )}

                    {/* Cancellation Form Prompt */}
                    {cancelling && (
                        <form onSubmit={handleConfirmCancel} className="p-4 rounded-xl border border-rose-200 bg-rose-50 space-y-3">
                            <h4 className="text-xs font-bold text-rose-900">Void / Cancel Document</h4>
                            <p className="text-xs text-rose-800">
                                Cancelling will mark this document as void and release any reserved running charts or charges. A mandatory reason is required for accounting audit compliance.
                            </p>
                            <Input
                                label="Mandatory Reason for Cancellation"
                                value={cancelReason}
                                onChange={e => setCancelReason(e.target.value)}
                                placeholder="E.g. Customer cancelled rental agreement, rate adjustment..."
                                required
                            />
                            <div className="flex justify-end gap-2 pt-1">
                                <Button type="button" variant="secondary" onClick={() => setCancelling(false)} disabled={submittingCancel}>
                                    Back
                                </Button>
                                <Button type="submit" variant="danger" loading={submittingCancel}>
                                    Confirm Cancellation
                                </Button>
                            </div>
                        </form>
                    )}

                    {/* Footer Actions */}
                    <div className="flex flex-wrap items-center justify-between gap-2 pt-4 border-t border-slate-200">
                        <div className="flex items-center gap-2">
                            {detail.can_print && (
                                <>
                                    <Button type="button" variant="secondary" onClick={() => handlePrint('print')} loading={printing}>
                                        Print
                                    </Button>
                                    <Button type="button" variant="secondary" onClick={() => handlePrint('pdf')} loading={printing}>
                                        PDF
                                    </Button>
                                </>
                            )}
                            {detail.statement_url && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => exportDocument(detail.statement_url + '?format=print', 'print')}
                                >
                                    Statement
                                </Button>
                            )}
                            {detail.can_edit && !editing && !cancelling && (
                                <Button type="button" variant="secondary" onClick={() => setEditing(true)}>
                                    Edit Draft
                                </Button>
                            )}
                            {detail.can_cancel && !cancelling && (
                                <Button type="button" variant="danger" onClick={() => setCancelling(true)}>
                                    Cancel / Void
                                </Button>
                            )}
                        </div>

                        <div className="flex items-center gap-2">
                            {detail.can_review_invoice && (
                                <Link className="text-sm font-semibold text-blue-700 underline" to={`/invoices/${detail.id}`}>
                                    {['draft', 'approved'].includes(detail.status) ? 'Review in Invoice Register' : 'Open in Invoice Register'}
                                </Link>
                            )}
                            {detail.can_record_payment && (
                                <Button
                                    type="button"
                                    variant="primary"
                                    onClick={handleLaunchPayment}
                                    loading={loadingPaymentContext}
                                >
                                    Record Payment
                                </Button>
                            )}
                            <Button type="button" variant="secondary" onClick={onClose}>
                                Close
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </Modal>

        {openPaymentModal && linkedAgreement && detail && (
            <AgreementPaymentModal
                open={openPaymentModal}
                onClose={() => {
                    setOpenPaymentModal(false);
                    if (detail.id) {
                        getRentalBillingDetail(detail.id).then(setDetail);
                    }
                    if (onDocumentUpdated) {
                        onDocumentUpdated();
                    }
                }}
                kind={detail.direction === 'outbound' ? AgreementKind.Customer : AgreementKind.Owner}
                agreement={linkedAgreement}
                initialInvoiceId={detail.id}
                openInvoices={[
                    {
                        id: detail.id,
                        invoice_number: detail.invoice_number,
                        invoice_date: detail.invoice_date ?? '',
                        due_date: detail.due_date,
                        invoice_type: detail.invoice_type,
                        document_kind: detail.direction,
                        status: detail.status,
                        grand_total: detail.grand_total,
                        paid_total: detail.paid_total,
                        balance_due: detail.balance_due,
                        currency_id: detail.currency.id,
                    },
                ]}
                onPaymentSuccess={() => {
                    setOpenPaymentModal(false);
                    if (detail.id) {
                        getRentalBillingDetail(detail.id).then(setDetail);
                    }
                    if (onDocumentUpdated) {
                        onDocumentUpdated();
                    }
                }}
            />
        )}
        </>
    );
}
