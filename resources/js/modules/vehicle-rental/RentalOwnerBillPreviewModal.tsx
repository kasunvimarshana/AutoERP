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
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { LoadingState } from '@/shared/components/LoadingState';
import { useAbortableRequest } from '@/shared/hooks/useAbortableRequest';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { searchOwnerAgreements } from './agreementApi';
import {
    previewRentalOwnerBill,
    type RentalOwnerBillPreview,
} from './rentalBillingApi';

interface Props {
    open: boolean;
    onClose: () => void;
    initialAgreementId?: number;
    onProceedToGenerateBill?: (agreementId: number, startDate: string, endDate: string, whtRate: string) => void;
}

export function RentalOwnerBillPreviewModal({
    open,
    onClose,
    initialAgreementId,
    onProceedToGenerateBill,
}: Props) {
    const today = businessDateInputValue();
    const startOfMonth = today.slice(0, 7) + '-01';

    const [selectedAgreement, setSelectedAgreement] = useState<NamedResource | null>(() => (
        initialAgreementId ? { id: initialAgreementId, name: 'Selected owner agreement' } : null
    ));
    const [startDate, setStartDate] = useState(startOfMonth);
    const [endDate, setEndDate] = useState(today);
    const [whtRate, setWhtRate] = useState('0');

    const [review, setReview] = useState<{ inputs: string; result: RentalOwnerBillPreview } | null>(null);
    const { nextSignal, abort } = useAbortableRequest();
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    const payload = selectedAgreement ? {
        owner_agreement_id: selectedAgreement.id,
        start_date: startDate,
        end_date: endDate,
        wht_rate: whtRate,
    } : null;
    const inputs = JSON.stringify(payload);
    const preview = open && review?.inputs === inputs ? review.result : null;

    useEffect(() => {
        queueMicrotask(() => {
            if (!open) {
                abort();
                setReview(null);
                setLoading(false);
                setError(null);
            } else if (initialAgreementId) {
                setSelectedAgreement({ id: initialAgreementId, name: 'Selected owner agreement' });
            }
        });
    }, [abort, open, initialAgreementId]);

    async function handleCalculatePreview(e?: React.FormEvent) {
        if (e) e.preventDefault();

        if (!payload) {
            setError(toApiError(new Error('Select a vehicle owner agreement to preview settlement.')));
            return;
        }

        const signal = nextSignal();
        setLoading(true);
        setReview(null);
        setError(null);
        try {
            const data = await previewRentalOwnerBill(payload, signal);
            if (!signal.aborted) setReview({ inputs, result: data });
        } catch (err) {
            if (!signal.aborted) setError(toApiError(err));
        } finally {
            if (!signal.aborted) setLoading(false);
        }
    }

    return (
        <Modal
            open={open}
            onClose={onClose}
            title="Vehicle Owner Bill & Settlement Preview"
        >
            <div className="space-y-6">
                {error && <ErrorAlert error={error} inline />}

                {/* Form Controls */}
                <form onSubmit={handleCalculatePreview} className="bg-slate-50 p-4 rounded-xl border border-slate-200 space-y-4">
                    <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                        <div className="md:col-span-2">
                            <LookupSelect
                                label="Vehicle Owner Agreement"
                                value={selectedAgreement}
                                onChange={setSelectedAgreement}
                                search={searchOwnerAgreements}
                                placeholder="Search by lessor or agreement ref..."
                            />
                        </div>

                        <div>
                            <Input
                                label="Start Date"
                                type="date"
                                value={startDate}
                                onChange={e => setStartDate(e.target.value)}
                            />
                        </div>

                        <div>
                            <Input
                                label="End Date"
                                type="date"
                                value={endDate}
                                onChange={e => setEndDate(e.target.value)}
                            />
                        </div>

                        <div>
                            <Input
                                label="WHT (%)"
                                type="number"
                                step="0.000001"
                                min="0"
                                max="100"
                                value={whtRate}
                                onChange={e => setWhtRate(e.target.value)}
                            />
                        </div>
                    </div>

                    <div className="flex justify-end items-center pt-2">
                        <Button type="submit" variant="primary" disabled={loading} loading={loading}>
                            Generate Settlement Preview
                        </Button>
                    </div>
                </form>

                {loading && <LoadingState label="Calculating owner base lease, usage charges, and statutory tax deductions..." />}

                {/* Settlement Document View */}
                {review && !preview && <p role="status" className="text-sm text-slate-600">Inputs changed. Generate a new settlement preview to review the updated amounts.</p>}
                {preview && !loading && (
                    <div className="border border-purple-200 rounded-xl bg-white shadow-xs overflow-hidden">
                        {/* Status Strip */}
                        <div className="bg-purple-50 px-6 py-3 border-b border-purple-100 flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-3">
                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider bg-purple-100 text-purple-800">
                                    Supplier Bill Pro-Forma Preview
                                </span>
                                <span className="text-xs font-semibold text-slate-700">
                                    Ref: <span className="font-mono">{preview.bill_number}</span>
                                </span>
                            </div>
                            <div className="text-xs text-slate-500">
                                Date: <span className="font-semibold">{preview.document_date}</span> · Period: <span className="font-semibold">{preview.period.from}</span> to <span className="font-semibold">{preview.period.until}</span>
                            </div>
                        </div>

                        {/* Lessor & Vehicle Context */}
                        <div className="p-6 grid grid-cols-1 md:grid-cols-2 gap-6 border-b border-slate-100">
                            <div>
                                <h4 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-2">
                                    Lessor / Vehicle Owner (Supplier)
                                </h4>
                                <div className="text-sm font-semibold text-slate-900">
                                    {preview.supplier?.name ?? 'Vehicle Owner'}
                                </div>
                                <div className="text-xs text-slate-500 mt-1">
                                    Agreement: <span className="font-medium">{preview.agreement.reference}</span>
                                </div>
                            </div>

                            <div>
                                <h4 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-2">
                                    Assigned Vehicle & Contract
                                </h4>
                                <div className="text-sm font-semibold text-slate-900">
                                    {preview.agreement.vehicle?.registration_number ?? 'Fleet Vehicle'}
                                </div>
                                {preview.agreement.vehicle?.make && (
                                    <div className="text-xs text-slate-500">
                                        {preview.agreement.vehicle.make} {preview.agreement.vehicle.model ?? ''}
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Itemized Charges Table */}
                        <div className="p-6">
                            <h4 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">
                                Itemized Lessor Payable Charges
                            </h4>
                            <div className="overflow-x-auto border border-slate-200 rounded-lg">
                                <table className="min-w-full divide-y divide-slate-200 text-sm">
                                    <thead className="bg-slate-50 text-slate-600 text-xs font-semibold uppercase tracking-wider">
                                        <tr>
                                            <th className="px-4 py-3 text-left w-12">#</th>
                                            <th className="px-4 py-3 text-left">Description</th>
                                            <th className="px-4 py-3 text-right w-24">Qty</th>
                                            <th className="px-4 py-3 text-right w-36">Gross Payable</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 bg-white">
                                        {preview.lines.map(line => (
                                            <tr key={line.line_number} className="hover:bg-slate-50/50">
                                                <td className="px-4 py-3 text-slate-400 font-mono text-xs">{line.line_number}</td>
                                                <td className="px-4 py-3 font-medium text-slate-900">{line.description}</td>
                                                <td className="px-4 py-3 text-right text-slate-600">{line.quantity} {line.unit}</td>
                                                <td className="px-4 py-3 text-right font-mono font-semibold text-slate-900">
                                                    <MoneyDisplay currency={preview.currency_code} value={line.line_total} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {/* Deductions & Statutory Adjustments Table */}
                        {preview.adjustments.length > 0 && (
                            <div className="p-6 pt-0">
                                <h4 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">
                                    Statutory Tax & Fleet Chargeback Deductions
                                </h4>
                                <div className="overflow-x-auto border border-amber-200 rounded-lg">
                                    <table className="min-w-full divide-y divide-amber-100 text-sm">
                                        <thead className="bg-amber-50 text-amber-900 text-xs font-semibold uppercase tracking-wider">
                                            <tr>
                                                <th className="px-4 py-2 text-left">Adjustment / Recovery</th>
                                                <th className="px-4 py-2 text-left">Type</th>
                                                <th className="px-4 py-2 text-right">Deducted Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-amber-50 bg-white">
                                            {preview.adjustments.map((adj, idx) => (
                                                <tr key={idx}>
                                                    <td className="px-4 py-2.5 font-medium text-slate-800">{adj.name}</td>
                                                    <td className="px-4 py-2.5 text-xs text-slate-500 capitalize">{adj.type}</td>
                                                    <td className="px-4 py-2.5 text-right font-mono font-semibold text-rose-600">
                                                        -<MoneyDisplay currency={preview.currency_code} value={adj.amount} />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Settlement Summary Breakdown Card */}
                        <div className="p-6 bg-slate-50/80 border-t border-slate-200">
                            <div className="flex flex-col md:flex-row justify-between gap-6">
                                <div className="text-xs text-slate-500 max-w-sm space-y-1">
                                    <div className="font-semibold text-slate-700">Statutory & Reconciliation Policy</div>
                                    <p>
                                        {preview.uses_configured_withholding
                                            ? 'Withholding comes from the supplier tax profile.'
                                            : `Manual withholding applies ${preview.wht_rate}% to agreed and reviewed charges.` }
                                        {' '}Confirmed deductions are limited by the remaining amount.
                                    </p>
                                </div>

                                <div className="w-full md:w-80 space-y-2 text-sm">
                                    <div className="flex justify-between text-slate-600">
                                        <span>Charges including tax</span>
                                        <span className="font-mono"><MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.gross_payable} /></span>
                                    </div>
                                    {isPositiveDecimal(preview.financial_breakdown.tax_amount ?? '0') && (
                                        <div className="flex justify-between text-slate-600">
                                            <span>Tax included above</span>
                                            <MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.tax_amount ?? '0'} />
                                        </div>
                                    )}
                                    {isPositiveDecimal(preview.financial_breakdown.wht_amount) && (
                                        <div className="flex justify-between text-rose-600">
                                            <span>{preview.uses_configured_withholding ? 'Withholding from tax profile' : `Withholding tax (${preview.wht_rate}%)`}</span>
                                            <span className="font-mono">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.wht_amount} /></span>
                                        </div>
                                    )}
                                    {isPositiveDecimal(preview.financial_breakdown.maintenance_deductions) && (
                                        <div className="flex justify-between text-rose-600">
                                            <span>Fleet Maintenance Recoveries:</span>
                                            <span className="font-mono">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.maintenance_deductions} /></span>
                                        </div>
                                    )}
                                    {isPositiveDecimal(preview.financial_breakdown.total_deductions) && (
                                        <div className="flex justify-between font-semibold text-slate-700 pt-1 border-t border-slate-200">
                                            <span>Total deductions</span>
                                            <span className="font-mono text-rose-600">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.total_deductions} /></span>
                                        </div>
                                    )}
                                    <div className="flex justify-between font-bold text-base text-purple-600 pt-2 border-t-2 border-purple-500">
                                        <span>Net Settlement Payable:</span>
                                        <span className="font-mono"><MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.net_payable} /></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {/* Footer Actions */}
                <div className="flex items-center justify-between border-t border-slate-200 pt-4">
                    <span className="text-xs text-slate-500">
                        The preview uses the selected agreement, period, and withholding rate.
                    </span>
                    <div className="flex gap-2">
                        {preview && onProceedToGenerateBill && !loading && (
                            <Button
                                variant="primary"
                                onClick={() => {
                                    onProceedToGenerateBill(preview.agreement.id, preview.period.from, preview.period.until, preview.wht_rate);
                                    onClose();
                                }}
                            >
                                Proceed to Generate Bill
                            </Button>
                        )}
                        <Button variant="secondary" onClick={onClose}>
                            Close
                        </Button>
                    </div>
                </div>
            </div>
        </Modal>
    );
}

export { RentalOwnerBillPreviewModal as OwnerBillPreviewModal };
