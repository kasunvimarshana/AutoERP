/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Textarea } from '@/shared/components/Textarea';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { toApiError, ApiError } from '@/shared/api/apiError';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { compareDecimalStrings } from '@/shared/utils/decimal';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { lookupApi } from '@/shared/api/lookupApi';
import { requestLookup } from '@/shared/api/lookupRequest';
import { endpoints } from '@/shared/api/endpoints';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import {
    createFinanceAgreement, previewFinanceSchedule,
    type FinanceSchedulePreview, type LenderInstallment, type StoreFinanceAgreementPayload,
} from './vehicleFinanceApi';

const currencies = (params: LookupLoadParams) => requestLookup<NamedResource>(endpoints.currencies, params);
const vehicles = (params: LookupLoadParams) => requestLookup<Record<string, unknown>>(`${endpoints.vehicles}/lookup/active`, params)
    .then(result => ({ ...result, data: result.data.map(row => ({ id: Number(row.id), name: String(row.registration_number ?? row.vehicle_number), code: String(row.vehicle_number) })) }));

const MAX_INSTALLMENTS = 600;
const LENDER_AMOUNT_FIELDS = [
    ['principal_due', 'Principal'], ['interest_due', 'Interest'], ['fee_due', 'Fee'], ['tax_due', 'Tax'],
] as const;

function computeMaturity(start: string, count: number, frequency: string): string {
    if (!start || !Number.isInteger(count) || count < 1 || count > MAX_INSTALLMENTS) return '';
    const [datePart, time = '00:00'] = start.split('T');
    const [year, month, day] = datePart.split('-').map(Number);
    let date: Date;
    if (frequency === 'weekly') {
        date = new Date(Date.UTC(year, month - 1, day + count * 7));
    } else {
        const monthsPerInstallment = frequency === 'quarterly' ? 3 : frequency === 'yearly' ? 12 : 1;
        const targetMonth = month - 1 + count * monthsPerInstallment;
        const lastDay = new Date(Date.UTC(year, targetMonth + 1, 0)).getUTCDate();
        date = new Date(Date.UTC(year, targetMonth, Math.min(day, lastDay)));
    }
    const pad = (value: number) => String(value).padStart(2, '0');
    return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}T${time}`;
}

export function VehicleFinanceEditor({
    onSaved,
    onCancel,
}: {
    onSaved: () => void;
    onCancel: () => void;
}) {
    const today = businessDateInputValue();
    const initialStart = `${today}T00:00`;
    const [agreementNumber, setAgreementNumber] = useState('');
    const [supplier, setSupplier] = useState<NamedResource | null>(null);
    const [vehicle, setVehicle] = useState<NamedResource | null>(null);
    const [agreementDate, setAgreementDate] = useState(today);
    const [startsAt, setStartsAt] = useState(initialStart);
    const [manualMaturity, setManualMaturity] = useState<string | null>(null);
    const [currency, setCurrency] = useState<NamedResource | null>(null);
    const [principalAmount, setPrincipalAmount] = useState('');
    const [depositAmount, setDepositAmount] = useState('0.00');
    const [annualRate, setAnnualRate] = useState('');
    const [frequency, setFrequency] = useState('monthly');
    const [count, setCount] = useState('12');
    const [interestMethod, setInterestMethod] = useState('flat');
    const [residual, setResidual] = useState('0.00');
    const [useLenderSchedule, setUseLenderSchedule] = useState(false);
    const [lenderSchedule, setLenderSchedule] = useState<LenderInstallment[]>([]);
    const [termDays, setTermDays] = useState('30');
    const [remarks, setRemarks] = useState('');

    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    const [previewing, setPreviewing] = useState(false);
    const [review, setReview] = useState<{ inputs: string; result: FinanceSchedulePreview } | null>(null);
    const maturesAt = manualMaturity ?? computeMaturity(startsAt, Number(count), frequency);
    const lenderMode = useLenderSchedule || interestMethod === 'reducing' || compareDecimalStrings(residual, '0') > 0;
    const payload: StoreFinanceAgreementPayload | null = supplier && vehicle && currency ? {
        agreement_number: agreementNumber.trim() || undefined,
        supplier_id: supplier.id,
        vehicle_id: vehicle.id,
        agreement_date: agreementDate,
        starts_at: startsAt,
        matures_at: maturesAt,
        currency_id: currency.id,
        principal_amount: principalAmount.trim(),
        initial_deposit_amount: depositAmount.trim() || '0.00',
        residual_value: residual.trim() || '0.00',
        interest_method: interestMethod,
        annual_interest_rate: annualRate.trim(),
        installment_frequency: frequency,
        installment_count: Number(count),
        payment_term_days: termDays.trim() ? Number(termDays) : 0,
        remarks: remarks.trim() || null,
        schedule: lenderMode ? lenderSchedule : undefined,
    } : null;
    const inputs = JSON.stringify(payload);
    const preview = review?.inputs === inputs ? review.result : null;
    const canReview = Boolean(payload && startsAt && maturesAt && principalAmount.trim() && annualRate.trim());

    function updateRow(index: number, changes: Partial<LenderInstallment>) {
        setLenderSchedule(rows => rows.map((row, position) => index === position ? { ...row, ...changes } : row));
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!payload || saving || previewing) return;

        const submitter = (event.nativeEvent as SubmitEvent).submitter;
        const previewOnly = submitter?.getAttribute('value') === 'preview';
        if (maturesAt.slice(0, 10) <= startsAt.slice(0, 10)) {
            setError(new ApiError('Maturity must fall on a later date than the start.', 422, 'VALIDATION_FAILED', 'validation', {
                matures_at: ['Maturity must fall on a later date than the start.'],
            }));
            return;
        }
        if (compareDecimalStrings(depositAmount, principalAmount) > 0) {
            setError(new ApiError('Initial finance deposit cannot exceed the principal amount.', 422, 'VALIDATION_FAILED', 'validation', {
                initial_deposit_amount: ['Initial finance deposit cannot exceed the principal amount.'],
            }));
            return;
        }
        if (lenderMode && lenderSchedule.length !== Number(count)) {
            setError(new ApiError('Enter one lender schedule row per installment.', 422, 'VALIDATION_FAILED', 'validation', {
                schedule: ['Enter one lender schedule row per installment.'],
            }));
            return;
        }

        if (previewOnly) {
            setPreviewing(true);
            setError(null);
            try {
                setReview({ inputs, result: await previewFinanceSchedule(payload) });
            } catch (failure) {
                setError(toApiError(failure));
            } finally {
                setPreviewing(false);
            }
            return;
        }

        setSaving(true);
        setError(null);

        try {
            await createFinanceAgreement(payload);
            onSaved();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    return (
        <form onSubmit={submit} className="mt-4 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 className="text-lg font-semibold text-slate-900">New Vehicle Finance Agreement</h3>
            <ErrorAlert error={error} inline />

            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Input
                    label="Agreement Number (Optional)"
                    value={agreementNumber}
                    onChange={e => setAgreementNumber(e.target.value)}
                    placeholder="Generated on save if blank"
                    error={error?.fields.agreement_number?.[0]}
                />
                <LookupSelect
                    label="Financing Company / Supplier"
                    value={supplier}
                    onChange={setSupplier}
                    search={lookupApi.suppliers}
                    required
                    error={error?.fields.supplier_id?.[0]}
                    loadOnOpen
                    minSearchLength={0}
                />
                <LookupSelect
                    label="Financed Vehicle"
                    value={vehicle}
                    onChange={setVehicle}
                    search={vehicles}
                    required
                    error={error?.fields.vehicle_id?.[0]}
                    loadOnOpen
                    minSearchLength={0}
                />
            </div>

            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Input
                    label="Agreement Date"
                    type="date"
                    value={agreementDate}
                    onChange={e => setAgreementDate(e.target.value)}
                    required
                    error={error?.fields.agreement_date?.[0]}
                />
                <Input
                    label="Finance Start Date"
                    type="datetime-local"
                    value={startsAt}
                    onChange={e => setStartsAt(e.target.value)}
                    required
                    error={error?.fields.starts_at?.[0]}
                />
                <Input
                    label="Maturity Date"
                    type="datetime-local"
                    value={maturesAt}
                    onChange={e => setManualMaturity(e.target.value)}
                    required
                    error={error?.fields.matures_at?.[0]}
                />
            </div>

            <p className="text-sm text-slate-600">
                {manualMaturity === null ? 'Maturity follows the start date, frequency and installment count. You can enter a different contract date.' : 'Maturity uses the date you entered.'}
                {manualMaturity !== null && <button type="button" className="ml-2 font-medium text-blue-700 underline" onClick={() => setManualMaturity(null)}>Use suggested maturity</button>}
            </p>

            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <LookupSelect
                    label="Currency"
                    value={currency}
                    onChange={setCurrency}
                    search={currencies}
                    required
                    error={error?.fields.currency_id?.[0]}
                    loadOnOpen
                    minSearchLength={0}
                />
                <Input
                    label="Principal Financed Amount"
                    value={principalAmount}
                    onChange={e => setPrincipalAmount(e.target.value)}
                    placeholder="0.00"
                    required
                    inputMode="decimal"
                    error={error?.fields.principal_amount?.[0]}
                />
                <Input
                    label={interestMethod === 'flat' ? 'Annual Flat Interest Rate (%)' : 'Annual Interest Rate (%)'}
                    value={annualRate}
                    onChange={e => setAnnualRate(e.target.value)}
                    placeholder="e.g. 12.00"
                    required
                    inputMode="decimal"
                    error={error?.fields.annual_interest_rate?.[0]}
                />
            </div>

            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Select
                    label="Installment Frequency"
                    value={frequency}
                    onChange={e => setFrequency(e.target.value)}
                    options={[
                        { value: 'monthly', label: 'Monthly' },
                        { value: 'quarterly', label: 'Quarterly' },
                        { value: 'weekly', label: 'Weekly' },
                        { value: 'yearly', label: 'Yearly' },
                    ]}
                />
                <Input
                    label="Installment Count"
                    type="number"
                    value={count}
                    onChange={e => setCount(e.target.value)}
                    required
                    min={1}
                    max={MAX_INSTALLMENTS}
                    error={error?.fields.installment_count?.[0]}
                />
            </div>

            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Select label="Interest Method" value={interestMethod} onChange={event => setInterestMethod(event.target.value)}
                    options={[{ value: 'flat', label: 'Flat' }, { value: 'reducing', label: 'Reducing balance' }]} />
                <Input label="Residual Value" value={residual} onChange={event => setResidual(event.target.value)}
                    inputMode="decimal" error={error?.fields.residual_value?.[0]} />
                <label className="self-center text-sm text-slate-700">
                    <input type="checkbox" className="mr-2" checked={lenderMode}
                        disabled={interestMethod === 'reducing' || compareDecimalStrings(residual, '0') > 0}
                        onChange={event => setUseLenderSchedule(event.target.checked)} />
                    Enter a lender schedule
                </label>
            </div>
            {lenderMode ? (
                <section className="space-y-3" aria-label="Lender schedule">
                    <p className="text-sm text-slate-600">Enter one row per installment in due-date order. Use the principal, interest, fee and tax shown on the lender schedule. Include the residual in a row if the lender schedules it as a payment.</p>
                    {lenderSchedule.map((row, index) => (
                        <fieldset key={index} className="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3 lg:grid-cols-6">
                            <legend className="px-1 text-sm font-medium">Installment {index + 1}</legend>
                            <Input label={`Due Date ${index + 1}`} type="date" value={row.due_date}
                                onChange={event => updateRow(index, { due_date: event.target.value })}
                                error={error?.fields[`schedule.${index}.due_date`]?.[0]} required />
                            {LENDER_AMOUNT_FIELDS.map(([field, label]) => (
                                <Input key={field} label={`${label} ${index + 1}`} inputMode="decimal" value={row[field]}
                                    onChange={event => updateRow(index, { [field]: event.target.value })}
                                    error={error?.fields[`schedule.${index}.${field}`]?.[0]} />
                            ))}
                            <Button type="button" variant="ghost" onClick={() => setLenderSchedule(rows => rows.filter((_, position) => position !== index))}>Remove row</Button>
                        </fieldset>
                    ))}
                    <Button type="button" variant="secondary" disabled={lenderSchedule.length >= Number(count) || lenderSchedule.length >= MAX_INSTALLMENTS}
                        onClick={() => setLenderSchedule(rows => [...rows, { due_date: '', principal_due: '0.00', interest_due: '0.00', fee_due: '0.00', tax_due: '0.00' }])}>
                        Add Installment ({lenderSchedule.length} of {count || '0'})
                    </Button>
                    {error?.fields.schedule?.[0] && <p className="text-sm text-rose-700">{error.fields.schedule[0]}</p>}
                </section>
            ) : (
                <p className="text-sm text-slate-600">The schedule starts one interval after the finance start date. Financed principal equals principal minus deposit. Flat interest equals financed principal × (annual rate ÷ 100) × (elapsed calendar days ÷ 365). The last installment carries the remainder after the split.</p>
            )}

            <details open={Boolean((depositAmount && depositAmount !== '0.00') || (remarks && remarks.trim()))} className="rounded-lg border border-slate-200 bg-slate-50/50 p-4">
                <summary className="cursor-pointer text-sm font-medium text-slate-700">
                    Additional lease terms & conditions (optional)
                </summary>
                <div className="mt-3 grid grid-cols-1 gap-4 md:grid-cols-3">
                    <Input
                        label="Initial Deposit Paid"
                        value={depositAmount}
                        onChange={e => setDepositAmount(e.target.value)}
                        inputMode="decimal"
                        error={error?.fields.initial_deposit_amount?.[0]}
                    />
                    <Input
                        label="Lender Payment Term (Days)"
                        type="number"
                        value={termDays}
                        onChange={e => setTermDays(e.target.value)}
                        min={0}
                        max={65535}
                        hint="Recorded with the agreement for reference. Payables use the scheduled due date when it falls on or after the invoice date."
                        error={error?.fields.payment_term_days?.[0]}
                    />
                    <div className="md:col-span-3">
                        <Textarea
                            label="Remarks & Conditions"
                            value={remarks}
                            onChange={e => setRemarks(e.target.value)}
                            rows={2}
                            error={error?.fields.remarks?.[0]}
                        />
                    </div>
                </div>
            </details>

            {review && !preview && <p role="status" className="text-sm text-slate-600">Terms changed. Preview the schedule again to review the updated amounts.</p>}
            {preview && (
                <section className="space-y-2 rounded-lg border border-slate-200 p-4" aria-label="Schedule preview">
                    <h4 className="font-semibold text-slate-900">{preview.source === 'lender' ? 'Lender schedule preview' : 'Calculated schedule preview'}</h4>
                    <p className="text-sm text-slate-600">
                        Financed principal <MoneyDisplay value={preview.financed_principal} currency={preview.currency_code} />
                        {preview.source === 'automatic' && ` over ${preview.period_days} calendar days. Interest uses ${preview.currency_precision} currency decimal places.`}
                    </p>
                    <div className="max-h-80 overflow-auto">
                        <table className="w-full whitespace-nowrap text-right text-sm">
                            <thead className="sticky top-0 bg-slate-50">
                                <tr>{['Installment', 'Due date', 'Principal', 'Interest', 'Fee', 'Tax', 'Total'].map(label => <th scope="col" key={label} className="p-2">{label}</th>)}</tr>
                            </thead>
                            <tbody>
                                {preview.installments.map(row => (
                                    <tr key={row.installment_number} className="border-t border-slate-100">
                                        <td className="p-2">{row.installment_number}</td>
                                        <td className="p-2">{formatBusinessDate(row.due_date)}</td>
                                        {[...LENDER_AMOUNT_FIELDS.map(([field]) => field), 'total_due' as const].map(field => (
                                            <td key={field} className="p-2"><MoneyDisplay value={row[field]} currency={preview.currency_code} decimalPlaces={6} /></td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot className="border-t border-slate-200 font-semibold">
                                <tr>
                                    <th scope="row" colSpan={2} className="p-2">Scheduled total</th>
                                    {[...LENDER_AMOUNT_FIELDS.map(([field]) => field), 'total_due' as const].map(field => (
                                        <td key={field} className="p-2"><MoneyDisplay value={preview.totals[field]} currency={preview.currency_code} decimalPlaces={6} /></td>
                                    ))}
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            )}

            <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-4">
                <Button type="submit" value="preview" variant="secondary" loading={previewing} disabled={!canReview || saving}>Preview Schedule</Button>
                <Button type="submit" loading={saving} disabled={!canReview || previewing}>Generate Schedule & Create Agreement</Button>
                <Button type="button" variant="secondary" disabled={saving || previewing} onClick={onCancel}>Cancel</Button>
            </div>
        </form>
    );
}
