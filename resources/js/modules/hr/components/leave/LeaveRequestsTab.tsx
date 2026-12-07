/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useCallback, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { businessDateInputValue, formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { exportDocument } from '@/shared/utils/reportExport';
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { HrLeaveTypeSelect } from '../HrLeaveTypeSelect';
import { extractHrApiError } from '../roster/rosterError';
import {
    actionLeaveRequest,
    applyLeave,
    cancelLeaveRequest,
    leaveAttachmentDownloadUrl,
    listLeaveBalances,
    listLeaveRequests,
    searchLeaveAttachments,
} from '../../hrApi';
import {
    getLeaveDurationTypeLabel,
    LEAVE_DURATION_TYPE_OPTIONS,
    LEAVE_REQUEST_STATUS_OPTIONS,
} from '../../hrConstants';
import type {
    EmployeeIdentity,
    HrLeaveRequest,
    HrLeaveType,
    LeaveDurationType,
} from '../../hrTypes';

interface LeaveRequestsTabProps {
    canApply: boolean;
    canManage: boolean;
}

export function LeaveRequestsTab({ canApply, canManage }: LeaveRequestsTabProps) {
    const [selectedEmployee, setSelectedEmployee] = useState<EmployeeIdentity | null>(null);
    const [statusFilter, setStatusFilter] = useState('');
    const [yearInput, setYearInput] = useState(() => businessDateInputValue().slice(0, 4));
    const [calendarYear, setCalendarYear] = useState(() => Number(yearInput));
    const [balancePage, setBalancePage] = useState(1);
    const [page, setPage] = useState(1);
    const [error, setError] = useState<string | null>(null);

    // Apply Leave Modal
    const [showApplyModal, setShowApplyModal] = useState(false);
    const [applyEmployee, setApplyEmployee] = useState<EmployeeIdentity | null>(null);
    const [selectedLeaveType, setSelectedLeaveType] = useState<HrLeaveType | null>(null);
    const [startDate, setStartDate] = useState(() => businessDateInputValue());
    const [endDate, setEndDate] = useState(() => businessDateInputValue());
    const [durationType, setDurationType] = useState<LeaveDurationType>('full_day');
    const [totalDays, setTotalDays] = useState('1.00');
    const [reason, setReason] = useState('');
    const [attachment, setAttachment] = useState<NamedResource | null>(null);
    const [attachmentFile, setAttachmentFile] = useState<File>();
    const [attachmentSource, setAttachmentSource] = useState<'upload' | 'existing'>('upload');
    const [applyModalError, setApplyModalError] = useState<string | null>(null);
    const [submittingApply, setSubmittingApply] = useState(false);

    // Cancel Leave Modal
    const [cancellingRequest, setCancellingRequest] = useState<HrLeaveRequest | null>(null);
    const [cancelReason, setCancelReason] = useState('');
    const [cancelModalError, setCancelModalError] = useState<string | null>(null);
    const [submittingCancel, setSubmittingCancel] = useState(false);

    const searchAttachments = useCallback((params: LookupLoadParams) =>
        applyEmployee ? searchLeaveAttachments(applyEmployee.id, params) : Promise.resolve({ data: [] }), [applyEmployee]);

    const balanceList = useApi((signal) => listLeaveBalances({
        employee_id: selectedEmployee?.id,
        calendar_year: calendarYear,
        page: balancePage,
        per_page: 24,
    }, signal), [selectedEmployee?.id, calendarYear, balancePage]);

    const requestList = useApi((signal) => listLeaveRequests({
        employee_id: selectedEmployee?.id,
        status: statusFilter || undefined,
        page,
        per_page: 25,
    }, signal), [selectedEmployee?.id, statusFilter, page]);

    const refreshLists = () => {
        balanceList.reload();
        requestList.reload();
    };

    const openApplyModal = () => {
        setApplyEmployee(canManage ? selectedEmployee : null);
        setSelectedLeaveType(null);
        setStartDate(businessDateInputValue());
        setEndDate(businessDateInputValue());
        setDurationType('full_day');
        setTotalDays('1.00');
        setReason('');
        setAttachment(null);
        setAttachmentFile(undefined);
        setAttachmentSource('upload');
        setApplyModalError(null);
        setShowApplyModal(true);
    };

    const handleApplySubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!applyEmployee || !selectedLeaveType || submittingApply) return;
        setSubmittingApply(true);
        setApplyModalError(null);
        try {
            await applyLeave({
                employee_id: applyEmployee.id,
                leave_type_id: selectedLeaveType.id,
                start_date: startDate,
                end_date: durationType === 'full_day' ? endDate : startDate,
                total_days: durationType === 'custom_hours' ? totalDays : undefined,
                duration_type: durationType,
                attachment_document_id: attachment?.id,
                attachment_file: attachmentFile,
                reason,
            });
            setShowApplyModal(false);
            refreshLists();
            setPage(1);
        } catch (err) {
            setApplyModalError(extractHrApiError(err, 'Leave application failed'));
        } finally {
            setSubmittingApply(false);
        }
    };

    const handleAction = async (req: HrLeaveRequest, approve: boolean) => {
        setError(null);
        try {
            await actionLeaveRequest(req.id, approve, undefined, req.row_version);
            refreshLists();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to action leave request'));
        }
    };

    const openCancelModal = (req: HrLeaveRequest) => {
        setCancellingRequest(req);
        setCancelReason('');
        setCancelModalError(null);
    };

    const handleCancelSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!cancellingRequest || submittingCancel) return;
        setSubmittingCancel(true);
        setCancelModalError(null);
        try {
            await cancelLeaveRequest(cancellingRequest.id, cancelReason, cancellingRequest.row_version);
            setCancellingRequest(null);
            refreshLists();
        } catch (err) {
            setCancelModalError(extractHrApiError(err, 'Cancellation failed'));
        } finally {
            setSubmittingCancel(false);
        }
    };

    return (
        <div className="space-y-6">
            {/* Filter & Action Bar */}
            <div className="flex flex-wrap items-end justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                <div className="flex flex-wrap items-end gap-4">
                    {canManage && (
                        <div className="w-full sm:w-64">
                            <EmployeeLookupSelect
                                label="Filter by Employee"
                                value={selectedEmployee}
                                onChange={(emp) => {
                                    setSelectedEmployee(emp);
                                    setBalancePage(1);
                                    setPage(1);
                                }}
                            />
                        </div>
                    )}
                    <Input label="Balance year" type="number" min={2000} max={2100} value={yearInput}
                        onChange={(event) => {
                            setYearInput(event.target.value);
                            const year = Number(event.target.value);
                            if (Number.isInteger(year) && year >= 2000 && year <= 2100) {
                                setCalendarYear(year);
                                setBalancePage(1);
                            }
                        }}
                        onBlur={() => setYearInput(String(calendarYear))}
                    />
                    <Select label="Request status" value={statusFilter} placeholder="All statuses" options={[...LEAVE_REQUEST_STATUS_OPTIONS]}
                        onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }}
                    />
                    {(selectedEmployee || statusFilter || yearInput !== businessDateInputValue().slice(0, 4)) && (
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setSelectedEmployee(null);
                                setBalancePage(1);
                                setStatusFilter('');
                                const currentYear = businessDateInputValue().slice(0, 4);
                                setYearInput(currentYear);
                                setCalendarYear(Number(currentYear));
                                setPage(1);
                            }}
                        >
                            Clear Filters
                        </Button>
                    )}
                </div>
                {canApply && (
                    <Button variant="primary" onClick={openApplyModal}>
                        + Apply for Leave
                    </Button>
                )}
            </div>

            {error && (
                <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                    {error}
                </div>
            )}

            <h2 className="text-base font-semibold text-slate-900">Leave balances</h2>
            <ErrorAlert error={balanceList.error} inline />
            {balanceList.loading && <LoadingState label="Loading leave balances..." />}
            {!balanceList.loading && !balanceList.error && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                {(balanceList.data?.data.length ?? 0) === 0 ? (
                    <div className="col-span-full rounded-lg border border-gray-200 bg-white p-6 text-center text-sm text-gray-500 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        No leave balances for {calendarYear}.
                    </div>
                ) : (
                    balanceList.data?.data.map((b) => (
                        <div
                            key={b.id}
                            className="rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:shadow-md dark:border-gray-700 dark:bg-gray-800"
                        >
                            <div className="flex items-center justify-between">
                                <span className="font-semibold text-gray-800 dark:text-gray-100">
                                    {b.leave_type?.name}
                                    {!selectedEmployee && b.employee?.display_name ? (
                                        <span className="block text-xs font-normal text-gray-500">{b.employee.display_name}</span>
                                    ) : null}
                                </span>
                                <span
                                    className="h-3 w-3 shrink-0 rounded-full"
                                    style={{ backgroundColor: b.leave_type?.color || '#10B981' }}
                                />
                            </div>
                            <div className="mt-4 flex items-baseline justify-between">
                                <div className="text-3xl font-extrabold text-gray-900 dark:text-gray-100">
                                    {b.current_balance} <span className="text-sm font-normal text-gray-500">days</span>
                                </div>
                                <div className="text-xs text-gray-400">Quota: {b.accrued_days}</div>
                            </div>
                            <div className="mt-3 flex justify-between border-t border-gray-100 pt-2 text-xs text-gray-500 dark:border-gray-700">
                                <span>Used: {b.used_days}</span>
                                <span>Pending: {b.pending_approval_days}</span>
                            </div>
                            {b.carryover && (
                                <div className="mt-2 text-xs text-gray-500">
                                    Carried in {b.carryover.days} days. Use before {formatBusinessDate(b.carryover.expires_on)}.
                                    {Number(b.carryover.expired_days) > 0 && <div>Expired {b.carryover.expired_days} days.</div>}
                                </div>
                            )}
                            {Number(b.transferred_days) > 0 && (
                                <p className="mt-2 text-xs text-gray-500">Transferred {Number(b.transferred_days).toFixed(2)} days to {b.calendar_year + 1}.</p>
                            )}
                        </div>
                    ))
                )}
            </div>
            )}
            <Pagination meta={balanceList.data?.meta} onPageChange={setBalancePage} disabled={balanceList.loading} />

            {/* Requests Table */}
            <div className="rounded-lg border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div className="border-b border-gray-200 p-4 dark:border-gray-700">
                    <h3 className="text-base font-semibold text-gray-900 dark:text-gray-100">Leave requests</h3>
                </div>
                <ErrorAlert error={requestList.error} inline />
                {requestList.loading ? (
                    <LoadingState label="Loading requests..." />
                ) : !requestList.error && (
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                            <thead className="bg-gray-50 dark:bg-gray-900">
                                <tr>
                                    <th className="px-4 py-3 text-left text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Employee</th>
                                    <th className="px-4 py-3 text-left text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Leave Type</th>
                                    <th className="px-4 py-3 text-left text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Duration</th>
                                    <th className="px-4 py-3 text-right text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Days</th>
                                    <th className="px-4 py-3 text-left text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Reason</th>
                                    <th className="px-4 py-3 text-center text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Status</th>
                                    <th className="px-4 py-3 text-center text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                {(requestList.data?.data.length ?? 0) === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="py-8 text-center text-sm text-gray-500">
                                            No leave requests submitted.
                                        </td>
                                    </tr>
                                ) : (
                                    requestList.data?.data.map((req) => (
                                        <tr key={req.id} className="hover:bg-gray-50 dark:hover:bg-gray-750">
                                            <td className="whitespace-nowrap px-4 py-3 text-sm font-medium text-gray-900 dark:text-gray-100">
                                                {req.employee?.display_name}
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                                <span
                                                    className="inline-block rounded px-2 py-0.5 text-xs font-medium text-white"
                                                    style={{ backgroundColor: req.leave_type?.color || '#10B981' }}
                                                >
                                                    {req.leave_type?.name}
                                                </span>
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                                {formatBusinessDate(req.start_date.slice(0, 10))}
                                                {req.start_date !== req.end_date && ` to ${formatBusinessDate(req.end_date.slice(0, 10))}`}
                                                {req.duration_type !== 'full_day' && (
                                                    <div className="text-xs text-gray-400">{getLeaveDurationTypeLabel(req.duration_type)}</div>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-right text-sm font-semibold text-gray-900 dark:text-gray-100">
                                                {req.total_days}
                                            </td>
                                            <td className="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                                {req.reason}
                                                {req.status === 'cancelled' && (req.cancellation || req.action_notes) && (
                                                    <details className="mt-2 min-w-36 space-y-1 text-xs text-slate-600">
                                                        <summary className="cursor-pointer font-medium text-blue-700">Cancellation details</summary>
                                                        <p>{req.cancellation?.reason ?? req.action_notes}</p>
                                                        {req.cancellation && (
                                                            <p>
                                                                {req.cancellation.actor && `${req.cancellation.actor.first_name} ${req.cancellation.actor.last_name ?? ''} · `}
                                                                {formatBusinessDateTime(req.cancellation.cancelled_at)}
                                                            </p>
                                                        )}
                                                        {req.cancellation?.previous_status === 'approved' && req.action_notes && (
                                                            <div>
                                                                <p className="font-medium">Approval note</p>
                                                                <p>{req.action_notes}</p>
                                                            </div>
                                                        )}
                                                    </details>
                                                )}
                                                {req.can_download_attachment && (
                                                    <div><Button variant="ghost" size="sm" onClick={() => exportDocument(leaveAttachmentDownloadUrl(req.id), 'bin')}>
                                                        Download supporting document
                                                    </Button></div>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-center">
                                                <StatusBadge status={req.status} />
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-center text-sm">
                                                <div className="flex justify-center gap-2">
                                                    {canManage && req.status === 'pending' && (
                                                        <>
                                                            <Button size="sm" variant="primary" onClick={() => handleAction(req, true)}>
                                                                Approve
                                                            </Button>
                                                            <Button size="sm" variant="danger" onClick={() => handleAction(req, false)}>
                                                                Reject
                                                            </Button>
                                                        </>
                                                    )}
                                                    {(canApply || canManage) && (req.status === 'pending' || req.status === 'approved') && (
                                                        <Button size="sm" variant="secondary" onClick={() => openCancelModal(req)}>
                                                            Cancel
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={requestList.data?.meta} onPageChange={setPage} disabled={requestList.loading} />
            </div>

            {/* Modal: Apply for Leave */}
            <Modal open={showApplyModal} onClose={() => { if (!submittingApply) setShowApplyModal(false); }} title="Apply for Leave">
                <form onSubmit={handleApplySubmit} className="space-y-4">
                    {applyModalError && (
                        <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                            {applyModalError}
                        </div>
                    )}
                    <EmployeeLookupSelect
                        label="Employee"
                        value={applyEmployee}
                        onChange={(employee) => {
                            setApplyEmployee(employee);
                            setAttachment(null);
                            setAttachmentFile(undefined);
                        }}
                        selfOnly={!canManage}
                    />
                    <HrLeaveTypeSelect
                        label="Leave Type"
                        value={selectedLeaveType}
                        onChange={(type) => { setSelectedLeaveType(type); setDurationType('full_day'); }}
                        activeOnly
                    />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input type="date" label="Start date" value={startDate} onChange={(event) => {
                            setStartDate(event.target.value);
                            if (event.target.value > endDate) setEndDate(event.target.value);
                        }} required />
                        <Input type="date" label="End date" value={durationType === 'full_day' ? endDate : startDate}
                            onChange={(event) => setEndDate(event.target.value)} min={startDate}
                            disabled={durationType !== 'full_day'} required />
                        <Select label="Duration" value={durationType} placeholder={null}
                            onChange={(event) => setDurationType(event.target.value as LeaveDurationType)}
                            options={LEAVE_DURATION_TYPE_OPTIONS.filter((option) => option.value === 'full_day'
                                || (option.value === 'custom_hours' ? selectedLeaveType?.allow_hourly : selectedLeaveType?.allow_half_day))}
                        />
                        {durationType === 'custom_hours' && (
                            <Input label="Day fraction" type="number" step="0.01" min="0.01" max="1.00" value={totalDays}
                                onChange={(event) => setTotalDays(event.target.value)} required />
                        )}
                    </div>
                    {selectedLeaveType && (
                        <fieldset className="min-w-0 space-y-3 rounded-xl border border-slate-200 p-4">
                            <legend className="px-1 text-sm font-semibold text-slate-900">Supporting document</legend>
                            {selectedLeaveType.requires_attachment && (
                                <p className="text-sm text-slate-600">Required for {selectedLeaveType.attachment_mandatory_after_days} or more leave days.</p>
                            )}
                            <Select label="Document source" value={attachmentSource} placeholder={null} options={[
                                { value: 'upload', label: 'Upload a file' },
                                { value: 'existing', label: 'Choose an employee document' },
                            ]} onChange={(event) => {
                                setAttachmentSource(event.target.value as 'upload' | 'existing');
                                setAttachment(null);
                                setAttachmentFile(undefined);
                            }} />
                            {attachmentSource === 'upload' ? (
                                <Input key={applyEmployee?.id} label="Supporting file" type="file" accept=".pdf,.jpg,.jpeg,.png"
                                    onChange={(event) => setAttachmentFile(event.target.files?.[0])}
                                    hint="PDF, JPEG, or PNG, up to 10 MB." />
                            ) : (
                                <LookupSelect label="Employee document" value={attachment} onChange={setAttachment}
                                    search={searchAttachments} disabled={!applyEmployee} loadOnOpen minSearchLength={0} />
                            )}
                        </fieldset>
                    )}
                    <Textarea label="Reason" rows={2} value={reason} onChange={(event) => setReason(event.target.value)} required />
                    <div className="flex justify-end gap-2 pt-2">
                        <Button variant="secondary" disabled={submittingApply} onClick={() => setShowApplyModal(false)}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            type="submit"
                            disabled={submittingApply || !applyEmployee || !selectedLeaveType || !reason.trim()}
                        >
                            {submittingApply ? 'Submitting...' : 'Submit Application'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Cancel Leave Request */}
            <Modal
                open={cancellingRequest !== null}
                onClose={() => setCancellingRequest(null)}
                title="Cancel Leave Request"
                closeDisabled={submittingCancel}
            >
                <form onSubmit={handleCancelSubmit} className="space-y-4">
                    {cancelModalError && (
                        <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                            {cancelModalError}
                        </div>
                    )}
                    {cancellingRequest && (
                        <p className="text-sm text-gray-600 dark:text-gray-300">
                            Cancel leave for <strong>{cancellingRequest.employee?.display_name}</strong> ({formatBusinessDate(cancellingRequest.start_date.slice(0, 10))}
                            {cancellingRequest.start_date !== cancellingRequest.end_date && ` to ${formatBusinessDate(cancellingRequest.end_date.slice(0, 10))}`})?
                        </p>
                    )}
                    <Textarea label="Cancellation reason" rows={2} value={cancelReason}
                        onChange={(event) => setCancelReason(event.target.value)} required />
                    <div className="flex justify-end gap-2 pt-2">
                        <Button variant="secondary" disabled={submittingCancel} onClick={() => setCancellingRequest(null)}>
                            Close
                        </Button>
                        <Button variant="danger" type="submit" disabled={submittingCancel || !cancelReason.trim()}>
                            {submittingCancel ? 'Cancelling...' : 'Confirm Cancel'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
