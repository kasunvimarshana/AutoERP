/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { searchPayrollComponents } from '../payrollApi';
import type { SalaryComponent } from '../payrollTypes';

const searchActiveComponents = (params: LookupLoadParams) => searchPayrollComponents(params, true);

export function PayrollComponentSelect({ value, onChange, label = 'Salary component', error, disabled = false }: {
    value: SalaryComponent | null;
    onChange: (component: SalaryComponent | null) => void;
    label?: string;
    error?: string;
    disabled?: boolean;
}) {
    return (
        <GenericLookupSelect label={label} value={value} onChange={onChange}
            search={searchActiveComponents} formatLabel={(component) => component.code + ' · ' + component.name}
            placeholder="Search earnings and deductions" loadOnOpen minSearchLength={0} required error={error} disabled={disabled} />
    );
}
