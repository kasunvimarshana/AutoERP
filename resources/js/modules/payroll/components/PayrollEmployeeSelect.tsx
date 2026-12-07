/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { searchPayrollAssignmentEmployees, searchPayrollEmployees } from '../payrollApi';

export function PayrollEmployeeSelect({ value, onChange, error, label = 'Employee', assignmentScope = false }: {
    value: EmployeeIdentity | null;
    onChange: (employee: EmployeeIdentity | null) => void;
    error?: string;
    label?: string;
    assignmentScope?: boolean;
}) {
    return <GenericLookupSelect label={label}
        value={value ? { ...value, name: value.display_name } : null}
        onChange={onChange}
        search={assignmentScope ? searchPayrollAssignmentEmployees : searchPayrollEmployees}
        formatLabel={(employee) => `${employee.employee_number} ${employee.display_name}`}
        error={error}
    />;
}
