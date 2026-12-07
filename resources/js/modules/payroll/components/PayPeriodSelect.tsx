/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback } from 'react';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { searchPayPeriods } from '../payrollApi';
import type { PayPeriod } from '../payrollTypes';

function formatPayPeriodDates(period: PayPeriod) {
    const start = formatBusinessDate(period.period_start.slice(0, 10));
    const end = formatBusinessDate(period.period_end.slice(0, 10));
    return `${start} to ${end}`;
}

export function PayPeriodSelect({
    value,
    onChange,
    error,
    label = 'Pay Period',
    disabled = false,
    required = false,
    openOnly = false,
    hint,
}: {
    value: PayPeriod | null;
    onChange: (value: PayPeriod | null) => void;
    error?: string;
    label?: string;
    disabled?: boolean;
    required?: boolean;
    openOnly?: boolean;
    hint?: string;
}) {
    const search = useCallback((params: LookupLoadParams) => searchPayPeriods(params, openOnly), [openOnly]);

    return (
        <GenericLookupSelect label={label} value={value} onChange={onChange} search={search}
            formatLabel={(period) => period.name} disabled={disabled} required={required} error={error}
            hint={value ? formatPayPeriodDates(value) : hint}
            renderOption={(period) => <span className="block min-w-0 wrap-break-word">
                <span className="block">{period.name}</span>
                <span className="block text-xs text-slate-600">{formatPayPeriodDates(period)}</span>
            </span>}
            placeholder="Search by period name" loadOnOpen minSearchLength={0} />
    );
}
