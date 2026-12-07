/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { LookupSelect } from '@/shared/components/LookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { listShifts } from '../hrApi';
import type { HrShift } from '../hrTypes';

const searchShifts = ({ search, page, perPage, signal }: LookupLoadParams) =>
    listShifts({ search, page, per_page: perPage }, signal);

const formatShift = (shift: HrShift) =>
    `${shift.code} - ${shift.name} (${shift.start_time.slice(0, 5)} - ${shift.end_time.slice(0, 5)})`;

export function HrShiftSelect({
    value,
    onChange,
    error,
    label = 'Shift',
    disabled = false,
}: {
    value: HrShift | null;
    onChange: (value: HrShift | null) => void;
    error?: string;
    label?: string;
    disabled?: boolean;
}) {
    return (
        <LookupSelect label={label} value={value} onChange={onChange} search={searchShifts}
            formatLabel={formatShift} placeholder="Search shifts by code or name"
            minSearchLength={0} loadOnOpen disabled={disabled} error={error} />
    );
}
