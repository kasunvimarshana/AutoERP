/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect } from 'react';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { generateOwnerSettlementBill, searchOwnerAgreements } from './agreementApi';
import { previewRentalOwnerBill, type RentalLineChoice, type RentalOwnerBillPreview } from './rentalBillingApi';
import { RentalLineReview, rentalLineChanges } from './RentalLineReview';

interface Props {
    open: boolean;
    onClose: () => void;
    ownerAgreementId?: number;
    ownerAgreementReference?: string;
    defaultStartDate?: string;
    defaultEndDate?: string;
    defaultWhtRate?: string;
    onBillGenerated?: (bill: { id: number; invoice_number: string }) => void;
}

export function OwnerSettlementModal({
    open,
    onClose,
    ownerAgreementId,
    ownerAgreementReference,
    defaultStartDate,
    defaultEndDate,
    defaultWhtRate,
    onBillGenerated,
}: Props) {
    const today = businessDateInputValue();
    const startOfMonth = today.slice(0, 7) + '-01';

    const [selectedAgreement, setSelectedAgreement] = useState<NamedResource | null>(
        ownerAgreementId
            ? { id: ownerAgreementId, name: ownerAgreementReference || 'Selected owner agreement' }
            : null
    );
    const [startDate, setStartDate] = useState(defaultStartDate ?? startOfMonth);
    const [endDate, setEndDate] = useState(defaultEndDate ?? today);
    const [whtRate, setWhtRate] = useState(defaultWhtRate ?? '0');
    const [exchangeRate, setExchangeRate] = useState('1');
    const [invoiceDate, setInvoiceDate] = useState(today);
    const [dueDate, setDueDate] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [generatedBill, setGeneratedBill] = useState<{ id: number; invoice_number: string } | null>(null);
    const [review, setReview] = useState<RentalOwnerBillPreview | null>(null);
    const [lineChoices, setLineChoices] = useState<Record<string, RentalLineChoice>>({});
    const [reviewIsCurrent, setReviewIsCurrent] = useState(false);

    const activeAgreementId = ownerAgreementId ?? selectedAgreement?.id;
    const activeAgreementRef = ownerAgreementReference ?? selectedAgreement?.name;
    const hasUnappliedDeductions = isPositiveDecimal(review?.financial_breakdown.unapplied_deductions ?? '0');

    useEffect(() => {
        queueMicrotask(() => {
            setReview(null);
            setLineChoices({});
            setReviewIsCurrent(false);
            setExchangeRate('1');
            if (!open) {
                setGeneratedBill(null);
                setError(null);
                setSubmitting(false);
                return;
            }

            if (ownerAgreementId) {
                setSelectedAgreement({
                    id: ownerAgreementId,
                    name: ownerAgreementReference || 'Selected owner agreement',
                });
            } else {
                setSelectedAgreement(null);
            }

            setStartDate(defaultStartDate ?? startOfMonth);
            setEndDate(defaultEndDate ?? today);
            setInvoiceDate(today);
            setDueDate('');
            setWhtRate(defaultWhtRate ?? '0');
        });
    }, [open, ownerAgreementId, ownerAgreementReference, defaultStartDate, defaultEndDate, defaultWhtRate, startOfMonth, today]);

    function resetReview() {
        setReview(null);
        setLineChoices({});
        setReviewIsCurrent(false);
    }

    async function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        setError(null);
        setGeneratedBill(null);

        if (!activeAgreementId) {
            setError(toApiError(new Error('Please select an owner agreement to generate a settlement bill.')));
            return;
        }

        setSubmitting(true);

        try {
            const choices = rentalLineChanges(review?.review_lines ?? [], lineChoices);
            const inputs = {
                owner_agreement_id: activeAgreementId,
                start_date: startDate,
                end_date: endDate,
                wht_rate: whtRate,
                invoice_date: invoiceDate,
                ...(choices.length ? { line_choices: choices } : {}),
            };
            if (!review || !reviewIsCurrent) {
                setReview(await previewRentalOwnerBill(inputs));
                setReviewIsCurrent(true);
                return;
            }
            if (hasUnappliedDeductions) return;

            const bill = await generateOwnerSettlementBill({
                ...inputs,
                expected_version: review.agreement.version,
                preview_token: review.preview_token,
                due_date: dueDate || null,
                exchange_rate: exchangeRate,
            });

            setGeneratedBill(bill);
            if (onBillGenerated) {
                onBillGenerated(bill);
            }
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) resetReview();
            setError(failure);
        } finally {
            setSubmitting(false);
        }
    }

    const title = activeAgreementRef
        ? `Generate Inbound AP Supplier Bill · ${activeAgreementRef}`
        : 'Generate Inbound AP Supplier Bill';

    return (
        <Modal open={open} title={title} onClose={onClose} closeDisabled={submitting}>
            {generatedBill ? (
                <div className="space-y-4">
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">
                        <h4 className="font-bold text-sm">Supplier Purchase Invoice Created</h4>
                        <p className="text-xs mt-1">
                            Official Accounts Payable Inbound Bill <span className="font-bold">{generatedBill.invoice_number}</span> has been created with base rent disbursements{Number(whtRate) > 0 ? `, ${whtRate}% Withholding Tax deduction` : ''}, and confirmed maintenance expense offsets.
                        </p>
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="primary"
                            onClick={() => {
                                setGeneratedBill(null);
                                onClose();
                            }}
                        >
                            Done
                        </Button>
                    </div>
                </div>
            ) : (
                <form onSubmit={handleSubmit} className="space-y-4">
                    <ErrorAlert error={error} inline />

                    <p className="text-xs text-slate-600">
                        Review charges from the Owner agreement and finalized usage before creating the bill.
                    </p>

                    {!ownerAgreementId && (
                        <LookupSelect
                            label="Vehicle Owner Agreement"
                            value={selectedAgreement}
                            onChange={value => { setSelectedAgreement(value); resetReview(); }}
                            disabled={submitting}
                            search={searchOwnerAgreements}
                            placeholder="Select active owner agreement..."
                            loadOnOpen
                            required
                        />
                    )}

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Input
                            label="Settlement Period Start"
                            type="date"
                            value={startDate}
                            onChange={e => { setStartDate(e.target.value); resetReview(); }}
                            disabled={submitting}
                            hint="Start of calculation cycle"
                            required
                        />
                        <Input
                            label="Settlement Period End"
                            type="date"
                            value={endDate}
                            onChange={e => { setEndDate(e.target.value); resetReview(); }}
                            min={startDate}
                            disabled={submitting}
                            hint="End of calculation cycle"
                            required
                        />
                    </div>

                    <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 space-y-1">
                        <p>Net payable = charges including tax − withholding − confirmed deductions</p>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <Input
                            label="WHT Rate (%)"
                            type="number"
                            step="0.000001"
                            min="0"
                            max="100"
                            value={whtRate}
                            onChange={e => { setWhtRate(e.target.value); setReviewIsCurrent(false); }}
                            hint="Leave at zero to use the supplier tax profile. A manual rate applies to the reviewed charges."
                            disabled={submitting}
                            required
                        />
                        <Input
                            label="Bill Invoice Date"
                            type="date"
                            value={invoiceDate}
                            onChange={e => { setInvoiceDate(e.target.value); resetReview(); }}
                            disabled={submitting}
                            hint="AP ledger posting date"
                            required
                        />
                        <Input
                            label="Payment Due Date"
                            type="date"
                            value={dueDate}
                            onChange={e => setDueDate(e.target.value)}
                            min={invoiceDate}
                            disabled={submitting}
                            hint="Contractual payment due date"
                        />
                        <Input
                            label="Exchange rate"
                            type="number"
                            step="0.000001"
                            min="0.000001"
                            value={exchangeRate}
                            onChange={e => setExchangeRate(e.target.value)}
                            hint="Agreement currency to ledger currency. Use 1 when they match."
                            disabled={submitting}
                            required
                        />
                    </div>

                    {review && (
                        <section className="space-y-2 rounded-lg border border-slate-200 p-3" aria-label="Bill breakdown">
                            <RentalLineReview
                                lines={review.review_lines ?? []}
                                choices={lineChoices}
                                onChange={choices => { setLineChoices(choices); setReviewIsCurrent(false); }}
                                currency={review.currency_code}
                                disabled={submitting}
                            />
                            {review.adjustments.filter(adjustment => adjustment.type === 'withholding').map(adjustment => (
                                <div key={adjustment.name} className="flex justify-between gap-3 text-sm">
                                    <span>{adjustment.name}</span>
                                    <MoneyDisplay value={'-' + adjustment.amount} currency={review.currency_code} />
                                </div>
                            ))}
                            <div className="flex justify-between gap-3 border-t border-slate-200 pt-2 font-semibold">
                                <span>{reviewIsCurrent ? 'Net payable' : 'Net payable from last review'}</span>
                                <MoneyDisplay value={review.financial_breakdown.net_payable} currency={review.currency_code} />
                            </div>
                            {isPositiveDecimal(review.financial_breakdown.tax_amount ?? '0') && (
                            <p className="text-xs text-slate-600">
                                Includes <MoneyDisplay value={review.financial_breakdown.tax_amount ?? '0'} currency={review.currency_code} /> in supplier tax.
                            </p>
                        )}
                        {hasUnappliedDeductions && (
                                <p role="alert" className="text-sm text-red-700">
                                    Confirmed deductions exceed the available amount by <MoneyDisplay value={review.financial_breakdown.unapplied_deductions} />. Review the deduction records before creating the bill.
                                </p>
                            )}
                        </section>
                    )}

                    <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
                        <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" loading={submitting} disabled={reviewIsCurrent && hasUnappliedDeductions}>
                            {reviewIsCurrent ? 'Create owner bill draft' : 'Review owner bill'}
                        </Button>
                    </div>
                </form>
            )}
        </Modal>
    );
}
