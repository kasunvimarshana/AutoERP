/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { exportDocument } from '@/shared/utils/reportExport';
import React, { useEffect, useRef, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { Modal } from '@/shared/components/Modal';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Tabs } from '@/shared/components/Tabs';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { AgreementKind, type Agreement } from './agreements';
import {
    createBillingCycle,
    getBillingCycle,
    attachCycleCharts,
    addCycleItem,
    removeCycleItem,
    previewCycleFinal,
    finalizeBillingCycle,
    getEligibleCycleCharts,
    getBillingCycleExportUrl,
    type BillingCycle,
    type BillingCycleItem,
    type BillingCyclePreview,
    type EligibleRunningChart,
} from './agreementApi';
import { RentalLineReview, rentalLineChanges } from './RentalLineReview';
import { RentalCycleDocumentPreview } from './RentalCycleDocumentPreview';
import type { RentalLineChoice } from './rentalBillingApi';

interface Props {
    open: boolean;
    onClose: () => void;
    kind: AgreementKind;
    agreement: Agreement;
    cycle?: BillingCycle | null;
    startWithCompleteInvoice?: boolean;
    onCycleUpdated?: (cycle: BillingCycle) => void;
}

type WizardTab = 'overview' | 'charts' | 'items' | 'finalize';

const calculatedCharges = {
    base_rent_amount: { label: 'Base rent', formula: 'Agreement rate prorated over covered calendar days.' },
    excess_km_amount: { label: 'Excess mileage', formula: 'Kilometres above the included allowance multiplied by the agreement rate.' },
    overtime_amount: { label: 'Driver overtime', formula: 'Minutes in each overtime tier multiplied by its hourly rate, divided by 60.' },
    night_out_amount: { label: 'Night-out allowance', formula: 'Recorded nights multiplied by the agreement rate per night.' },
    tolls_amount: { label: 'Tolls', formula: 'Approved toll expenses for the attached trips in the billing period and currency.' },
} as const;

export function BillingCycleWizardModal({
    open,
    onClose,
    kind,
    agreement,
    cycle: initialCycle,
    startWithCompleteInvoice = false,
    onCycleUpdated,
}: Props) {
    const [currentCycle, setCurrentCycle] = useState<BillingCycle | null>(initialCycle ?? null);
    const [activeTab, setActiveTab] = useState<WizardTab>('overview');
    const [loading, setLoading] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);

    // Create Cycle Form State
    const today = businessDateInputValue();
    const [periodFrom, setPeriodFrom] = useState(agreement.starts_on ?? today);
    const [periodUntil, setPeriodUntil] = useState(agreement.ends_on ?? today);
    const [billingMode, setBillingMode] = useState(startWithCompleteInvoice ? 'with_running_chart' : 'without_running_chart');
    const [finalizationMode, setFinalizationMode] = useState(startWithCompleteInvoice ? 'consolidated_revision' : 'supplementary_invoice');
    const [issueInitialInvoice, setIssueInitialInvoice] = useState(!startWithCompleteInvoice);
    const [useExistingBase, setUseExistingBase] = useState(false);
    const [exchangeRate, setExchangeRate] = useState('1');
    const [invoiceDate, setInvoiceDate] = useState(today);
    const [dueDate, setDueDate] = useState('');
    const [notes, setNotes] = useState('');

    // Attach Charts State
    const [candidateCharts, setCandidateCharts] = useState<EligibleRunningChart[]>([]);
    const [candidateLoading, setCandidateLoading] = useState(false);
    const [selectedChartIds, setSelectedChartIds] = useState<Set<number>>(
        () => new Set(initialCycle?.charts?.map(c => c.running_chart_id) ?? [])
    );

    // Add Item State
    const [itemType, setItemType] = useState<'addition' | 'deduction'>('addition');
    const [category, setCategory] = useState('driver_salary');
    const [description, setDescription] = useState('');
    const [quantity, setQuantity] = useState('1.000');
    const [unitRate, setUnitRate] = useState('');
    const [itemVehicleId, setItemVehicleId] = useState('');
    const [itemDriverId, setItemDriverId] = useState('');
    const [chargeTarget, setChargeTarget] = useState<keyof typeof calculatedCharges | ''>('');

    // Finalize / Preview State
    const [preview, setPreview] = useState<BillingCyclePreview | null>(null);
    const [lineChoices, setLineChoices] = useState<Record<string, RentalLineChoice>>({});
    const [reviewIsCurrent, setReviewIsCurrent] = useState(false);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [finalizeMode, setFinalizeMode] = useState<'supplementary' | 'consolidated'>(
        () => initialCycle?.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary'
    );
    const [finalInvoiceDate, setFinalInvoiceDate] = useState(today);
    const [finalDueDate, setFinalDueDate] = useState('');
    const provisionalInvoice = preview?.initial_invoice;
    const documentErrors = Object.values(preview?.document_preview_errors ?? {}).flat();
    const documentOptions = {
        finalization_mode: finalizeMode,
        invoice_date: finalInvoiceDate,
        due_date: finalDueDate || null,
    };

    const prevInitialCycleIdRef = useRef(initialCycle?.id);
    useEffect(() => {
        if (prevInitialCycleIdRef.current === initialCycle?.id) return;
        prevInitialCycleIdRef.current = initialCycle?.id;
        queueMicrotask(() => {
            setCurrentCycle(initialCycle ?? null);
            setPreview(null);
            setLineChoices({});
            setReviewIsCurrent(false);
            if (initialCycle) {
                setActiveTab('overview');
                setFinalizeMode(initialCycle.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary');
                if (initialCycle.charts) {
                    setSelectedChartIds(new Set(initialCycle.charts.map(c => c.running_chart_id)));
                }
            } else {
                setPeriodFrom(agreement.starts_on ?? today);
                setPeriodUntil(agreement.ends_on ?? today);
            }
        });
    }, [initialCycle, agreement, today]);

    const cur = agreement.currency.code;

    const availableVehicles = React.useMemo(() => {
        const map = new Map<number, string>();
        if (candidateCharts) {
            for (const c of candidateCharts) {
                if (c.vehicle_id) map.set(c.vehicle_id, c.vehicle_label || c.vehicle_number);
            }
        }
        if (currentCycle?.charts) {
            for (const c of currentCycle.charts) {
                if (c.vehicle_id) {
                    const label = c.vehicle?.registration_number || c.vehicle?.vehicle_number || `Vehicle #${c.vehicle_id}`;
                    map.set(c.vehicle_id, label);
                }
            }
        }
        if (preview?.vehicle_attributions) {
            for (const va of preview.vehicle_attributions) {
                map.set(va.vehicle_id, va.vehicle_label || va.vehicle_number);
            }
        }
        return Array.from(map.entries()).map(([id, label]) => ({ id, label }));
    }, [candidateCharts, currentCycle, preview]);

    const availableDrivers = React.useMemo(() => {
        const map = new Map<number, string>();
        if (preview?.driver_attributions) {
            for (const da of preview.driver_attributions) {
                if (da.driver_employee_id) {
                    map.set(da.driver_employee_id, `${da.driver_name}${da.driver_reference ? ` (${da.driver_reference})` : ''}`);
                }
            }
        }
        return Array.from(map.entries()).map(([id, label]) => ({ id, label }));
    }, [preview]);

    async function loadCandidates(cycleId: number, preselect = false) {
        setCandidateLoading(true);
        try {
            const list = await getEligibleCycleCharts(cycleId);
            setCandidateCharts(list);
            setSelectedChartIds(new Set(list.filter(c => !c.billing_blocker && (preselect || c.is_attached)).map(c => c.id)));
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setCandidateLoading(false);
        }
    }

    async function reloadCycle(cycleId: number) {
        setLoading(true);
        try {
            const updated = await getBillingCycle(cycleId);
            setCurrentCycle(updated);
            if (onCycleUpdated) {
                onCycleUpdated(updated);
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setLoading(false);
        }
    }

    async function handleCreateCycle(e: React.FormEvent) {
        e.preventDefault();
        setSubmitting(true);
        setError(null);
        setFeedback(null);

        try {
            const created = await createBillingCycle(kind, agreement.id, {
                period_from: periodFrom,
                period_until: periodUntil,
                billing_mode: billingMode,
                finalization_mode: finalizationMode,
                issue_initial_invoice: issueInitialInvoice && !useExistingBase,
                use_existing_base_invoice: useExistingBase || undefined,
                exchange_rate: useExistingBase ? undefined : exchangeRate,
                invoice_date: issueInitialInvoice && !useExistingBase ? invoiceDate : undefined,
                due_date: issueInitialInvoice && !useExistingBase && dueDate ? dueDate : null,
                notes: notes.trim() || undefined,
            });
            setCurrentCycle(created);
            setFinalizeMode(created.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary');
            setFeedback(`Billing Cycle ${created.cycle_number} created successfully.`);
            if (onCycleUpdated) {
                onCycleUpdated(created);
            }
            if (startWithCompleteInvoice && created.billing_mode === 'with_running_chart') {
                setActiveTab('charts');
                await loadCandidates(created.id, true);
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleAttachCharts(e?: React.FormEvent) {
        if (e) e.preventDefault();
        if (!currentCycle) return;

        const ids = Array.from(selectedChartIds);

        setPreview(null);
        setLineChoices({});
        setReviewIsCurrent(false);
        setSubmitting(true);
        setError(null);
        try {
            const updated = await attachCycleCharts(currentCycle.id, ids, currentCycle.row_version);
            setCurrentCycle(updated);
            setFeedback(ids.length === 0 ? 'Running charts removed from the cycle.' : 'Running chart selection saved.');
            if (onCycleUpdated) onCycleUpdated(updated);
            await loadCandidates(currentCycle.id);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleAddItem(e: React.FormEvent) {
        e.preventDefault();
        if (!currentCycle || !description.trim() || !unitRate) return;

        setSubmitting(true);
        setError(null);
        setPreview(null);
        try {
            await addCycleItem(currentCycle.id, chargeTarget ? {
                adjustment_target: chargeTarget,
                replacement_amount: unitRate,
                description: description.trim(),
            } : {
                item_type: itemType,
                category,
                description: description.trim(),
                quantity: quantity || '1.000',
                unit_rate: unitRate,
                vehicle_id: itemVehicleId ? Number(itemVehicleId) : undefined,
                driver_employee_id: itemDriverId ? Number(itemDriverId) : undefined,
            }, currentCycle.row_version);

            setDescription('');
            setChargeTarget('');
            setUnitRate('');
            setQuantity('1.000');
            setItemVehicleId('');
            setItemDriverId('');
            setFeedback('Item added successfully.');
            await reloadCycle(currentCycle.id);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleRemoveItem(item: BillingCycleItem) {
        if (!currentCycle) return;
        setSubmitting(true);
        setError(null);
        setPreview(null);
        try {
            await removeCycleItem(currentCycle.id, item.id, currentCycle.row_version);
            setFeedback('Item removed.');
            await reloadCycle(currentCycle.id);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function loadFinalPreview(choices: RentalLineChoice[] = []) {
        if (!currentCycle) return;
        setPreviewLoading(true);
        setError(null);
        try {
            const data = await previewCycleFinal(currentCycle.id, choices, documentOptions);
            setPreview(data);
            setReviewIsCurrent(true);
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) {
                setPreview(null);
                setLineChoices({});
                setReviewIsCurrent(false);
                await reloadCycle(currentCycle.id);
            }
            setError(failure);
        } finally {
            setPreviewLoading(false);
        }
    }

    async function handleFinalize(e: React.FormEvent) {
        e.preventDefault();
        if (!currentCycle || !preview || (reviewIsCurrent && documentErrors.length > 0)) return;
        const choices = rentalLineChanges(preview.review_lines ?? [], lineChoices);
        if (!reviewIsCurrent) {
            await loadFinalPreview(choices);
            return;
        }

        setSubmitting(true);
        setError(null);
        try {
            const updated = await finalizeBillingCycle(currentCycle.id, {
                ...documentOptions,
                preview_token: preview.preview_token,
                document_preview_token: preview.document_preview_token,
                ...(choices.length ? { line_choices: choices } : {}),
            }, currentCycle.row_version);

            setCurrentCycle(updated);
            setFeedback(`Cycle finalized successfully in ${finalizeMode === 'supplementary' ? 'Supplementary' : 'Consolidated Revision'} mode.`);
            if (onCycleUpdated) onCycleUpdated(updated);
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) {
                setPreview(null);
                setLineChoices({});
                setReviewIsCurrent(false);
                await reloadCycle(currentCycle.id);
            }
            setError(failure);
        } finally {
            setSubmitting(false);
        }
    }

    const title = currentCycle
        ? `Billing Cycle ${currentCycle.cycle_number} (${formatBusinessDate(currentCycle.period_from)} – ${formatBusinessDate(currentCycle.period_until)})`
        : `New Billing Cycle for ${agreement.reference}`;

    const isFinalized = currentCycle?.status === 'finalized';

    return (
        <Modal open={open} title={title} onClose={onClose} closeDisabled={submitting}>
            <div className="space-y-4">
                <ErrorAlert error={error} inline />
                {feedback && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900 flex items-center justify-between">
                        <span>{feedback}</span>
                        <Button variant="ghost" onClick={() => setFeedback(null)}>Dismiss</Button>
                    </div>
                )}

                {!currentCycle ? (
                    /* Initial Create Cycle Form */
                    <form onSubmit={handleCreateCycle} className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Input
                                label="Billing Period Start"
                                type="date"
                                value={periodFrom}
                                onChange={e => setPeriodFrom(e.target.value)}
                                required
                            />
                            <Input
                                label="Billing Period End"
                                type="date"
                                value={periodUntil}
                                onChange={e => setPeriodUntil(e.target.value)}
                                required
                            />
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Select
                                label="Billing Mode"
                                value={billingMode}
                                onChange={e => setBillingMode(e.target.value)}
                                options={[
                                    { value: 'without_running_chart', label: 'Agreement charges without running charts' },
                                    { value: 'with_running_chart', label: 'Agreement charges and finalized running charts' },
                                ]}
                                required
                            />
                            <Select
                                label="Finalization Mode Strategy"
                                value={finalizationMode}
                                onChange={e => setFinalizationMode(e.target.value)}
                                disabled={useExistingBase}
                                options={[
                                    { value: 'supplementary_invoice', label: 'Mode A: Supplementary Usage Invoice' },
                                    { value: 'consolidated_revision', label: 'Mode B: Consolidated Revision & Credit Note' },
                                ]}
                                required
                            />
                        </div>

                        <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 space-y-3">
                            {kind === AgreementKind.Customer && (
                                <label className="flex items-start gap-2 text-sm text-slate-900">
                                    <input
                                        type="checkbox"
                                        checked={useExistingBase}
                                        onChange={event => {
                                            setUseExistingBase(event.target.checked);
                                            if (event.target.checked) setFinalizationMode('supplementary_invoice');
                                        }}
                                        className="mt-1 rounded border-slate-300"
                                    />
                                    <span>
                                        <span className="font-semibold">Use an existing base rent invoice</span>
                                        <span className="block text-xs text-slate-600">Enter its exact coverage dates to keep the existing invoice and bill the difference separately.</span>
                                    </span>
                                </label>
                            )}
                            {!useExistingBase && <>
                            <label className="flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-900">
                                <input
                                    type="checkbox"
                                    checked={issueInitialInvoice}
                                    onChange={e => setIssueInitialInvoice(e.target.checked)}
                                    className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                />
                                Issue Initial Base Rent Invoice (Stage 1) Immediately
                            </label>
                            <p className="text-xs text-slate-600">
                                Create a draft for base rent now and review usage, charges, and allowances before you finalize the cycle.
                            </p>

                            {issueInitialInvoice && (
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 pt-2 border-t border-blue-100">
                                    <Input
                                        label="Invoice Date"
                                        type="date"
                                        value={invoiceDate}
                                        onChange={e => setInvoiceDate(e.target.value)}
                                        required
                                    />
                                    <Input
                                        label="Due Date (Optional)"
                                        type="date"
                                        value={dueDate}
                                        onChange={e => setDueDate(e.target.value)}
                                    />
                                </div>
                            )}
                            <Input
                                label="Exchange rate to base currency"
                                inputMode="decimal"
                                value={exchangeRate}
                                onChange={event => setExchangeRate(event.target.value)}
                                required
                            />
                            </>}
                        </div>

                        <Textarea
                            label="Cycle Notes / Instructions"
                            value={notes}
                            onChange={e => setNotes(e.target.value)}
                            placeholder="Optional operational notes..."
                        />

                        <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
                            <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary" loading={submitting}>
                                Initialize Billing Cycle
                            </Button>
                        </div>
                    </form>
                ) : (
                    /* Existing Cycle Management */
                    <div className="space-y-4">
                        {/* Sub-tabs */}
                        <Tabs<WizardTab>
                            variant="pills"
                            tabs={[
                                { id: 'overview', label: 'Overview' },
                                { id: 'charts', label: 'Charts' },
                                { id: 'items', label: 'Additions & Deductions' },
                                { id: 'finalize', label: 'Finalize' },
                            ]}
                            active={activeTab}
                            onChange={(tab) => {
                                setActiveTab(tab);
                                if (tab === 'charts') {
                                    loadCandidates(currentCycle.id);
                                }
                                if (tab === 'finalize' && !preview && !isFinalized) {
                                    setLineChoices({});
                                    setReviewIsCurrent(false);
                                    void loadFinalPreview();
                                }
                            }}
                        />

                        {loading && <LoadingState label="Refreshing cycle data..." />}

                        {/* Tab 1: Overview */}
                        {activeTab === 'overview' && !loading && (
                            <div className="space-y-4">
                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs text-slate-500 uppercase tracking-wider font-semibold">Status</span>
                                        <div className="mt-1"><StatusBadge status={currentCycle.status} /></div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs text-slate-500 uppercase tracking-wider font-semibold">Mode</span>
                                        <div className="mt-1 font-semibold text-slate-800 capitalize">{currentCycle.billing_mode}</div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs text-slate-500 uppercase tracking-wider font-semibold">Base Rent</span>
                                        <div className="mt-1 font-bold text-slate-900">
                                            <MoneyDisplay value={currentCycle.base_rent_amount} currency={cur} />
                                        </div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs text-slate-500 uppercase tracking-wider font-semibold">Document Total</span>
                                        <div className="mt-1 font-bold text-blue-700">
                                            <MoneyDisplay value={currentCycle.total_billed_amount} currency={cur} />
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-3">
                                    <div className="flex items-center justify-between">
                                        <h4 className="text-sm font-bold text-slate-900">Generated Financial Invoices</h4>
                                        <div className="flex gap-2">
                                            <Button
                                                variant="secondary"
                                                onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'pdf'), 'pdf')}
                                            >
                                                Statement (PDF)
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'print'), 'print')}
                                            >
                                                Print
                                            </Button>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="text-xs font-semibold text-slate-500 block">Stage 1 Initial Invoice</span>
                                            {currentCycle.initial_invoice ? (
                                                <div className="mt-1">
                                                    <span className="font-bold text-blue-800">{currentCycle.initial_invoice.invoice_number}</span>
                                                    <div className="text-xs text-slate-600 mt-0.5">
                                                        Total: <MoneyDisplay value={currentCycle.initial_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.initial_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400 italic">No initial invoice issued</span>
                                            )}
                                        </div>

                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="text-xs font-semibold text-slate-500 block">Stage 2 Supplementary Invoice</span>
                                            {currentCycle.supplementary_invoice ? (
                                                <div className="mt-1">
                                                    <span className="font-bold text-indigo-800">{currentCycle.supplementary_invoice.invoice_number}</span>
                                                    <div className="text-xs text-slate-600 mt-0.5">
                                                        Total: <MoneyDisplay value={currentCycle.supplementary_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.supplementary_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400 italic">None</span>
                                            )}
                                        </div>

                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="text-xs font-semibold text-slate-500 block">Stage 2 Final / Revision Invoice</span>
                                            {currentCycle.final_invoice ? (
                                                <div className="mt-1">
                                                    <span className="font-bold text-emerald-800">{currentCycle.final_invoice.invoice_number}</span>
                                                    <div className="text-xs text-slate-600 mt-0.5">
                                                        Total: <MoneyDisplay value={currentCycle.final_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.final_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400 italic">Pending finalization</span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Tab 2: Running Charts */}
                        {activeTab === 'charts' && !loading && (
                            <div className="space-y-4">
                                <div className="flex items-center justify-between">
                                    <h4 className="text-sm font-bold text-slate-900">
                                        Attach Telematics Running Charts
                                    </h4>
                                    {!isFinalized && candidateCharts.length > 0 && (
                                        <div className="flex gap-2">
                                            <Button
                                                variant="ghost"
                                                onClick={() => {
                                                    const allAvailable = candidateCharts
                                                        .filter(c => !c.billing_blocker)
                                                        .map(c => c.id);
                                                    setSelectedChartIds(new Set(allAvailable));
                                                }}
                                            >
                                                Select All Available
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                onClick={() => setSelectedChartIds(new Set())}
                                            >
                                                Deselect All
                                            </Button>
                                        </div>
                                    )}
                                </div>

                                {!isFinalized && candidateLoading && (
                                    <LoadingState label="Loading eligible running charts for period..." />
                                )}

                                {!isFinalized && !candidateLoading && candidateCharts.length > 0 && (
                                    <div className="space-y-3 rounded-xl border border-slate-200 bg-slate-50/50 p-4">
                                        <span className="text-xs font-bold text-slate-700 block">
                                            Select Candidate Trips to Pool into Cycle ({selectedChartIds.size} selected)
                                        </span>

                                        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white max-h-64 overflow-y-auto">
                                            <table className="w-full text-left text-xs">
                                                <thead className="sticky top-0 bg-slate-100 border-b border-slate-200 font-semibold text-slate-600">
                                                    <tr>
                                                        <th className="px-3 py-2 w-8"></th>
                                                        <th className="px-3 py-2">Chart #</th>
                                                        <th className="px-3 py-2">Dates</th>
                                                        <th className="px-3 py-2">Vehicle</th>
                                                        <th className="px-3 py-2">Driver</th>
                                                        <th className="px-3 py-2 text-right">KM</th>
                                                        <th className="px-3 py-2 text-right">OT (min)</th>
                                                        <th className="px-3 py-2">Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-slate-100">
                                                    {candidateCharts.map(c => {
                                                        const isChecked = selectedChartIds.has(c.id);
                                                        return (
                                                            <tr key={c.id} className={c.billing_blocker ? 'bg-slate-50' : ''}>
                                                                <td className="px-3 py-2 text-center">
                                                                    <input
                                                                        type="checkbox"
                                                                        aria-label={`Select chart ${c.reference}`}
                                                                        checked={isChecked}
                                                                        disabled={!!c.billing_blocker}
                                                                        onChange={e => {
                                                                            const next = new Set(selectedChartIds);
                                                                            if (e.target.checked) next.add(c.id);
                                                                            else next.delete(c.id);
                                                                            setSelectedChartIds(next);
                                                                        }}
                                                                        className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                                                    />
                                                                </td>
                                                                <td className="px-3 py-2 font-bold text-slate-900">{c.reference}</td>
                                                                <td className="px-3 py-2 text-slate-600">{formatBusinessDate(c.starts_at)}</td>
                                                                <td className="px-3 py-2">
                                                                    <span className="font-medium text-slate-800">{c.vehicle_label}</span>
                                                                    {c.is_replacement && (
                                                                        <span className="ml-1 px-1 py-0.2 rounded bg-amber-100 text-amber-800 text-[9px] font-bold">
                                                                            Replacement
                                                                        </span>
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2 text-slate-700">{c.driver_name}</td>
                                                                <td className="px-3 py-2 text-right font-medium">{c.commercial_km}</td>
                                                                <td className="px-3 py-2 text-right">{c.normal_ot_minutes + c.double_ot_minutes + (c.triple_ot_minutes ?? 0)}</td>
                                                                <td className="px-3 py-2">
                                                                    {c.billing_blocker ? (
                                                                        <span className="text-[10px] text-slate-600">{c.billing_blocker}</span>
                                                                    ) : c.is_attached ? (
                                                                        <span className="text-[10px] px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold">Attached</span>
                                                                    ) : (
                                                                        <span className="text-[10px] px-1.5 py-0.5 rounded bg-blue-100 text-blue-800 font-semibold">Available</span>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </div>

                                        <div className="flex justify-end items-center pt-2">
                                            <Button
                                                type="button"
                                                variant="primary"
                                                onClick={() => handleAttachCharts()}
                                                loading={submitting}
                                            >
                                                Save Chart Selection ({selectedChartIds.size})
                                            </Button>
                                        </div>
                                    </div>
                                )}

                                <div className="space-y-2">
                                    <h5 className="text-xs font-bold text-slate-700 uppercase tracking-wider">
                                        Currently Attached Charts ({currentCycle.charts?.length ?? 0})
                                    </h5>
                                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                    <th className="px-3 py-2">Chart #</th>
                                                    <th className="px-3 py-2">Vehicle</th>
                                                    <th className="px-3 py-2">Driver</th>
                                                    <th className="px-3 py-2">Commercial KM</th>
                                                    <th className="px-3 py-2">Normal OT (min)</th>
                                                    <th className="px-3 py-2">Double OT (min)</th>
                                                    <th className="px-3 py-2">Triple OT (min)</th>
                                                    <th className="px-3 py-2">Night Outs</th>
                                                    <th className="px-3 py-2">Tolls</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {currentCycle.charts && currentCycle.charts.length > 0 ? (
                                                    currentCycle.charts.map(chart => (
                                                        <tr key={chart.id}>
                                                            <td className="px-3 py-2 font-medium text-slate-900">{chart.running_chart?.reference ?? 'Chart unavailable'}</td>
                                                            <td className="px-3 py-2">
                                                                {chart.vehicle?.registration_number ?? chart.vehicle?.vehicle_number ?? 'Vehicle unavailable'}
                                                                {chart.is_replacement && (
                                                                    <span className="ml-1 px-1 py-0.2 rounded bg-amber-100 text-amber-800 text-[9px] font-bold">
                                                                        [R]
                                                                    </span>
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-slate-700">{chart.running_chart?.driver_name_snapshot ?? '—'}</td>
                                                            <td className="px-3 py-2 font-medium">{chart.commercial_km} km</td>
                                                            <td className="px-3 py-2">{chart.normal_ot_minutes} m</td>
                                                            <td className="px-3 py-2">{chart.double_ot_minutes} m</td>
                                                            <td className="px-3 py-2">{chart.triple_ot_minutes ?? 0} m</td>
                                                            <td className="px-3 py-2">{chart.night_outs}</td>
                                                            <td className="px-3 py-2"><MoneyDisplay value={chart.tolls_amount} currency={cur} /></td>
                                                        </tr>
                                                    ))
                                                ) : (
                                                    <tr>
                                                        <td colSpan={9} className="px-3 py-4 text-center text-slate-400">
                                                            No running charts attached to this cycle yet.
                                                        </td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Tab 3: Additions & Deductions */}
                        {activeTab === 'items' && !loading && (
                            <div className="space-y-4">
                                {!isFinalized && (
                                    <form onSubmit={handleAddItem} className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3">
                                        <h4 className="text-sm font-bold text-slate-900">Add Line Item Adjustment</h4>
                                        <Select
                                            label="Charge to adjust"
                                            value={chargeTarget}
                                            onChange={event => {
                                                const target = event.target.value as typeof chargeTarget;
                                                setChargeTarget(target);
                                                setUnitRate(target ? currentCycle[target] : '');
                                            }}
                                            options={[
                                                { value: '', label: 'New addition or deduction' },
                                                ...Object.entries(calculatedCharges).map(([value, charge]) => ({ value, label: charge.label })),
                                            ]}
                                        />
                                        {chargeTarget ? (
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                <Input
                                                    label={'Replacement amount (' + cur + ')'}
                                                    type="number"
                                                    min="0"
                                                    step="0.000001"
                                                    value={unitRate}
                                                    onChange={event => setUnitRate(event.target.value)}
                                                    hint={calculatedCharges[chargeTarget].formula + ' Calculated amount ' + currentCycle[chargeTarget]}
                                                    required
                                                />
                                                <Input
                                                    label="Reason for the adjustment"
                                                    value={description}
                                                    onChange={event => setDescription(event.target.value)}
                                                    maxLength={180}
                                                    required
                                                />
                                            </div>
                                        ) : (
                                            <>
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                            <Select
                                                label="Item Type"
                                                value={itemType}
                                                onChange={e => setItemType(e.target.value as 'addition' | 'deduction')}
                                                options={[
                                                    { value: 'addition', label: '+ Addition (Charge to Customer / Allowance to Owner)' },
                                                    { value: 'deduction', label: '- Deduction (Rebate to Customer / Deduction from Owner)' },
                                                ]}
                                                required
                                            />
                                            <Select
                                                label="Category"
                                                value={category}
                                                onChange={e => setCategory(e.target.value)}
                                                options={[
                                                    { value: 'driver_salary', label: 'Driver Salary' },
                                                    { value: 'driver_allowance', label: 'Driver Allowance' },
                                                    { value: 'overtime', label: 'Overtime' },
                                                    { value: 'excess_km', label: 'Excess Kilometres' },
                                                    { value: 'fuel_charge', label: 'Fuel Expense / Surcharge' },
                                                    { value: 'toll_charge', label: 'Highway Toll Reimbursement' },
                                                    { value: 'night_out', label: 'Night-Out Allowance' },
                                                    { value: 'downtime_rebate', label: 'Vehicle Breakdown Rebate / Downtime' },
                                                    { value: 'damage_recharge', label: 'Damage Recharge' },
                                                    { value: 'goodwill_discount', label: 'Goodwill Discount' },
                                                    { value: 'other', label: 'Other Operational Item' },
                                                ]}
                                                required
                                            />
                                            <Input
                                                label="Description"
                                                placeholder="e.g. Breakdown rebate for 2 days"
                                                value={description}
                                                onChange={e => setDescription(e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <Input
                                                label="Quantity"
                                                type="number"
                                                step="0.000001"
                                                min="0.000001"
                                                value={quantity}
                                                onChange={e => setQuantity(e.target.value)}
                                                required
                                            />
                                            <Input
                                                label={`Unit Rate (${cur})`}
                                                type="number"
                                                min="0"
                                                step="0.000001"
                                                value={unitRate}
                                                onChange={e => setUnitRate(e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <Select
                                                label="Attributed Vehicle (Optional)"
                                                value={itemVehicleId}
                                                onChange={e => setItemVehicleId(e.target.value)}
                                                options={[
                                                    { value: '', label: 'General / No specific vehicle' },
                                                    ...availableVehicles.map(v => ({ value: String(v.id), label: v.label })),
                                                ]}
                                            />
                                            <Select
                                                label="Attributed Driver (Optional)"
                                                value={itemDriverId}
                                                onChange={e => setItemDriverId(e.target.value)}
                                                options={[
                                                    { value: '', label: 'General / No specific driver' },
                                                    ...availableDrivers.map(d => ({ value: String(d.id), label: d.label })),
                                                ]}
                                            />
                                        </div>
                                            </>
                                        )}
                                        <div className="flex justify-end pt-2">
                                            <Button type="submit" variant="primary" loading={submitting} disabled={!description.trim() || !unitRate}>
                                                {chargeTarget ? 'Save amount adjustment' : 'Add Item'}
                                            </Button>
                                        </div>
                                    </form>
                                )}

                                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                    <table className="w-full text-left text-xs">
                                        <thead>
                                            <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                <th className="px-3 py-2">Type</th>
                                                <th className="px-3 py-2">Category</th>
                                                <th className="px-3 py-2">Description</th>
                                                <th className="px-3 py-2">Attribution</th>
                                                <th className="px-3 py-2 text-right">Qty</th>
                                                <th className="px-3 py-2 text-right">Unit Rate</th>
                                                <th className="px-3 py-2 text-right">Total Amount</th>
                                                {!isFinalized && <th className="px-3 py-2 text-right">Action</th>}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {currentCycle.items && currentCycle.items.length > 0 ? (
                                                currentCycle.items.map(item => (
                                                    <tr key={item.id}>
                                                        <td className="px-3 py-2">
                                                            <span className={`inline-flex px-2 py-0.5 rounded text-[11px] font-semibold ${
                                                                item.item_type === 'addition'
                                                                    ? 'bg-emerald-100 text-emerald-800'
                                                                    : 'bg-rose-100 text-rose-800'
                                                              }`}>
                                                                {item.item_type === 'addition' ? '+ Addition' : '- Deduction'}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 capitalize">{item.category.replace('_', ' ')}</td>
                                                        <td className="px-3 py-2 font-medium text-slate-800">{item.description}</td>
                                                        <td className="px-3 py-2 text-slate-600">
                                                            {item.vehicle?.registration_number || item.vehicle_number ? (
                                                                <span className="inline-block px-1.5 py-0.5 rounded bg-blue-50 text-blue-800 text-[10px] font-semibold mr-1">
                                                                    {item.vehicle?.registration_number || item.vehicle_number}
                                                                </span>
                                                            ) : null}
                                                            {item.driver?.display_name || item.driver_name ? (
                                                                <span className="inline-block px-1.5 py-0.5 rounded bg-purple-50 text-purple-800 text-[10px] font-semibold">
                                                                    {item.driver?.display_name || item.driver_name}
                                                                </span>
                                                            ) : null}
                                                            {!item.vehicle_id && !item.driver_employee_id && !item.vehicle_number && !item.driver_name && (
                                                                <span className="text-slate-400">General</span>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-right">{item.quantity}</td>
                                                        <td className="px-3 py-2 text-right"><MoneyDisplay value={item.unit_rate} currency={cur} /></td>
                                                        <td className="px-3 py-2 text-right font-bold text-slate-900">
                                                            <MoneyDisplay value={item.amount} currency={cur} />
                                                        </td>
                                                        {!isFinalized && (
                                                            <td className="px-3 py-2 text-right">
                                                                {item.description.startsWith('Adjustment [ADJ-') ? (
                                                                    <span className="text-slate-500">Managed in review</span>
                                                                ) : (
                                                                    <Button variant="ghost" onClick={() => handleRemoveItem(item)} disabled={submitting}>
                                                                        Delete
                                                                    </Button>
                                                                )}
                                                            </td>
                                                        )}
                                                    </tr>
                                                ))
                                            ) : (
                                                <tr>
                                                    <td colSpan={isFinalized ? 7 : 8} className="px-3 py-4 text-center text-slate-400">
                                                        No addition or deduction line items added to this cycle.
                                                    </td>
                                                </tr>
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Tab 4: Finalize & Issue */}
                        {activeTab === 'finalize' && !loading && (
                            <div className="space-y-4">
                                {isFinalized ? (
                                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900 space-y-3">
                                        <div className="flex items-center justify-between">
                                            <div>
                                                <h4 className="font-bold text-sm">Billing Cycle Finalized</h4>
                                                <p className="text-xs mt-1">
                                                    This cycle has been finalized. Final Invoice: {currentCycle.final_invoice?.invoice_number ?? currentCycle.supplementary_invoice?.invoice_number}.
                                                </p>
                                            </div>
                                            <div className="flex gap-2">
                                                <Button
                                                    variant="secondary"
                                                    onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'pdf'), 'pdf')}
                                                >
                                                    Statement (PDF)
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'print'), 'print')}
                                                >
                                                    Print
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                ) : (
                                    <>
                                        {previewLoading && <LoadingState label="Calculating final invoice amounts..." />}
                                        {!preview && !previewLoading && (
                                            <Button type="button" variant="secondary" onClick={() => void loadFinalPreview()}>Review billing lines</Button>
                                        )}
                                        {preview && (
                                            <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-4">
                                                <div className="flex items-center justify-between border-b border-slate-200 pb-2">
                                                    <h4 className="text-sm font-bold text-slate-900">Final Financial Breakdown Preview</h4>
                                                </div>

                                                <div className="pt-3 border-t border-slate-200 grid grid-cols-1 sm:grid-cols-3 gap-3">
                                                    <div>
                                                        <span className="text-xs text-slate-500 font-semibold">{reviewIsCurrent ? 'Reviewed charges less allowances at stated rates' : 'Subtotal from last review'}</span>
                                                        <div className="text-lg font-bold text-slate-900"><MoneyDisplay value={preview.net_subtotal} currency={cur} /></div>
                                                    </div>
                                                    {preview.initial_invoice && (
                                                        <>
                                                            <div>
                                                                <span className="text-xs text-slate-500 font-semibold">Stage 1 Invoiced</span>
                                                                <div className="text-lg font-semibold text-slate-600">
                                                                    <MoneyDisplay value={preview.initial_invoice.grand_total} currency={cur} />
                                                                </div>
                                                                {isPositiveDecimal(preview.initial_invoice.paid_total) && (
                                                                    <div className="text-xs text-slate-600">Payments applied <MoneyDisplay value={preview.initial_invoice.paid_total} currency={cur} /></div>
                                                                )}
                                                                {isPositiveDecimal(preview.initial_invoice.credit_total ?? '0') && (
                                                                    <div className="text-xs text-slate-600">Credits applied <MoneyDisplay value={preview.initial_invoice.credit_total} currency={cur} /></div>
                                                                )}
                                                                <div className="text-xs text-slate-600">Provisional balance <MoneyDisplay value={preview.initial_invoice.balance_due} currency={cur} /></div>
                                                            </div>
                                                            <div>
                                                                <span className="text-xs text-slate-500 font-semibold">Delta to Settle</span>
                                                                <div className="text-lg font-bold text-blue-700"><MoneyDisplay value={preview.gross_delta_amount} currency={cur} /></div>
                                                                <span className="block text-[11px] text-blue-600">Reviewed subtotal less previously billed base rent at stated rates</span>
                                                            </div>
                                                        </>
                                                    )}
                                                </div>

                                            </div>
                                        )}

                                        <form onSubmit={handleFinalize} className="space-y-4">
                                            {!!preview?.unattached_chart_count && (
                                                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
                                                    {preview.unattached_chart_count} finalized customer {preview.unattached_chart_count === 1 ? 'chart is' : 'charts are'} outside this calculation. Review the Charts tab before issuing the invoice.
                                                </div>
                                            )}
                                            {preview && (
                                                <RentalLineReview
                                                    lines={preview.review_lines ?? []}
                                                    choices={lineChoices}
                                                    onChange={choices => { setLineChoices(choices); setReviewIsCurrent(false); }}
                                                    currency={cur}
                                                    disabled={submitting || previewLoading}
                                                />
                                            )}
                                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                                <Select
                                                    label="Finalization Strategy"
                                                    disabled={submitting || previewLoading || !!currentCycle.customer_base_charge_id}
                                                    value={finalizeMode}
                                                    onChange={e => { setFinalizeMode(e.target.value as 'supplementary' | 'consolidated'); setReviewIsCurrent(false); }}
                                                    options={[
                                                        { value: 'supplementary', label: 'Mode A: Supplementary Usage Invoice' },
                                                        { value: 'consolidated', label: 'Mode B: Consolidated Revision & Void Stage 1' },
                                                    ]}
                                                    required
                                                />
                                                <Input
                                                    label="Invoice Date"
                                                    type="date"
                                                    disabled={submitting || previewLoading}
                                                    value={finalInvoiceDate}
                                                    onChange={e => { setFinalInvoiceDate(e.target.value); setReviewIsCurrent(false); }}
                                                    min={kind === AgreementKind.Customer || finalizeMode === 'consolidated' ? provisionalInvoice?.invoice_date : undefined}
                                                    required
                                                />
                                                <Input
                                                    label="Due Date"
                                                    type="date"
                                                    disabled={submitting || previewLoading}
                                                    value={finalDueDate}
                                                    onChange={e => { setFinalDueDate(e.target.value); setReviewIsCurrent(false); }}
                                                    min={finalInvoiceDate}
                                                />
                                            </div>

                                            <p className="text-xs text-slate-600">
                                                {finalizeMode === 'supplementary'
                                                    ? 'Issue a supplementary invoice or credit for the reviewed difference.'
                                                    : 'Issue one invoice for all reviewed charges and allowances. A draft provisional invoice is voided. A posted provisional invoice is credited and its applied payments are transferred.'}
                                            </p>
                                            {reviewIsCurrent && documentErrors.length > 0 && (
                                                <ul className="list-disc space-y-1 pl-5 text-sm text-amber-800" role="status">
                                                    {documentErrors.map(message => <li key={message}>{message}</li>)}
                                                </ul>
                                            )}
                                            {reviewIsCurrent && preview?.document_preview && (
                                                <RentalCycleDocumentPreview document={preview.document_preview} agreement={agreement} kind={kind} />
                                            )}
                                            {reviewIsCurrent && preview?.document_preview === null && (
                                                <p className="text-sm text-slate-600" role="status">This review has no new charges or allowances to document.</p>
                                            )}

                                            <div className="flex justify-end gap-2 pt-2 border-t border-slate-200">
                                                {reviewIsCurrent && documentErrors.length > 0 && (
                                                    <Button type="button" variant="secondary" disabled={previewLoading} onClick={() => void loadFinalPreview(rentalLineChanges(preview?.review_lines ?? [], lineChoices))}>
                                                        Refresh review
                                                    </Button>
                                                )}
                                                <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                                    Cancel
                                                </Button>
                                                <Button type="submit" variant="primary" loading={submitting || previewLoading} disabled={!preview || submitting || previewLoading || (reviewIsCurrent && documentErrors.length > 0)}>
                                                    {reviewIsCurrent ? (preview?.document_preview === null ? 'Finalize Cycle' : 'Finalize Cycle & Issue Document') : 'Review selected items'}
                                                </Button>
                                            </div>
                                        </form>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </div>
        </Modal>
    );
}
