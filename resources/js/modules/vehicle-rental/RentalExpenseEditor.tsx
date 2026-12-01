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
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { addDecimal, compareDecimalStrings } from '@/shared/utils/decimal';
import { lookupApi } from '@/shared/api/lookupApi';
import { requestLookup } from '@/shared/api/lookupRequest';
import { endpoints } from '@/shared/api/endpoints';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { createRentalExpense, updateRentalExpense, ExpenseType, type RentalExpense, type StoreRentalExpensePayload } from './rentalExpenseApi';

const currencies = (params: LookupLoadParams) => requestLookup<NamedResource>(endpoints.currencies, params);
const vehicles = (params: LookupLoadParams) => requestLookup<Record<string, unknown>>(`${endpoints.vehicles}/lookup/active`, params)
    .then(result => ({ ...result, data: result.data.map(row => ({ id: Number(row.id), name: String(row.registration_number ?? row.vehicle_number), code: String(row.vehicle_number) })) }));

const EXPENSE_DECIMAL = /^(?:0|[1-9]\d{0,13})(?:\.\d{1,6})?$/;

export function RentalExpenseEditor({
    expense,
    onSaved,
    onCancel,
}: {
    expense?: RentalExpense;
    onSaved: () => void;
    onCancel: () => void;
}) {
    const [expenseNumber, setExpenseNumber] = useState(expense?.expense_number ?? '');
    const [vehicle, setVehicle] = useState<NamedResource | null>(expense ? { id: expense.vehicle.id, name: expense.vehicle.label } : null);
    const [expenseType, setExpenseType] = useState<ExpenseType>(expense?.expense_type ?? ExpenseType.Fuel);
    const [expenseDate, setExpenseDate] = useState(expense?.expense_date ?? businessDateInputValue());
    const [currency, setCurrency] = useState<NamedResource | null>(expense ? { id: expense.currency.id, name: expense.currency.code } : null);
    const [netAmount, setNetAmount] = useState(expense?.net_amount ?? '');
    const [taxAmount, setTaxAmount] = useState(expense?.tax_amount ?? '0.00');
    const [supplier, setSupplier] = useState<NamedResource | null>(expense?.supplier ?? null);
    const [referenceNumber, setReferenceNumber] = useState(expense?.reference_number ?? '');
    const [description, setDescription] = useState(expense?.description ?? '');

    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    const validNet = EXPENSE_DECIMAL.test(netAmount.trim()) && compareDecimalStrings(netAmount, '0.01') >= 0;
    const validTax = !taxAmount.trim() || EXPENSE_DECIMAL.test(taxAmount.trim());
    const gross = validNet && validTax ? addDecimal(netAmount, taxAmount) : null;

    async function submit(event: FormEvent) {
        event.preventDefault();
        if (!vehicle || !currency) return;

        if (!validNet) {
            setError(new ApiError(
                'Enter a net amount of at least 0.01 with up to six decimal places.',
                422,
                'VALIDATION_FAILED',
                'validation',
                { net_amount: ['Enter a net amount of at least 0.01 with up to six decimal places.'] },
            ));
            return;
        }

        if (!validTax || (gross !== null && !EXPENSE_DECIMAL.test(gross))) {
            setError(new ApiError(
                'Enter a nonnegative tax amount with up to six decimal places and a gross total below 100 trillion.',
                422,
                'VALIDATION_FAILED',
                'validation',
                { tax_amount: ['Enter a nonnegative tax amount with up to six decimal places and a gross total below 100 trillion.'] },
            ));
            return;
        }

        setSaving(true);
        setError(null);

        const payload: StoreRentalExpensePayload = {
            expense_number: expenseNumber.trim() || undefined,
            vehicle_id: vehicle.id,
            expense_type: expenseType,
            expense_date: expenseDate,
            currency_id: currency.id,
            net_amount: netAmount.trim() || '0.00',
            tax_amount: taxAmount.trim() || '0.00',
            supplier_id: supplier ? supplier.id : null,
            reference_number: referenceNumber.trim() || null,
            description: description.trim() || null,
        };

        try {
            if (expense) {
                await updateRentalExpense(expense.id, expense.row_version, payload);
            } else {
                await createRentalExpense(payload);
            }
            onSaved();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    return (
        <form onSubmit={submit} className="mt-4 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 className="text-lg font-semibold text-slate-900">{expense ? `Edit ${expense.expense_number}` : 'Record Rental Fleet Expense'}</h3>
            <ErrorAlert error={error} inline />

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <LookupSelect
                    label="Vehicle"
                    value={vehicle}
                    onChange={setVehicle}
                    search={vehicles}
                    required
                    error={error?.fields.vehicle_id?.[0]}
                    loadOnOpen
                    minSearchLength={0}
                />
                <Select
                    label="Expense Type"
                    value={expenseType}
                    onChange={e => setExpenseType(e.target.value as ExpenseType)}
                    options={[
                        { value: ExpenseType.Fuel, label: 'Fuel' },
                        { value: ExpenseType.Toll, label: 'Highway Toll' },
                        { value: ExpenseType.Maintenance, label: 'Maintenance & Repairs' },
                        { value: ExpenseType.Fine, label: 'Traffic Fine' },
                        { value: ExpenseType.Other, label: 'Other Operational Cost' },
                    ]}
                />
                <Input
                    label="Expense Date"
                    type="date"
                    value={expenseDate}
                    onChange={e => setExpenseDate(e.target.value)}
                    required
                    error={error?.fields.expense_date?.[0]}
                />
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
                    label="Net Amount"
                    value={netAmount}
                    onChange={e => setNetAmount(e.target.value)}
                    placeholder="0.00"
                    required
                    inputMode="decimal"
                    error={error?.fields.net_amount?.[0]}
                />
                <Input
                    label="Tax Amount"
                    value={taxAmount}
                    onChange={e => setTaxAmount(e.target.value)}
                    inputMode="decimal"
                    error={error?.fields.tax_amount?.[0]}
                />
            </div>

            <p className="text-sm text-slate-600" aria-live="polite">
                Gross amount is net amount plus tax{gross ? ` = ${currency?.code ?? currency?.name ?? ''} ${gross}` : ''}. Enter the tax shown on the expense receipt.
            </p>
            {!expense && <p className="text-sm text-slate-600">Expense date starts at today in this workspace. The system assigns an expense number on save if you leave it blank.</p>}

            <details
                open={Boolean(expenseNumber || supplier || referenceNumber || description || error?.fields.expense_number || error?.fields.supplier_id || error?.fields.reference_number || error?.fields.description)}
                className="rounded-lg border border-slate-200 bg-slate-50/50 p-4"
            >
                <summary className="cursor-pointer text-sm font-medium text-slate-700">
                    Additional details & supplier reference (optional)
                </summary>
                <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Input
                        label="Expense Number (Optional)"
                        value={expenseNumber}
                        onChange={e => setExpenseNumber(e.target.value)}
                        placeholder="Auto-generated if blank"
                        error={error?.fields.expense_number?.[0]}
                    />
                    <LookupSelect
                        label="Supplier / Station (Optional)"
                        value={supplier}
                        onChange={setSupplier}
                        search={lookupApi.suppliers}
                        error={error?.fields.supplier_id?.[0]}
                        loadOnOpen
                        minSearchLength={0}
                    />
                    <Input
                        label="Bill / Receipt Reference"
                        value={referenceNumber}
                        onChange={e => setReferenceNumber(e.target.value)}
                        placeholder="e.g. Receipt #12345"
                        error={error?.fields.reference_number?.[0]}
                    />
                    <div className="sm:col-span-2">
                        <Textarea
                            label="Description"
                            value={description}
                            onChange={e => setDescription(e.target.value)}
                            rows={2}
                            error={error?.fields.description?.[0]}
                        />
                    </div>
                </div>
            </details>

            <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-4">
                <Button type="submit" loading={saving} disabled={!vehicle || !currency || !expenseDate || !netAmount.trim() }>{expense ? 'Save Draft Changes' : 'Save Expense Record'}</Button>
                <Button type="button" variant="secondary" disabled={saving} onClick={onCancel}>Cancel</Button>
            </div>
        </form>
    );
}
