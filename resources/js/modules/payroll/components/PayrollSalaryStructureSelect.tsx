/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { searchPayrollStructures } from '../payrollApi';
import type { SalaryStructure } from '../payrollTypes';

const searchActiveStructures = (params: LookupLoadParams) => searchPayrollStructures(params, true);

export function PayrollSalaryStructureSelect({ value, onChange, error, disabled = false, required = true }: {
    value: SalaryStructure | null;
    onChange: (structure: SalaryStructure | null) => void;
    error?: string;
    disabled?: boolean;
    required?: boolean;
}) {
    return (
        <GenericLookupSelect label="Salary structure" value={value} onChange={onChange}
            search={searchActiveStructures} formatLabel={(structure) => structure.code + ' · ' + structure.name}
            placeholder="Search by structure name or code" loadOnOpen minSearchLength={0} required={required} error={error} disabled={disabled} />
    );
}
