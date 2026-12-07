/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { apiClient } from '@/shared/api/apiClient';
import { endpoints } from '@/shared/api/endpoints';
import type { ApiResource } from '@/shared/types/api';
import type { LookupLoader, LookupLoadParams } from '@/shared/types/lookup';
import type { PaginationMeta } from '@/shared/types/pagination';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import type {
    EmployeeSalaryAssignment,
    OffCyclePayRunInput,
    OffCyclePayRunType,
    PayPeriod,
    PayrollAdjustment,
    PayrollLoan,
    PayRun,
    Payslip,
    SalaryComponent,
    SalaryStructure,
    StatutoryRule,
    TaxTable,
} from './payrollTypes';

// --- Salary Components ---
export const listComponents = (params?: { type?: string; is_active?: boolean; search?: string }) =>
    apiClient.get<ApiResource<SalaryComponent[]>>(endpoints.payrollComponents, { params }).then((r) => r.data.data);

export const createComponent = (payload: Partial<SalaryComponent>) =>
    apiClient.post<ApiResource<SalaryComponent>>(endpoints.payrollComponents, payload).then((r) => r.data.data);

export const updateComponent = (id: number, payload: Partial<SalaryComponent> & { expected_version: number }) =>
    apiClient.put<ApiResource<SalaryComponent>>(`${endpoints.payrollComponents}/${id}`, payload).then((r) => r.data.data);

export const deleteComponent = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollComponents}/${id}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const searchPayrollComponents = ({ search, page, perPage, signal }: LookupLoadParams, activeOnly = false) =>
    apiClient.get<PaginationMeta & ApiResource<SalaryComponent[]>>(endpoints.payrollComponents, {
        params: { search, page, per_page: perPage, is_active: activeOnly || undefined, structure_eligible: activeOnly || undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Salary Structures ---
export const listStructures = () =>
    apiClient.get<ApiResource<SalaryStructure[]>>(endpoints.payrollStructures).then((r) => r.data.data);

export const getStructure = (id: number) =>
    apiClient.get<ApiResource<SalaryStructure>>(`${endpoints.payrollStructures}/${id}`).then((r) => r.data.data);

export const createStructure = (payload: Partial<SalaryStructure>) =>
    apiClient.post<ApiResource<SalaryStructure>>(endpoints.payrollStructures, payload).then((r) => r.data.data);

export const updateStructure = (id: number, payload: Partial<SalaryStructure> & { expected_version: number }) =>
    apiClient.put<ApiResource<SalaryStructure>>(`${endpoints.payrollStructures}/${id}`, payload).then((r) => r.data.data);

export const deleteStructure = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollStructures}/${id}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const searchPayrollStructures = ({ search, page, perPage, signal }: LookupLoadParams, activeOnly = false) =>
    apiClient.get<PaginationMeta & ApiResource<SalaryStructure[]>>(endpoints.payrollStructures, {
        params: { search, page, per_page: perPage, is_active: activeOnly || undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Employee Assignments ---
export const listAssignments = (params?: { employee_id?: number; structure_id?: number; is_active?: boolean }) =>
    apiClient.get<ApiResource<EmployeeSalaryAssignment[]>>(endpoints.payrollAssignments, { params }).then((r) => r.data.data);

export const createAssignment = (payload: Partial<EmployeeSalaryAssignment>) =>
    apiClient.post<ApiResource<EmployeeSalaryAssignment>>(endpoints.payrollAssignments, payload).then((r) => r.data.data);

export const updateAssignment = (id: number, payload: Partial<EmployeeSalaryAssignment> & { expected_version: number }) =>
    apiClient.put<ApiResource<EmployeeSalaryAssignment>>(`${endpoints.payrollAssignments}/${id}`, payload).then((r) => r.data.data);

export const paginatePayrollAssignments = (page: number, employeeId?: number, signal?: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeSalaryAssignment[]>>(endpoints.payrollAssignments, {
        params: { page, employee_id: employeeId }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const getPayrollAssignment = (id: number) =>
    apiClient.get<ApiResource<EmployeeSalaryAssignment>>(`${endpoints.payrollAssignments}/${id}`).then((r) => r.data.data);

// --- Tax Tables & Statutory Rules ---
export const listTaxTables = () =>
    apiClient.get<ApiResource<TaxTable[]>>(endpoints.payrollTaxTables).then((r) => r.data.data);

export const createTaxTable = (payload: Partial<TaxTable>) =>
    apiClient.post<ApiResource<TaxTable>>(endpoints.payrollTaxTables, payload).then((r) => r.data.data);

export const updateTaxTable = (id: number, payload: Partial<TaxTable> & { expected_version: number }) =>
    apiClient.put<ApiResource<TaxTable>>(`${endpoints.payrollTaxTables}/${id}`, payload).then((r) => r.data.data);

export const getTaxTablePage = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TaxTable[]>>(endpoints.payrollTaxTables, { params: { page }, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const listStatutoryRules = () =>
    apiClient.get<ApiResource<StatutoryRule[]>>(endpoints.payrollStatutoryRules).then((r) => r.data.data);

export const createStatutoryRule = (payload: Partial<StatutoryRule>) =>
    apiClient.post<ApiResource<StatutoryRule>>(endpoints.payrollStatutoryRules, payload).then((r) => r.data.data);

export const updateStatutoryRule = (id: number, payload: Partial<StatutoryRule> & { expected_version: number }) =>
    apiClient.put<ApiResource<StatutoryRule>>(`${endpoints.payrollStatutoryRules}/${id}`, payload).then((r) => r.data.data);

export const getStatutoryRulePage = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<StatutoryRule[]>>(endpoints.payrollStatutoryRules, { params: { page }, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Pay Periods ---
export const searchPayPeriods = ({ search, page, perPage, signal }: LookupLoadParams, openOnly = false) =>
    apiClient.get<PaginationMeta & ApiResource<PayPeriod[]>>(endpoints.payrollPeriods, {
        params: { search, page, per_page: perPage, ...(openOnly ? { open_only: 1 } : {}) }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createPayPeriod = (payload: Partial<PayPeriod>) =>
    apiClient.post<ApiResource<PayPeriod>>(endpoints.payrollPeriods, payload).then((r) => r.data.data);

// --- Pay Runs ---
export const getPayRunPage = (params?: { pay_period_id?: number; status?: string; page?: number }, signal?: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<PayRun[]>>(endpoints.payrollPayRuns, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createPayRun = (payload: { pay_period_id: number; salary_structure_id?: number | null; pay_run_type?: string; notes?: string }) =>
    apiClient.post<ApiResource<PayRun>>(endpoints.payrollPayRuns, payload).then((r) => r.data.data);

export const getPayRun = (id: number) =>
    apiClient.get<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}`).then((r) => r.data.data);

export const calculatePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/calculate`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const approvePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/approve`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const payPayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/pay`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const reversePayRun = (id: number, reason: string, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/reverse`, { reason, expected_version: expectedVersion }).then((r) => r.data.data);

export const replacePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/replacement`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const createOffCyclePayRun = (payload: OffCyclePayRunInput) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/off-cycle`, payload).then((response) => response.data.data);

export const discardOffCyclePayRun = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollPayRuns}/${id}/off-cycle`, { data: { expected_version: expectedVersion } });

// --- Payslips ---
export const getPayslipPage = (params: { search?: string; page: number }, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<Payslip[]>>(endpoints.payrollPayslips, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const getPayslip = (id: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<Payslip>>(`${endpoints.payrollPayslips}/${id}`, { signal }).then((r) => r.data.data);

// --- Adjustments ---
function payrollEmployeeSearch({ search, page, perPage, signal }: LookupLoadParams, forSalaryAssignment = false) {
    return apiClient.get<PaginationMeta & ApiResource<EmployeeIdentity[]>>(endpoints.payrollEmployeesLookup, {
        params: { search, page, per_page: perPage, for_salary_assignment: forSalaryAssignment ? 1 : undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));
}

export const searchPayrollEmployees: LookupLoader<EmployeeIdentity & { name: string }> = (params) => payrollEmployeeSearch(params);

export const searchPayrollAssignmentEmployees: LookupLoader<EmployeeIdentity & { name: string }> = (params) => payrollEmployeeSearch(params, true);

export const getAdjustmentPage = (params: { status?: string; page: number; employee_id?: number; pay_period_id?: number; off_cycle_type?: OffCyclePayRunType }, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<PayrollAdjustment[]>>(endpoints.payrollAdjustments, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createAdjustment = (payload: Partial<PayrollAdjustment>) =>
    apiClient.post<ApiResource<PayrollAdjustment>>(endpoints.payrollAdjustments, payload).then((r) => r.data.data);

export const cancelAdjustment = (id: number, expectedVersion: number) =>
    apiClient.patch<ApiResource<PayrollAdjustment>>(`${endpoints.payrollAdjustments}/${id}/cancel`, { expected_version: expectedVersion }).then((r) => r.data.data);

// --- Loans & Advances ---
type LoanListParams = { employee_id?: number; loan_type?: string; status?: string; page?: number };

export const getLoanPage = (params?: LoanListParams, signal?: AbortSignal) =>
    apiClient.get<ApiResource<PaginationMeta & ApiResource<PayrollLoan[]>>>(endpoints.payrollLoans, { params, signal })
        .then(({ data: { data: { data, ...meta } } }) => ({ data, meta }));

export const listLoans = (params?: LoanListParams) => getLoanPage(params).then(({ data }) => data);

export const getLoan = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}`, { signal }).then((r) => r.data.data);

export const createLoan = (payload: Partial<PayrollLoan>) =>
    apiClient.post<ApiResource<PayrollLoan>>(endpoints.payrollLoans, payload).then((r) => r.data.data);

export const approveLoan = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/approve`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const disburseLoan = (id: number, payload: { disbursed_date: string; deduction_start_period_id?: number; expected_version: number }) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/disburse`, payload).then((r) => r.data.data);

export const cancelLoan = (id: number, reason: string, expectedVersion: number) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/cancel`, { reason, expected_version: expectedVersion }).then((r) => r.data.data);

// --- Retroactive Pay ---
export const calculateRetroArrears = (payload: { employee_id: number; effective_from_date: string; target_pay_period_id: number }) =>
    apiClient.post<ApiResource<PayrollAdjustment | null>>(`${endpoints.payrollAdjustments}/calculate-retro-arrears`, payload).then((r) => r.data.data);
