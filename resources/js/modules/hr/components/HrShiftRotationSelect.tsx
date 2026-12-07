/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { LookupSelect } from '@/shared/components/LookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { listShiftRotations } from '../hrApi';
import type { HrShiftRotation } from '../hrTypes';

const searchRotations = ({ search, page, perPage, signal }: LookupLoadParams) =>
    listShiftRotations({ search, page, per_page: perPage }, signal);

const formatRotation = (rotation: HrShiftRotation) =>
    `${rotation.code} - ${rotation.name} (${rotation.cycle_days} day cycle)`;

export function HrShiftRotationSelect({
    value,
    onChange,
    error,
    label = 'Shift Rotation Cycle',
    disabled = false,
}: {
    value: HrShiftRotation | null;
    onChange: (value: HrShiftRotation | null) => void;
    error?: string;
    label?: string;
    disabled?: boolean;
}) {
    return (
        <LookupSelect label={label} value={value} onChange={onChange} search={searchRotations}
            formatLabel={formatRotation} placeholder="Search rotations by code or name"
            minSearchLength={0} loadOnOpen disabled={disabled} error={error} />
    );
}
