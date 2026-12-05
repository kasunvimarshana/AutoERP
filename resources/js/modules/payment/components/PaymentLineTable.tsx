/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { Button } from '@/shared/components/Button';
import { DecimalInput } from '@/shared/components/DecimalInput';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import type { PaymentMethod } from '../paymentApi';
import { paymentMethodKind } from '../paymentLineInput';
import { PaymentMethodFields } from './PaymentMethodFields';
import { PaymentSummary } from './PaymentSummary';

export const PAYMENT_AMOUNT_FRACTION_DIGITS = 2;
export const PAYMENT_RECORD_FRACTION_DIGITS = 6;

export type PaymentLineDraft = {
    key: number;
    paymentMethodId: string;
    amount: string;
    reference: string;
    cashReceivedAmount?: string;
    notes?: string;
    metadata: Record<string, string>;
};

interface PaymentLineTableProps {
    lines: PaymentLineDraft[];
    methods: PaymentMethod[];
    methodsLoading: boolean;
    total: string;
    hideTotal?: boolean;
    maxFractionDigits?: number;
    onLineChange: (key: number, patch: Partial<PaymentLineDraft>) => void;
    onMetadataChange: (key: number, field: string, value: string) => void;
    onAddLine: () => void;
    onRemoveLine: (key: number) => void;
}

function methodLabel(method: PaymentMethod): string {
    return `${method.name}${method.method_type ? ` / ${method.method_type.replaceAll('_', ' ')}` : ''}`;
}

export function PaymentLineTable({
    lines,
    methods,
    methodsLoading,
    total,
    hideTotal = false,
    maxFractionDigits = PAYMENT_AMOUNT_FRACTION_DIGITS,
    onLineChange,
    onMetadataChange,
    onAddLine,
    onRemoveLine,
}: PaymentLineTableProps) {
    const methodOptions = methods.map((method) => ({
        value: String(method.id),
        label: methodLabel(method),
    }));

    return (
        <div className="space-y-4">
            {lines.map((line) => {
                const method = methods.find((row) => String(row.id) === line.paymentMethodId);
                const kind = paymentMethodKind(method);

                return (
                    <div key={line.key} className="rounded-lg border border-slate-200 bg-white p-4">
                        <div className="grid gap-4 sm:grid-cols-2 sm:items-end lg:grid-cols-[minmax(0,1fr)_minmax(7rem,0.8fr)_minmax(0,1fr)_auto]">
                            <Select
                                label="Method"
                                value={line.paymentMethodId}
                                options={methodOptions}
                                placeholder={methodsLoading ? 'Loading methods...' : 'Configured method'}
                                onChange={(event) => onLineChange(line.key, { paymentMethodId: event.target.value, metadata: {}, cashReceivedAmount: undefined })}
                            />
                            <DecimalInput label="Amount" maxFractionDigits={maxFractionDigits} value={line.amount} onChange={(event) => onLineChange(line.key, { amount: event.target.value })} />
                            <Input label="Line reference" value={line.reference} maxLength={150} onChange={(event) => onLineChange(line.key, { reference: event.target.value })} />
                            <Button type="button" variant="danger" disabled={lines.length === 1} onClick={() => onRemoveLine(line.key)}>Remove</Button>
                        </div>
                        {kind === 'cash' && line.cashReceivedAmount !== undefined && (
                            <DecimalInput className="sm:max-w-xs" label="Cash received" maxFractionDigits={maxFractionDigits} value={line.cashReceivedAmount}
                                onChange={(event) => onLineChange(line.key, { cashReceivedAmount: event.target.value })} />
                        )}
                        <PaymentMethodFields
                            kind={kind}
                            metadata={line.metadata}
                            showCardBrand
                            onChange={(field, value) => onMetadataChange(line.key, field, value)}
                        />
                    </div>
                );
            })}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <Button type="button" variant="secondary" onClick={onAddLine}>Add method</Button>
                {!hideTotal && <PaymentSummary total={total} lineCount={lines.length} />}
            </div>
        </div>
    );
}
