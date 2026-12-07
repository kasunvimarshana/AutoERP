/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback } from 'react';
import { LookupSelect } from '@/shared/components/LookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { listLeaveTypes } from '../hrApi';
import type { HrLeaveType } from '../hrTypes';

const formatLeaveType = (type: HrLeaveType) => `${type.code} - ${type.name} (${type.is_paid ? 'Paid' : 'Unpaid'})`;

export function HrLeaveTypeSelect({
    value,
    onChange,
    error,
    label = 'Leave Type',
    disabled = false,
    activeOnly = false,
}: {
    value: HrLeaveType | null;
    onChange: (value: HrLeaveType | null) => void;
    error?: string;
    label?: string;
    disabled?: boolean;
    activeOnly?: boolean;
}) {
    const searchTypes = useCallback(({ search, page, perPage, signal }: LookupLoadParams) =>
        listLeaveTypes({ search, page, per_page: perPage, status: activeOnly ? 'active' : undefined }, signal), [activeOnly]);

    return (
        <LookupSelect label={label} value={value} onChange={onChange} search={searchTypes}
            formatLabel={formatLeaveType} placeholder="Search leave types by code or name"
            minSearchLength={0} loadOnOpen disabled={disabled} error={error} />
    );
}
