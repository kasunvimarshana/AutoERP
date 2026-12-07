/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { apiClient } from '@/shared/api/apiClient';
import { endpoints } from '@/shared/api/endpoints';
import { requestLookup } from '@/shared/api/lookupRequest';
import type { ApiCollection, ApiResource, ListParams } from '@/shared/types/api';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams, LookupResult } from '@/shared/types/lookup';
import type {
    Employee, EmployeeAddress, EmployeeAddressPayload, EmployeeAvailability, EmployeeAvailabilityPayload,
    EmployeeCertificationAssignment, EmployeeCertificationPayload, EmployeeContact, EmployeeContactPayload,
    EmployeeDocument, EmployeeDocumentPayload, EmployeeLicenseAssignment, EmployeeLicensePayload, EmployeePayload,
    EmployeeRate, EmployeeRatePayload, EmployeeSkillAssignment, EmployeeSkillPayload, EmployeeStatusHistory,
    EmployeeSummary, EmployeeWithRelationsPayload, HrCertification, HrDepartment, HrDesignation, HrEmploymentType,
    HrLicense, HrSkill,
} from './hrTypes';

export const listEmployees = (params: ListParams, signal?: AbortSignal) => apiClient.get<ApiCollection<EmployeeSummary>>(endpoints.hrEmployees, { params, signal }).then((r) => r.data);
export const getEmployee = (id: number, signal?: AbortSignal) => apiClient.get<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}`, { signal }).then((r) => r.data.data);
export const createEmployee = (payload: EmployeePayload) => apiClient.post<ApiResource<Employee>>(endpoints.hrEmployees, payload).then((r) => r.data.data);
export const createEmployeeWithRelations = (payload: EmployeeWithRelationsPayload) => apiClient.post<ApiResource<Employee>>(`${endpoints.hrEmployees}/with-relations`, payload).then((r) => r.data.data);
export const updateEmployee = (id: number, payload: Partial<EmployeePayload>) => apiClient.put<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}`, payload).then((r) => r.data.data);
export const deleteEmployee = (id: number, rowVersion: number) => apiClient.delete(`${endpoints.hrEmployees}/${id}`, { data: { row_version: rowVersion } });
export const setEmployeeActive = (id: number, active: boolean, rowVersion: number) => apiClient.patch<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}/${active ? 'activate' : 'deactivate'}`, { row_version: rowVersion }).then((r) => r.data.data);
export const changeEmployeeStatus = (id: number, status: string, rowVersion: number, reason?: string) => apiClient.patch<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}/status`, { status, row_version: rowVersion, reason }).then((r) => r.data.data);
export const changeEmployeeAvailability = (id: number, payload: EmployeeAvailabilityPayload & { row_version: number }) => apiClient.patch<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}/availability`, payload).then((r) => r.data.data);
export const getEmployeeAccount = (id: number) =>
    apiClient.get<ApiResource<NamedResource | null>>(`${endpoints.hrEmployees}/${id}/account`).then((r) => r.data.data);
export const searchEmployeeAccounts = (id: number, { search, page, perPage, signal }: LookupLoadParams) =>
    apiClient.get<LaravelPaginator<NamedResource>>(`${endpoints.hrEmployees}/${id}/account/lookup`, { params: { search, page, per_page: perPage }, signal }).then((r) => normalizePaginated(r.data));
export const linkEmployeeAccount = (id: number, userId: number | null, rowVersion: number) =>
    apiClient.put<ApiResource<Employee>>(`${endpoints.hrEmployees}/${id}/account`, { user_id: userId, row_version: rowVersion }).then((r) => r.data.data);

export function searchEmployees(params: LookupLoadParams, kind = 'active'): Promise<LookupResult<EmployeeSummary>> {
    return requestLookup<EmployeeSummary>(`${endpoints.hrEmployees}/lookup/${kind}`, params);
}
type Master = HrDepartment | HrDesignation | HrEmploymentType | HrSkill | HrCertification | HrLicense;
function searchMaster<T extends Master>(endpoint: string, params: LookupLoadParams): Promise<LookupResult<T>> {
    return requestLookup<T>(`${endpoint}/lookup`, params);
}
export const searchDepartments = (params: LookupLoadParams) => searchMaster<HrDepartment>(endpoints.hrDepartments, params);
export const searchDesignations = (params: LookupLoadParams) => searchMaster<HrDesignation>(endpoints.hrDesignations, params);
export const searchEmploymentTypes = (params: LookupLoadParams) => searchMaster<HrEmploymentType>(endpoints.hrEmploymentTypes, params);
export const searchSkills = (params: LookupLoadParams) => searchMaster<HrSkill>(endpoints.hrSkills, params);
export const searchCertifications = (params: LookupLoadParams) => searchMaster<HrCertification>(endpoints.hrCertifications, params);
export const searchLicenses = (params: LookupLoadParams) => searchMaster<HrLicense>(endpoints.hrLicenses, params);

const path = (employeeId: number, relation: string) => `${endpoints.hrEmployees}/${employeeId}/${relation}`;
function relationApi<T, P extends object>(relation: string) {
    return {
        list: (employeeId: number, page: number, signal: AbortSignal) => apiClient.get<ApiCollection<T>>(path(employeeId, relation), { params: { page, per_page: 20 }, signal }).then((r) => r.data),
        create: (employeeId: number, payload: P) => apiClient.post<ApiResource<T>>(path(employeeId, relation), payload).then((r) => r.data.data),
        update: (employeeId: number, id: number, payload: P, expectedVersion: number) => apiClient.put<ApiResource<T>>(`${path(employeeId, relation)}/${id}`, { ...payload, expected_version: expectedVersion }).then((r) => r.data.data),
        remove: (employeeId: number, id: number, expectedVersion: number) => apiClient.delete(`${path(employeeId, relation)}/${id}`, { data: { expected_version: expectedVersion } }),
    };
}
function createOnlyRelationApi<T, P>(relation: string) {
    return {
        list: (employeeId: number, page: number, signal: AbortSignal) => apiClient.get<ApiCollection<T>>(path(employeeId, relation), { params: { page, per_page: 20 }, signal }).then((r) => r.data),
        create: (employeeId: number, payload: P) => apiClient.post<ApiResource<T>>(path(employeeId, relation), payload).then((r) => r.data.data),
    };
}
export const contactApi = relationApi<EmployeeContact, EmployeeContactPayload>('contacts');
export const addressApi = relationApi<EmployeeAddress, EmployeeAddressPayload>('addresses');
const documentRecords = relationApi<EmployeeDocument, EmployeeDocumentPayload>('documents');
export const documentApi = {
    ...documentRecords,
    create: (employeeId: number, payload: EmployeeDocumentPayload) => payload.file
        ? apiClient.post<ApiResource<EmployeeDocument>>(path(employeeId, 'documents'), uploadForm(payload)).then((r) => r.data.data)
        : documentRecords.create(employeeId, payload),
    update: (employeeId: number, id: number, payload: EmployeeDocumentPayload, expectedVersion: number) => payload.file
        ? apiClient.post<ApiResource<EmployeeDocument>>(`${path(employeeId, 'documents')}/${id}`, uploadForm({
            ...payload,
            expected_version: expectedVersion,
            _method: 'PUT',
        })).then((r) => r.data.data)
        : documentRecords.update(employeeId, id, payload, expectedVersion),
    downloadUrl: (employeeId: number, id: number) => `${path(employeeId, 'documents')}/${id}/file`,
};

function uploadForm(payload: object): FormData {
    const data = new FormData();
    for (const [name, value] of Object.entries(payload)) {
        if (value instanceof File) data.append(name, value);
        else if (value !== null && value !== undefined) data.append(name, String(value));
    }
    return data;
}
export const skillApi = relationApi<EmployeeSkillAssignment, EmployeeSkillPayload>('skills');
export const certificationApi = relationApi<EmployeeCertificationAssignment, EmployeeCertificationPayload>('certifications');
export const licenseApi = relationApi<EmployeeLicenseAssignment, EmployeeLicensePayload>('licenses');
export const rateApi = createOnlyRelationApi<EmployeeRate, EmployeeRatePayload>('rates');
export const availabilityApi = {
    ...relationApi<EmployeeAvailability, EmployeeAvailabilityPayload>('availability'),
    create: (employeeId: number, payload: EmployeeAvailabilityPayload & { row_version: number }) => apiClient.post<ApiResource<EmployeeAvailability>>(path(employeeId, 'availability'), payload).then((r) => r.data.data),
};
export const listEmployeeStatusHistory = (employeeId: number, page: number, signal: AbortSignal) => apiClient.get<ApiCollection<EmployeeStatusHistory>>(path(employeeId, 'status-history'), { params: { page, per_page: 20 }, signal }).then((r) => r.data);

type LaravelPaginator<T> = ApiCollection<T> & {
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
    from?: number | null;
    to?: number | null;
};

function normalizePaginated<T>(payload: LaravelPaginator<T>): ApiCollection<T> {
    if (payload.meta) {
        return payload;
    }
    if (typeof payload.current_page === 'number' && typeof payload.last_page === 'number') {
        return {
            data: payload.data,
            meta: {
                current_page: payload.current_page,
                last_page: payload.last_page,
                per_page: payload.per_page ?? payload.data.length,
                total: payload.total ?? payload.data.length,
                from: payload.from ?? (payload.data.length > 0 ? 1 : null),
                to: payload.to ?? (payload.data.length > 0 ? payload.data.length : null),
            },
            links: payload.links,
        };
    }
    return payload;
}

// --- Shifts & Rostering API ---
export const listShifts = (params?: { search?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShift>>(endpoints.hrShifts, { params, signal }).then((r) => normalizePaginated(r.data));

export const getShift = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShift>>(`${endpoints.hrShifts}/${id}`, { signal }).then((r) => r.data.data);

export const createShift = (payload: import('./hrTypes').HrShiftPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShift>>(endpoints.hrShifts, payload).then((r) => r.data.data);

export const updateShift = (id: number, payload: Partial<import('./hrTypes').HrShiftPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShift>>(`${endpoints.hrShifts}/${id}`, payload).then((r) => r.data.data);

export const deleteShift = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrShifts}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

// --- Shift Breaks API ---
export const listShiftBreaks = (shiftId: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftBreak[]>>(`${endpoints.hrShifts}/${shiftId}/breaks`, { signal }).then((r) => r.data.data);

export const createShiftBreak = (shiftId: number, payload: import('./hrTypes').HrShiftBreakPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftBreak>>(`${endpoints.hrShifts}/${shiftId}/breaks`, payload).then((r) => r.data.data);

export const updateShiftBreak = (shiftId: number, breakId: number, payload: Partial<import('./hrTypes').HrShiftBreakPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftBreak>>(`${endpoints.hrShifts}/${shiftId}/breaks/${breakId}`, payload).then((r) => r.data.data);

export const deleteShiftBreak = (shiftId: number, breakId: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrShifts}/${shiftId}/breaks/${breakId}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

export const getRoster = (params: { start_date: string; end_date: string; employee_ids?: number[]; department_id?: number; page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrRosterRow>>(endpoints.hrRoster, { params, signal }).then((r) => normalizePaginated(r.data));

// --- Shift Assignments API ---
export const listShiftAssignments = (params?: { employee_id?: number; shift_id?: number; is_cancelled?: boolean; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShiftAssignment>>(endpoints.hrShiftAssignments, { params, signal }).then((r) => normalizePaginated(r.data));

export const getShiftAssignment = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftAssignment>>(`${endpoints.hrShiftAssignments}/${id}`, { signal }).then((r) => r.data.data);

export const assignShift = (payload: import('./hrTypes').HrShiftAssignmentPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftAssignment>>(endpoints.hrShiftAssignments, payload).then((r) => r.data.data);

export const updateShiftAssignment = (id: number, payload: Partial<import('./hrTypes').HrShiftAssignmentPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftAssignment>>(`${endpoints.hrShiftAssignments}/${id}`, payload).then((r) => r.data.data);

export const cancelShiftAssignment = (id: number, reason: string, expectedVersion?: number) =>
    apiClient.delete<ApiResource<import('./hrTypes').HrShiftAssignment>>(`${endpoints.hrShiftAssignments}/${id}`, {
        data: expectedVersion !== undefined ? { reason, expected_version: expectedVersion } : { reason },
    }).then((r) => r.data.data);

// --- Shift Swaps API ---
export const listShiftSwaps = (params?: { status?: import('./hrTypes').ShiftSwapStatus; employee_id?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShiftSwap>>(endpoints.hrShiftSwaps, { params, signal }).then((r) => normalizePaginated(r.data));

export const getShiftSwap = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftSwap>>(`${endpoints.hrShiftSwaps}/${id}`, { signal }).then((r) => r.data.data);

export const requestShiftSwap = (payload: { requester_employee_id: number; target_employee_id: number; swap_date: string; target_swap_date: string; reason: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftSwap>>(endpoints.hrShiftSwaps, payload).then((r) => r.data.data);

export const peerActionShiftSwap = (swapId: number, peerEmployeeId: number, accept: boolean, expectedVersion?: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrShiftSwap>>(`${endpoints.hrShiftSwaps}/${swapId}/peer-action`, {
        peer_employee_id: peerEmployeeId,
        accept,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

export const managerActionShiftSwap = (swapId: number, approve: boolean, notes?: string, expectedVersion?: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrShiftSwap>>(`${endpoints.hrShiftSwaps}/${swapId}/manager-action`, {
        approve,
        notes,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

export const cancelShiftSwap = (swapId: number, expectedVersion: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrShiftSwap>>(`${endpoints.hrShiftSwaps}/${swapId}/cancel`, {
        expected_version: expectedVersion,
    }).then((r) => r.data.data);

// --- Shift Reallocations API ---
export const listShiftReallocations = (params?: { reallocation_date?: string; absent_employee_id?: number; cover_employee_id?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShiftReallocation>>(endpoints.hrShiftReallocations, { params, signal }).then((r) => normalizePaginated(r.data));

export const getShiftReallocation = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftReallocation>>(`${endpoints.hrShiftReallocations}/${id}`, { signal }).then((r) => r.data.data);

export const reallocateShiftCover = (payload: import('./hrTypes').HrShiftReallocationPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftReallocation>>(endpoints.hrShiftReallocations, payload).then((r) => r.data.data);

export const reallocateCover = reallocateShiftCover;

export const updateShiftReallocation = (id: number, payload: Partial<import('./hrTypes').HrShiftReallocationPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftReallocation>>(`${endpoints.hrShiftReallocations}/${id}`, payload).then((r) => r.data.data);

export const cancelShiftReallocation = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrShiftReallocations}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

// --- Shift Rotations, Steps & Rotation Assignments API ---
export const listShiftRotations = (params?: { search?: string; status?: 'active' | 'inactive'; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShiftRotation>>(endpoints.hrShiftRotations, { params, signal }).then((r) => normalizePaginated(r.data));

export const getShiftRotation = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftRotation>>(`${endpoints.hrShiftRotations}/${id}`, { signal }).then((r) => r.data.data);

export const createShiftRotation = (payload: import('./hrTypes').HrShiftRotationPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftRotation>>(endpoints.hrShiftRotations, payload).then((r) => r.data.data);

export const updateShiftRotation = (id: number, payload: Partial<import('./hrTypes').HrShiftRotationPayload> & { expected_version?: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftRotation>>(`${endpoints.hrShiftRotations}/${id}`, payload).then((r) => r.data.data);

export const deleteShiftRotation = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrShiftRotations}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

export const createRotationStep = (rotationId: number, payload: import('./hrTypes').HrShiftRotationStepPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftRotationStep>>(`${endpoints.hrShiftRotations}/${rotationId}/steps`, payload).then((r) => r.data.data);

export const updateRotationStep = (rotationId: number, stepId: number, payload: Partial<import('./hrTypes').HrShiftRotationStepPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftRotationStep>>(`${endpoints.hrShiftRotations}/${rotationId}/steps/${stepId}`, payload).then((r) => r.data.data);

export const deleteRotationStep = (rotationId: number, stepId: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.hrShiftRotations}/${rotationId}/steps/${stepId}`, { data: { expected_version: expectedVersion } });

export const listRotationAssignments = (params?: { employee_id?: number; shift_rotation_id?: number; is_active?: boolean; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrShiftRotationAssignment>>(endpoints.hrShiftRotationAssignments, { params, signal }).then((r) => normalizePaginated(r.data));

export const getRotationAssignment = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrShiftRotationAssignment>>(`${endpoints.hrShiftRotationAssignments}/${id}`, { signal }).then((r) => r.data.data);

export const assignRotation = (payload: { employee_id: number; shift_rotation_id: number; anchor_date: string; end_date?: string | null }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrShiftRotationAssignment>>(endpoints.hrShiftRotationAssignments, payload).then((r) => r.data.data);

export const updateRotationAssignment = (id: number, payload: { shift_rotation_id?: number; anchor_date?: string; end_date?: string | null; is_active?: boolean; expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrShiftRotationAssignment>>(`${endpoints.hrShiftRotationAssignments}/${id}`, payload).then((r) => r.data.data);

export const cancelRotationAssignment = (id: number, expectedVersion?: number) =>
    apiClient.delete<ApiResource<import('./hrTypes').HrShiftRotationAssignment>>(`${endpoints.hrShiftRotationAssignments}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined).then((r) => r.data.data);

// --- Holiday Calendars & Holidays API ---
export const listHolidayCalendars = (params?: { calendar_year?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrHolidayCalendar>>(endpoints.hrHolidayCalendars, { params, signal }).then((r) => normalizePaginated(r.data));

export const getHolidayCalendar = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<import('./hrTypes').HrHolidayCalendar>>(`${endpoints.hrHolidayCalendars}/${id}`, { signal }).then((r) => r.data.data);

export const createHolidayCalendar = (payload: import('./hrTypes').HrHolidayCalendarPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrHolidayCalendar>>(endpoints.hrHolidayCalendars, payload).then((r) => r.data.data);

export const updateHolidayCalendar = (id: number, payload: Partial<import('./hrTypes').HrHolidayCalendarPayload> & { expected_version?: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrHolidayCalendar>>(`${endpoints.hrHolidayCalendars}/${id}`, payload).then((r) => r.data.data);

export const deleteHolidayCalendar = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrHolidayCalendars}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

export const listHolidays = (calendarId: number, params?: { page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrHoliday>>(`${endpoints.hrHolidayCalendars}/${calendarId}/holidays`, { params, signal }).then((r) => normalizePaginated(r.data));

export const createHoliday = (calendarId: number, payload: import('./hrTypes').HrHolidayPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrHoliday>>(`${endpoints.hrHolidayCalendars}/${calendarId}/holidays`, payload).then((r) => r.data.data);

export const updateHoliday = (holidayId: number, payload: Partial<import('./hrTypes').HrHolidayPayload> & { expected_version?: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrHoliday>>(`${endpoints.hrHolidays}/${holidayId}`, payload).then((r) => r.data.data);

export const deleteHoliday = (holidayId: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrHolidays}/${holidayId}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

// --- Attendance API ---
export const punchAttendance = (payload: { employee_id: number; punch_type: string; punch_time?: string; punch_source?: string; notes?: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendancePunch, payload).then((r) => r.data.data);

export const getTodayAttendance = (employeeId: number) =>
    apiClient.get<ApiResource<{ date: string; record: import('./hrTypes').HrAttendanceRecord | null; punches: import('./hrTypes').HrAttendancePunch[] }>>(`${endpoints.hrAttendanceToday}/${employeeId}`).then((r) => r.data.data);

export const listAttendanceRecords = (params: { start_date?: string; end_date?: string; employee_id?: number; department_id?: number; status?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceRecord>>(endpoints.hrAttendanceRecords, { params, signal }).then((r) => normalizePaginated(r.data));

export const requestAttendanceRegularization = (payload: { employee_id: number; attendance_date: string; regularization_type: string; reason_code: string; employee_notes: string; proposed_clock_in?: string; proposed_clock_out?: string; attendance_record_id?: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceRegularization>>(endpoints.hrAttendanceRegularize, payload).then((r) => r.data.data);

export const listAttendanceRegularizations = (params?: { status?: string; employee_id?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceRegularization>>(endpoints.hrAttendanceRegularizations, { params, signal }).then((r) => normalizePaginated(r.data));

export const actionAttendanceRegularization = (id: number, approve: boolean, notes?: string, expectedVersion?: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrAttendanceRegularization>>(`${endpoints.hrAttendanceRegularizations}/${id}/action`, {
        approve,
        notes,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

export const cancelAttendanceRegularization = (id: number, expectedVersion: number, notes?: string) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceRegularization>>(`${endpoints.hrAttendanceRegularizations}/${id}/cancel`, {
        expected_version: expectedVersion,
        ...(notes ? { notes } : {}),
    }).then((r) => r.data.data);

export const directAdjustAttendanceRecord = (recordId: number, payload: { new_status: string; new_worked_minutes: number; new_overtime_minutes: number; adjustment_reason: string; expected_version: number }) =>
    apiClient.post<ApiResource<unknown>>(`${endpoints.hrAttendanceRecords}/${recordId}/direct-adjust`, payload).then((r) => r.data.data);

export const recalculateAttendanceFromPunches = (recordId: number, expectedVersion: number, reason: string) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceRecord>>(`${endpoints.hrAttendanceRecords}/${recordId}/use-recorded-punches`, {
        expected_version: expectedVersion,
        reason,
    }).then((r) => r.data.data);

export const listAttendanceAdjustments = (recordId: number, page: number, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceAdjustment>>(`${endpoints.hrAttendanceRecords}/${recordId}/adjustments`, {
        params: { page }, signal,
    }).then((r) => normalizePaginated(r.data));

export const lockAttendancePeriod = (payload: { start_date: string; end_date: string }) =>
    apiClient.post<ApiResource<{ locked_count: number }>>(endpoints.hrAttendanceLock, payload).then((r) => r.data.data);

// --- Leaves API ---
export const listLeaveTypes = (params?: { search?: string; status?: 'active' | 'inactive'; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrLeaveType>>(endpoints.hrLeaveTypes, { params, signal }).then((r) => normalizePaginated(r.data));

export const createLeaveType = (payload: import('./hrTypes').HrLeaveTypePayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrLeaveType>>(endpoints.hrLeaveTypes, payload).then((r) => r.data.data);

export const updateLeaveType = (id: number, payload: Partial<import('./hrTypes').HrLeaveTypePayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrLeaveType>>(`${endpoints.hrLeaveTypes}/${id}`, payload).then((r) => r.data.data);

export const deleteLeaveType = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrLeaveTypes}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

export const listLeavePolicies = (params?: { leave_type_id?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrLeavePolicy>>(endpoints.hrLeavePolicies, { params, signal }).then((r) => normalizePaginated(r.data));

export const createLeavePolicy = (payload: import('./hrTypes').HrLeavePolicyPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrLeavePolicy>>(endpoints.hrLeavePolicies, payload).then((r) => r.data.data);

export const updateLeavePolicy = (id: number, payload: Partial<import('./hrTypes').HrLeavePolicyPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrLeavePolicy>>(`${endpoints.hrLeavePolicies}/${id}`, payload).then((r) => r.data.data);

export const deleteLeavePolicy = (id: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrLeavePolicies}/${id}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined);

export const listLeaveBalances = (params?: { employee_id?: number; calendar_year?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrLeaveBalance>>(endpoints.hrLeaveBalances, { params, signal }).then((r) => normalizePaginated(r.data));

export const listLeaveRequests = (params?: { employee_id?: number; status?: string; leave_type_id?: number; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrLeaveRequest>>(endpoints.hrLeaveRequests, { params, signal }).then((r) => normalizePaginated(r.data));

export const searchLeaveAttachments = (employeeId: number, { search, page, perPage, signal }: LookupLoadParams) =>
    apiClient.get<LaravelPaginator<NamedResource>>(`${endpoints.hrLeaveRequests}/attachments/${employeeId}`, { params: { search, page, per_page: perPage }, signal }).then((r) => normalizePaginated(r.data));

export const applyLeave = (payload: { employee_id: number; leave_type_id: number; start_date: string; end_date: string; total_days?: string; reason: string; duration_type?: string; attachment_document_id?: number; attachment_file?: File }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrLeaveRequest>>(endpoints.hrLeaveRequests, payload.attachment_file ? uploadForm(payload) : payload).then((r) => r.data.data);
export const leaveAttachmentDownloadUrl = (id: number) => `${endpoints.hrLeaveRequests}/${id}/attachment`;

export const actionLeaveRequest = (requestId: number, approve: boolean, notes?: string, expectedVersion?: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrLeaveRequest>>(`${endpoints.hrLeaveRequests}/${requestId}/action`, {
        approve,
        notes,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

export const cancelLeaveRequest = (requestId: number, reason: string, expectedVersion?: number) =>
    apiClient.post<ApiResource<import('./hrTypes').HrLeaveRequest>>(`${endpoints.hrLeaveRequests}/${requestId}/cancel`, {
        reason,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

export const listCompOffClaims = (params?: { employee_id?: number; status?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrCompOffClaim>>(endpoints.hrCompOffClaims, { params, signal }).then((r) => normalizePaginated(r.data));

export const claimCompOff = (payload: { employee_id: number; worked_date: string; reason: string; claimed_days?: string; attendance_record_id?: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrCompOffClaim>>(endpoints.hrCompOffClaim, payload).then((r) => r.data.data);

export const actionCompOffClaim = (claimId: number, approve: boolean, expectedVersion?: number) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrCompOffClaim>>(`${endpoints.hrCompOffClaims}/${claimId}/action`, {
        approve,
        ...(expectedVersion !== undefined ? { expected_version: expectedVersion } : {}),
    }).then((r) => r.data.data);

// --- Biometric Hardware API ---
export const listBiometricDevices = (params?: { status?: string; protocol?: string; search?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrBiometricDevice>>(endpoints.hrBiometricDevices, { params, signal }).then((r) => normalizePaginated(r.data));

export const getBiometricDevice = (id: number) =>
    apiClient.get<ApiResource<import('./hrTypes').HrBiometricDevice>>(`${endpoints.hrBiometricDevices}/${id}`).then((r) => r.data.data);

export const createBiometricDevice = (payload: import('./hrTypes').HrBiometricDevicePayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrBiometricDevice>>(endpoints.hrBiometricDevices, payload).then((r) => r.data.data);

export const updateBiometricDevice = (id: number, payload: Partial<import('./hrTypes').HrBiometricDevicePayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrBiometricDevice>>(`${endpoints.hrBiometricDevices}/${id}`, payload).then((r) => r.data.data);

export const deleteBiometricDevice = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.hrBiometricDevices}/${id}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const pingBiometricDevice = (id: number) =>
    apiClient.post<ApiResource<import('./hrTypes').DeviceHealthResult>>(`${endpoints.hrBiometricDevices}/${id}/ping`).then((r) => r.data.data);

export const syncBiometricDevice = (id: number, async = false) =>
    apiClient.post(`${endpoints.hrBiometricDevices}/${id}/sync`, { async }).then((r) => r.data);

export const listBiometricDeviceUsers = (deviceId: number) =>
    apiClient.get<ApiResource<import('./hrTypes').HrBiometricDeviceUser[]>>(`${endpoints.hrBiometricDevices}/${deviceId}/users`).then((r) => r.data.data);

export const mapBiometricDeviceUser = (deviceId: number, payload: { biometric_user_id: string; employee_id: number; card_number?: string; expected_version?: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrBiometricDeviceUser>>(`${endpoints.hrBiometricDevices}/${deviceId}/users`, payload).then((r) => r.data.data);

export const unmapBiometricDeviceUser = (deviceId: number, mappingId: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.hrBiometricDevices}/${deviceId}/users/${mappingId}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const listBiometricRawLogs = (deviceId: number, params?: { sync_status?: string; date?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrBiometricRawPunch>>(`${endpoints.hrBiometricDevices}/${deviceId}/raw-logs`, { params, signal }).then((r) => normalizePaginated(r.data));

export const reprocessBiometricDeviceLogs = (deviceId: number) =>
    apiClient.post<{ message: string; count: number }>(`${endpoints.hrBiometricDevices}/${deviceId}/reprocess`).then((r) => r.data);

export const uploadBiometricFileLog = (deviceId: number, file: File) => {
    const formData = new FormData();
    formData.append('file', file);
    return apiClient.post<{ message: string; stats: Record<string, number> }>(`${endpoints.hrBiometricDevices}/${deviceId}/upload-log`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
    }).then((r) => r.data);
};

export function searchBiometricDevices(params: LookupLoadParams): Promise<LookupResult<import('./hrTypes').HrBiometricDevice>> {
    return requestLookup<import('./hrTypes').HrBiometricDevice>(`${endpoints.hrBiometricDevices}/lookup`, params);
}

// --- Attendance Capture & Anomaly API ---
export const recordWebPunch = (payload: { employee_id: number; punch_type: string; notes?: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendanceCaptureWeb, payload).then((r) => r.data.data);

export const recordMobilePunch = (payload: { employee_id: number; punch_type: string; latitude: number; longitude: number; accuracy_meters?: number; notes?: string; geofence_id?: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendanceCaptureMobile, payload).then((r) => r.data.data);

export const recordRfidPunch = (payload: { card_uid: string; punch_type: string; device_id?: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendanceCaptureRfid, payload).then((r) => r.data.data);

export const recordBarcodePunch = (payload: { barcode: string; punch_type: string; device_id?: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendanceCaptureBarcode, payload).then((r) => r.data.data);

export const getKioskQrToken = (kioskId: number) =>
    apiClient.get<ApiResource<{ token: string; expires_in_seconds: number; kiosk_code: string }>>(`${endpoints.hrAttendanceCaptureKiosks}/${kioskId}/qr-token`).then((r) => r.data.data);

export const scanKioskQr = (payload: { employee_id: number; qr_token: string; punch_type: string; latitude?: number; longitude?: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendancePunch>>(endpoints.hrAttendanceCaptureQrScan, payload).then((r) => r.data.data);

export const previewAttendanceImport = (payload: { file?: File; csv_content?: string }) => {
    if (payload.file) {
        const formData = new FormData();
        formData.append('file', payload.file);
        return apiClient.post<ApiResource<import('./hrTypes').BatchImportPreview>>(endpoints.hrAttendanceCaptureImportPreview, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }).then((r) => r.data.data);
    }
    return apiClient.post<ApiResource<import('./hrTypes').BatchImportPreview>>(endpoints.hrAttendanceCaptureImportPreview, { csv_content: payload.csv_content }).then((r) => r.data.data);
};

type AttendanceImportResult = { processed_rows: number; skipped_rows: number };

export const commitAttendanceImport = (payload: { file?: File; file_name?: string; csv_content?: string }) => {
    if (payload.file) {
        const formData = new FormData();
        formData.append('file', payload.file);
        return apiClient.post<ApiResource<AttendanceImportResult>>(endpoints.hrAttendanceCaptureImportCommit, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }).then((r) => r.data.data);
    }
    return apiClient.post<ApiResource<AttendanceImportResult>>(endpoints.hrAttendanceCaptureImportCommit, {
        file_name: payload.file_name,
        csv_content: payload.csv_content,
    }).then((r) => r.data.data);
};

export const listAttendanceAnomalies = (params?: { date?: string; employee_id?: number; anomaly_type?: string; page?: number; per_page?: number }, signal?: AbortSignal) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceRecord>>(endpoints.hrAttendanceAnomalies, { params, signal }).then((r) => normalizePaginated(r.data));

export const scanAttendanceAnomalies = (params?: { date?: string; employee_id?: number }) =>
    apiClient.post<ApiResource<{ total_scanned: number; anomalies_detected: number }>>(`${endpoints.hrAttendanceAnomalies}/scan`, params).then((r) => r.data.data);

export const quickResolveAttendanceAnomaly = (recordId: number, payload: { in_time?: string; out_time?: string; resolution_reason: string; expected_version: number }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceRecord>>(`${endpoints.hrAttendanceAnomalies}/${recordId}/quick-resolve`, payload).then((r) => r.data.data);

export const listEmployeeCredentials = (employeeId: number, params?: { page?: number; per_page?: number }) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrEmployeeAttendanceCredential>>(`${endpoints.hrEmployees}/${employeeId}/credentials`, { params }).then((r) => normalizePaginated(r.data));

export const storeEmployeeCredential = (employeeId: number, payload: { credential_type: string; credential_value: string; label?: string; expires_at?: string }) =>
    apiClient.post<ApiResource<import('./hrTypes').HrEmployeeAttendanceCredential>>(`${endpoints.hrEmployees}/${employeeId}/credentials`, payload).then((r) => r.data.data);

export const updateEmployeeCredentialStatus = (employeeId: number, credentialId: number, payload: { status: string; revocation_reason?: string; expected_version?: number }) =>
    apiClient.patch<ApiResource<import('./hrTypes').HrEmployeeAttendanceCredential>>(`${endpoints.hrEmployees}/${employeeId}/credentials/${credentialId}/status`, payload).then((r) => r.data.data);

export const deleteEmployeeCredential = (employeeId: number, credentialId: number, expectedVersion?: number) =>
    apiClient.delete(`${endpoints.hrEmployees}/${employeeId}/credentials/${credentialId}`, expectedVersion !== undefined ? { data: { expected_version: expectedVersion } } : undefined).then((r) => r.data);

export const listAttendanceGeofences = (params?: { page?: number; per_page?: number }) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceGeofence>>(endpoints.hrAttendanceGeofences, { params }).then((r) => normalizePaginated(r.data));

export const createAttendanceGeofence = (payload: import('./hrTypes').HrAttendanceGeofencePayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceGeofence>>(endpoints.hrAttendanceGeofences, payload).then((r) => r.data.data);

export const updateAttendanceGeofence = (id: number, payload: Partial<import('./hrTypes').HrAttendanceGeofencePayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrAttendanceGeofence>>(`${endpoints.hrAttendanceGeofences}/${id}`, payload).then((r) => r.data.data);

export const deleteAttendanceGeofence = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.hrAttendanceGeofences}/${id}`, { data: { expected_version: expectedVersion } });

export const listAttendanceKiosks = (params?: { page?: number; per_page?: number }) =>
    apiClient.get<LaravelPaginator<import('./hrTypes').HrAttendanceKiosk>>(endpoints.hrAttendanceKiosks, { params }).then((r) => normalizePaginated(r.data));

export const createAttendanceKiosk = (payload: import('./hrTypes').HrAttendanceKioskPayload) =>
    apiClient.post<ApiResource<import('./hrTypes').HrAttendanceKiosk>>(endpoints.hrAttendanceKiosks, payload).then((r) => r.data.data);

export const updateAttendanceKiosk = (id: number, payload: Partial<import('./hrTypes').HrAttendanceKioskPayload> & { expected_version: number }) =>
    apiClient.put<ApiResource<import('./hrTypes').HrAttendanceKiosk>>(`${endpoints.hrAttendanceKiosks}/${id}`, payload).then((r) => r.data.data);

export const deleteAttendanceKiosk = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.hrAttendanceKiosks}/${id}`, { data: { expected_version: expectedVersion } });
