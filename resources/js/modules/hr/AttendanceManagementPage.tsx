/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { AccessDeniedPage } from '@/app/errors/AccessDeniedPage';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { TabPanel, Tabs, type TabItem } from '@/shared/components/Tabs';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { humanize } from '@/shared/utils/object';
import { AttendanceAdjustmentHistory } from './components/attendance/AttendanceAdjustmentHistory';
import { GeofencesAndKiosksTab } from './components/attendance/GeofencesAndKiosksTab';
import { EmployeeLookupSelect } from './components/EmployeeLookupSelect';
import { KioskPunchForm, kioskTokenFromLocation } from './components/KioskPunchForm';
import {
    actionAttendanceRegularization,
    cancelAttendanceRegularization,
    commitAttendanceImport,
    directAdjustAttendanceRecord,
    getKioskQrToken,
    listAttendanceAnomalies,
    listAttendanceKiosks,
    listAttendanceRecords,
    listAttendanceRegularizations,
    lockAttendancePeriod,
    previewAttendanceImport,
    punchAttendance,
    quickResolveAttendanceAnomaly,
    requestAttendanceRegularization,
    scanAttendanceAnomalies,
    recalculateAttendanceFromPunches,
} from './hrApi';
import { hrPermissions } from './hrPermissions';
import type {
    BatchImportPreview,
    EmployeeIdentity,
    HrAttendanceKiosk,
    HrAttendanceRecord,
    HrAttendanceRegularization,
} from './hrTypes';

type ActiveTab = 'records' | 'regularizations' | 'anomalies' | 'kiosk' | 'geofences' | 'import';

const adjustedStatusOptions = ['present', 'late', 'half_day', 'absent', 'on_leave', 'rest_day', 'holiday']
    .map((status) => ({ value: status, label: humanize(status) }));

export default function AttendanceManagementPage() {
    const auth = useAuth();
    const canView = hasPermission(auth, hrPermissions.attendanceView);
    const canManage = hasPermission(auth, hrPermissions.attendanceManage);
    const canPunch = hasPermission(auth, hrPermissions.attendancePunch);
    const canRegularize = hasPermission(auth, hrPermissions.attendanceRegularize);
    const canChooseEmployee = hasPermission(auth, hrPermissions.employeesView);
    const { confirm, confirmDialog } = useConfirmDialog();
    const tabsId = useId();

    const [activeTab, setActiveTab] = useState<ActiveTab>(() => kioskTokenFromLocation() ? 'kiosk' : 'records');

    // Filter states
    const [startDate, setStartDate] = useState(() => businessDateInputValue(new Date(), undefined, -7));
    const [endDate, setEndDate] = useState(() => businessDateInputValue());
    const [range, setRange] = useState(() => ({ start_date: startDate, end_date: endDate }));
    const [filteredEmployee, setFilteredEmployee] = useState<EmployeeIdentity | null>(null);
    const [selectedEmployee, setSelectedEmployee] = useState<EmployeeIdentity | null>(null);

    // Records data
    const [recordsPage, setRecordsPage] = useState(1);
    const [anomaliesPage, setAnomaliesPage] = useState(1);
    const [regularizationsPage, setRegularizationsPage] = useState(1);
    const [kiosks, setKiosks] = useState<HrAttendanceKiosk[]>([]);
    const [captureBusy, setCaptureBusy] = useState(false);
    const [captureMessage, setCaptureMessage] = useState<string | null>(null);
    const [scanning, setScanning] = useState(false);
    const [scanDate, setScanDate] = useState(() => businessDateInputValue(new Date(), undefined, -1));
    const [scanResult, setScanResult] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [modalError, setModalError] = useState<ApiError | null>(null);
    const [lockSuccessMessage, setLockSuccessMessage] = useState<string | null>(null);

    // Modals
    const [showRegularizeModal, setShowRegularizeModal] = useState(false);
    const [showAdjustModal, setShowAdjustModal] = useState(false);
    const [showQuickResolveModal, setShowQuickResolveModal] = useState(false);
    const [showLockModal, setShowLockModal] = useState(false);
    const [lockStartDate, setLockStartDate] = useState(() => businessDateInputValue(new Date(), undefined, -7));
    const [lockEndDate, setLockEndDate] = useState(() => businessDateInputValue());
    const [lockSubmitting, setLockSubmitting] = useState(false);
    const [selectedRecordForAdjust, setSelectedRecordForAdjust] = useState<HrAttendanceRecord | null>(null);
    const [selectedRecordForReview, setSelectedRecordForReview] = useState<HrAttendanceRecord | null>(null);
    const [selectedRecordForQuickResolve, setSelectedRecordForQuickResolve] = useState<HrAttendanceRecord | null>(null);

    // Regularize form
    const [regDate, setRegDate] = useState(() => businessDateInputValue());
    const [regType, setRegType] = useState<'missing_in' | 'missing_out' | 'both_missing' | 'incorrect_time' | 'forgot_to_punch' | 'on_duty'>('forgot_to_punch');
    const [regInTime, setRegInTime] = useState('');
    const [regOutTime, setRegOutTime] = useState('');
    const [regOutDate, setRegOutDate] = useState('');
    const [regReason, setRegReason] = useState('forgot_to_punch');
    const [regNotes, setRegNotes] = useState('');
    const [submittingRegularization, setSubmittingRegularization] = useState(false);

    // Quick resolve form
    const [quickInTime, setQuickInTime] = useState('');
    const [quickOutTime, setQuickOutTime] = useState('');
    const [quickReason, setQuickReason] = useState('');

    // Direct adjust form
    const [adjustStatus, setAdjustStatus] = useState<string>('present');
    const [adjustWorkedMinutes, setAdjustWorkedMinutes] = useState<number>(480);
    const [adjustOtMinutes, setAdjustOtMinutes] = useState<number>(0);
    const [adjustReason, setAdjustReason] = useState<string>('');
    const [adjustSubmitting, setAdjustSubmitting] = useState(false);
    const [reviewReason, setReviewReason] = useState('');
    const [reviewSubmitting, setReviewSubmitting] = useState(false);
    const [attendanceChangeMessage, setAttendanceChangeMessage] = useState<string | null>(null);

    // Dynamic QR Kiosk Terminal state
    const [selectedKioskId, setSelectedKioskId] = useState<number | null>(null);
    const [kioskToken, setKioskToken] = useState<string | null>(null);
    const [kioskExpiresIn, setKioskExpiresIn] = useState<number>(0);
    const [kioskError, setKioskError] = useState<string | null>(null);

    // Batch File Import state
    const [importFile, setImportFile] = useState<File | null>(null);
    const [importCsvContent, setImportCsvContent] = useState<string>('');
    const [importPreview, setImportPreview] = useState<BatchImportPreview | null>(null);
    const [importLoading, setImportLoading] = useState(false);
    const [importSuccessMessage, setImportSuccessMessage] = useState<string | null>(null);
    const importFileInput = useRef<HTMLInputElement>(null);

    const attendanceRecords = useApi((signal) => listAttendanceRecords({
        ...range,
        employee_id: filteredEmployee?.id,
        page: recordsPage,
    }, signal), [range, filteredEmployee?.id, recordsPage], canView);
    const attendanceAnomalies = useApi((signal) => listAttendanceAnomalies({ page: anomaliesPage }, signal),
        [anomaliesPage], canView && activeTab === 'anomalies');
    const attendanceRegularizations = useApi((signal) => listAttendanceRegularizations({ page: regularizationsPage }, signal),
        [regularizationsPage], canView && activeTab === 'regularizations' && (canRegularize || canManage));
    const { loading, reload: fetchRecords } = attendanceRecords;
    const { reload: fetchAnomalies } = attendanceAnomalies;
    const { reload: fetchRegularizations } = attendanceRegularizations;
    const records = attendanceRecords.data?.data ?? [];
    const anomalies = attendanceAnomalies.data?.data ?? [];
    const regularizations = attendanceRegularizations.data?.data ?? [];

    const fetchKiosks = useCallback(() => {
        listAttendanceKiosks({ per_page: 100 })
            .then((res) => {
                const data = res.data.filter((kiosk) => kiosk.is_active);
                setKioskError(null);
                setKiosks(data);
                setSelectedKioskId((prev) => data.some(({ id }) => id === prev) ? prev : data[0]?.id ?? null);
            })
            .catch((requestError: unknown) => setKioskError(toApiError(requestError).message));
    }, []);

    useEffect(() => {
        if (canView && canManage && activeTab === 'kiosk') fetchKiosks();
    }, [activeTab, canView, canManage, fetchKiosks]);

    // Dynamic Kiosk Timer
    useEffect(() => {
        if (activeTab !== 'kiosk' || !selectedKioskId || !canManage) return;

        let cancelled = false;
        let refreshTimer: number | undefined;
        let expiresAt = 0;
        const refreshQr = () => {
            getKioskQrToken(selectedKioskId)
                .then((data) => {
                    if (cancelled) return;
                    setKioskError(null);
                    setKioskToken(data.token);
                    setKioskExpiresIn(data.expires_in_seconds);
                    expiresAt = Date.now() + data.expires_in_seconds * 1000;
                    refreshTimer = window.setTimeout(refreshQr, data.expires_in_seconds * 1000 + 250);
                })
                .catch(() => {
                    if (cancelled) return;
                    setKioskToken(null);
                    setKioskError('Could not refresh the kiosk QR code. Retrying…');
                    refreshTimer = window.setTimeout(refreshQr, 5000);
                });
        };

        refreshQr();
        const interval = window.setInterval(() => {
            if (expiresAt > 0) setKioskExpiresIn(Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000)));
        }, 250);

        return () => {
            cancelled = true;
            window.clearInterval(interval);
            window.clearTimeout(refreshTimer);
        };
    }, [activeTab, selectedKioskId, canManage]);

    if (!canView) return <AccessDeniedPage />;

    const tabs: TabItem<ActiveTab>[] = [
        { id: 'records', label: 'Daily Records' },
        { id: 'anomalies', label: 'Attendance Anomalies', badge: attendanceAnomalies.data?.meta?.total || undefined },
    ];
    if (canRegularize || canManage) tabs.push({ id: 'regularizations', label: 'Regularization Requests', badge: attendanceRegularizations.data?.meta?.total || undefined });
    if (canPunch || canManage) tabs.push({ id: 'kiosk', label: 'QR Kiosk' });
    tabs.push({ id: 'geofences', label: 'Geofences & Kiosks' });
    if (canManage) tabs.push({ id: 'import', label: 'Import' });
    const currentTab = tabs.some(({ id }) => id === activeTab) ? activeTab : 'records';

    const handlePunch = async (type: string) => {
        if (captureBusy) return;
        setCaptureMessage(null);
        setError(null);
        if (!selectedEmployee) {
            setError('Please select an employee to record punch.');
            return;
        }
        setCaptureBusy(true);
        try {
            const punch = await punchAttendance({
                employee_id: selectedEmployee.id,
                punch_type: type,
            });
            setCaptureMessage(punch.is_ignored ? 'Duplicate punch skipped.' : 'Punch recorded.');
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            setError(toApiError(err).message);
        } finally {
            setCaptureBusy(false);
        }
    };

    const handleRegularizeSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedEmployee || submittingRegularization || (!regInTime && !regOutTime)) return;
        setModalError(null);
        setSubmittingRegularization(true);
        try {
            await requestAttendanceRegularization({
                employee_id: selectedEmployee.id,
                attendance_date: regDate,
                regularization_type: regType,
                reason_code: regReason,
                employee_notes: regNotes,
                proposed_clock_in: regInTime ? `${regDate} ${regInTime}:00` : undefined,
                proposed_clock_out: regOutTime ? `${regOutDate || regDate} ${regOutTime}:00` : undefined,
            });
            setShowRegularizeModal(false);
            setRegInTime('');
            setRegOutTime('');
            setRegOutDate('');
            setRegNotes('');
            fetchRecords();
            fetchRegularizations();
            fetchAnomalies();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setSubmittingRegularization(false);
        }
    };

    const handleActionRegularization = async (reg: HrAttendanceRegularization, approve: boolean) => {
        setError(null);
        try {
            await actionAttendanceRegularization(reg.id, approve, undefined, reg.row_version);
            fetchRegularizations();
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            setError(toApiError(err).message);
        }
    };

    const handleCancelRegularization = async (reg: HrAttendanceRegularization) => {
        const confirmed = await confirm({
            title: 'Cancel Regularization',
            message: `Withdraw pending regularization request for ${formatBusinessDate(reg.attendance_date.slice(0, 10))}?`,
            confirmLabel: 'Withdraw Request',
            danger: true,
        });
        if (!confirmed) return;
        setError(null);
        try {
            await cancelAttendanceRegularization(reg.id, reg.row_version);
            fetchRegularizations();
            fetchRecords();
        } catch (err: unknown) {
            setError(toApiError(err).message);
        }
    };

    const handleDirectAdjustSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedRecordForAdjust || adjustSubmitting || !adjustReason.trim()) return;
        setModalError(null);
        setAttendanceChangeMessage(null);
        setAdjustSubmitting(true);
        try {
            await directAdjustAttendanceRecord(selectedRecordForAdjust.id, {
                new_status: adjustStatus,
                new_worked_minutes: Number(adjustWorkedMinutes),
                new_overtime_minutes: Number(adjustOtMinutes),
                adjustment_reason: adjustReason.trim(),
                expected_version: selectedRecordForAdjust.row_version,
            });
            setShowAdjustModal(false);
            setAttendanceChangeMessage('Attendance adjustment saved.');
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            const failure = toApiError(err);
            setModalError(failure);
            if (failure.status === 409) fetchRecords();
        } finally {
            setAdjustSubmitting(false);
        }
    };

    const handleUseRecordedPunches = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedRecordForReview || !selectedRecordForReview.manual_override_exists || reviewSubmitting
            || modalError?.status === 409 || !reviewReason.trim()) return;
        setModalError(null);
        setAttendanceChangeMessage(null);
        setReviewSubmitting(true);
        try {
            await recalculateAttendanceFromPunches(selectedRecordForReview.id, selectedRecordForReview.row_version, reviewReason.trim());
            setSelectedRecordForReview(null);
            setAttendanceChangeMessage('Attendance recalculated from recorded punches.');
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            const failure = toApiError(err);
            setModalError(failure);
            if (failure.status === 409) fetchRecords();
        } finally {
            setReviewSubmitting(false);
        }
    };

    const handleQuickResolveSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedRecordForQuickResolve) return;
        setModalError(null);
        try {
            await quickResolveAttendanceAnomaly(selectedRecordForQuickResolve.id, {
                in_time: quickInTime || undefined,
                out_time: quickOutTime || undefined,
                resolution_reason: quickReason,
                expected_version: selectedRecordForQuickResolve.row_version,
            });
            setShowQuickResolveModal(false);
            setSelectedRecordForQuickResolve(null);
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        }
    };

    const handleLockPeriodSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!canManage || lockSubmitting) return;
        setLockSubmitting(true);
        setModalError(null);
        setLockSuccessMessage(null);
        try {
            const res = await lockAttendancePeriod({
                start_date: lockStartDate,
                end_date: lockEndDate,
            });
            setShowLockModal(false);
            setLockSuccessMessage(`Closed attendance from ${lockStartDate} to ${lockEndDate}. Finalized ${res.locked_count} existing records.`);
            fetchRecords();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setLockSubmitting(false);
        }
    };

    const handleScanAnomalies = async () => {
        if (!scanDate || scanDate > businessDateInputValue()) return;
        setScanning(true);
        setError(null);
        setScanResult(null);
        try {
            const result = await scanAttendanceAnomalies({ date: scanDate });
            setScanResult(`Scanned ${result.total_scanned} records for ${formatBusinessDate(scanDate)}. Found ${result.anomalies_detected} anomalies.`);
            fetchAnomalies();
            fetchRecords();
        } catch (err: unknown) {
            setError(toApiError(err).message);
        } finally {
            setScanning(false);
        }
    };

    const handlePreviewImport = async () => {
        setImportLoading(true);
        setError(null);
        setImportSuccessMessage(null);
        setImportPreview(null);
        try {
            const preview = await previewAttendanceImport({
                file: importFile ?? undefined,
                csv_content: importCsvContent || undefined,
            });
            setImportPreview(preview);
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Failed to parse import preview');
        } finally {
            setImportLoading(false);
        }
    };

    const clearImportFile = () => {
        setImportFile(null);
        setImportPreview(null);
        if (importFileInput.current) importFileInput.current.value = '';
    };

    const handleCommitImport = async () => {
        if (!importPreview || importPreview.valid_rows === 0 || importPreview.invalid_rows > 0) return;
        setImportLoading(true);
        setError(null);
        try {
            const result = await commitAttendanceImport(
                importFile
                    ? { file: importFile }
                    : {
                        file_name: 'manual_paste.csv',
                        csv_content: importCsvContent,
                    },
            );
            setImportSuccessMessage(`Imported ${result.processed_rows} punches. Skipped ${result.skipped_rows} duplicates.`);
            clearImportFile();
            setImportCsvContent('');
            fetchRecords();
            fetchAnomalies();
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Commit failed');
        } finally {
            setImportLoading(false);
        }
    };

    return (
        <div className="min-w-0 space-y-5">
            <ContentHeader
                title="Attendance & Time Tracking"
                description="Review daily attendance, record punches, and correct time entries."
                actions={
                    <>
                        {canManage && (
                                <Button
                                    variant="secondary"
                                    onClick={() => {
                                        setModalError(null);
                                        setLockStartDate(range.start_date);
                                        setLockEndDate(range.end_date > businessDateInputValue() ? businessDateInputValue() : range.end_date);
                                        setShowLockModal(true);
                                    }}
                                >
                                    Lock Period
                                </Button>
                        )}
                        {canRegularize && (
                            <Button
                                variant="primary"
                                onClick={() => {
                                    setModalError(null);
                                    setShowRegularizeModal(true);
                                }}
                            >
                                Request Regularization
                            </Button>
                        )}
                    </>
                }
            />

            {error && (
                <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                    {error}
                </div>
            )}

            {lockSuccessMessage && (
                <div role="status" className="rounded-md border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                    {lockSuccessMessage}
                </div>
            )}

            {/* Quick Web Punch Widget */}
            {canPunch && (
                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div className="flex min-w-0 flex-1 flex-wrap items-end gap-4">
                            <div className="w-full sm:w-64">
                                <EmployeeLookupSelect
                                    label="Employee to clock"
                                    value={selectedEmployee}
                                    onChange={setSelectedEmployee}
                                    selfOnly={!canManage || !canChooseEmployee}
                                />
                            </div>
                            <div>
                                <span className="text-xs uppercase tracking-wider text-gray-500">Today's Date</span>
                                <div className="text-sm font-semibold text-gray-800 dark:text-gray-200">
                                    {formatBusinessDate(businessDateInputValue())}
                                </div>
                            </div>
                        </div>

                        <div className="flex flex-wrap gap-2">
                            <Button variant="primary" disabled={captureBusy}
                                onClick={() => handlePunch('in')}>
                                Clock In
                            </Button>
                            <Button variant="secondary" disabled={captureBusy}
                                onClick={() => handlePunch('break_out')}>
                                Start Break
                            </Button>
                            <Button variant="secondary" disabled={captureBusy}
                                onClick={() => handlePunch('break_in')}>
                                End Break
                            </Button>
                            <Button variant="secondary" disabled={captureBusy}
                                onClick={() => handlePunch('out')}>
                                Clock Out
                            </Button>
                        </div>
                    </div>
                    {captureMessage && <p className="mt-3 text-sm text-slate-700" role="status">{captureMessage}</p>}
                </div>
            )}

            <Tabs id={tabsId} tabs={tabs} active={currentTab}
                onChange={(tab) => {
                    if (tab !== currentTab && currentTab === 'kiosk') {
                        setKioskToken(null);
                        setKioskExpiresIn(0);
                        setKioskError(null);
                    }
                    setActiveTab(tab);
                }}
                ariaLabel="Attendance sections"
            />

            <TabPanel tabsId={tabsId} tabId="records" active={currentTab}>
                <div className="space-y-4">
                    <form className="flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs"
                        onSubmit={(event) => {
                            event.preventDefault();
                            setRecordsPage(1);
                            setRange({ start_date: startDate, end_date: endDate });
                        }}
                    >
                        <Input label="From" type="date" value={startDate} max={endDate || undefined} onChange={(event) => setStartDate(event.target.value)} required />
                        <Input label="To" type="date" value={endDate} min={startDate || undefined} onChange={(event) => setEndDate(event.target.value)} required />
                        {canChooseEmployee && (
                            <div className="w-full sm:w-64">
                                <EmployeeLookupSelect label="Filter by employee" value={filteredEmployee} onChange={(employee) => {
                                    setFilteredEmployee(employee);
                                    setRecordsPage(1);
                                }} />
                            </div>
                        )}
                        <Button type="submit" variant="secondary">Apply dates</Button>
                    </form>

                    <ErrorAlert error={attendanceRecords.error} inline />
                    {attendanceChangeMessage && <p role="status" className="text-sm text-slate-700 dark:text-slate-200">{attendanceChangeMessage}</p>}
                    {loading ? (
                        <LoadingState label="Loading attendance records..." />
                    ) : (
                        <div className="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-700">
                            <table role="table" aria-label="Daily attendance" className="block w-full text-left text-sm xl:table">
                                <thead role="rowgroup" className="sr-only bg-slate-50 dark:bg-slate-800 xl:not-sr-only xl:table-header-group">
                                    <tr role="row">
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Date</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Employee</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Shift</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Clock-in and clock-out</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Worked</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Overtime</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Status</th>
                                        <th role="columnheader" scope="col" className="px-4 py-3 text-right font-medium">Actions</th>
                                    </tr>
                                </thead>
                                <tbody role="rowgroup" className="block divide-y divide-slate-200 bg-white dark:divide-slate-700 dark:bg-slate-900 xl:table-row-group">
                                    {records.length === 0 ? (
                                        <tr role="row" className="block xl:table-row">
                                            <td role="cell" colSpan={8} className="block px-4 py-6 text-center text-slate-600 dark:text-slate-300 xl:table-cell">
                                                No attendance records found for this period.
                                            </td>
                                        </tr>
                                    ) : (
                                        records.map((r) => (
                                            <tr key={r.id} role="row" className="grid grid-cols-2 gap-3 p-4 xl:table-row xl:p-0">
                                                <td role="cell" className="col-span-2 font-medium xl:px-4 xl:py-3">
                                                    {formatBusinessDate(r.attendance_date.slice(0, 10))}
                                                </td>
                                                <th role="rowheader" scope="row" className="col-span-2 wrap-anywhere font-medium xl:px-4 xl:py-3">
                                                    {r.employee?.display_name ?? 'Unknown employee'}
                                                </th>
                                                <td role="cell" className="col-span-2 wrap-anywhere text-slate-700 dark:text-slate-300 xl:px-4 xl:py-3">
                                                    <span aria-hidden="true" className="block text-xs font-medium xl:hidden">Shift</span>
                                                    {r.shift?.name ?? 'Unassigned'}
                                                </td>
                                                <td role="cell" className="col-span-2 text-xs tabular-nums text-slate-700 dark:text-slate-300 xl:px-4 xl:py-3">
                                                    <span aria-hidden="true" className="block font-medium xl:hidden">Clock-in and clock-out</span>
                                                    <span className="block">{formatBusinessDateTime(r.first_punch_in, 'Clock-in missing')}</span>
                                                    <span className="block">{formatBusinessDateTime(r.last_punch_out, 'Clock-out missing')}</span>
                                                </td>
                                                <td role="cell" className="tabular-nums xl:px-4 xl:py-3">
                                                    <span aria-hidden="true" className="block text-xs font-medium text-slate-600 dark:text-slate-300 xl:hidden">Worked</span>
                                                    {r.total_worked_minutes} min
                                                </td>
                                                <td role="cell" className="tabular-nums xl:px-4 xl:py-3">
                                                    <span aria-hidden="true" className="block text-xs font-medium text-slate-600 dark:text-slate-300 xl:hidden">Overtime</span>
                                                    {r.overtime_minutes} min
                                                </td>
                                                <td role="cell" className="col-span-2 xl:px-4 xl:py-3">
                                                    <div className="flex flex-wrap items-start gap-1">
                                                        <StatusBadge status={r.status} />
                                                        {r.manual_override_exists && <StatusBadge status="submitted" label="Manually adjusted" />}
                                                        {r.lock_status === 'finalized' && <StatusBadge status="finalized" />}
                                                        {r.requires_regularization && (
                                                            <StatusBadge status="anomalous" label={r.anomaly_type ? humanize(r.anomaly_type) : 'Needs review'} />
                                                        )}
                                                    </div>
                                                </td>
                                                <td role="cell" className="col-span-2 empty:hidden xl:px-4 xl:py-3 xl:empty:table-cell">
                                                    <div className="flex flex-wrap items-center gap-2 empty:hidden xl:justify-end">
                                                    {canManage && r.lock_status !== 'finalized' && r.requires_regularization && (
                                                        <Button
                                                            variant="primary"
                                                            onClick={() => {
                                                                setModalError(null);
                                                                setSelectedRecordForQuickResolve(r);
                                                                setQuickInTime('');
                                                                setQuickOutTime('');
                                                                setQuickReason('');
                                                                setShowQuickResolveModal(true);
                                                            }}
                                                        >
                                                            Quick Fix
                                                        </Button>
                                                    )}
                                                    {(r.manual_override_exists || (canManage && r.adjustments_exists)) && (
                                                        <Button variant="secondary" onClick={() => {
                                                            setModalError(null);
                                                            setReviewReason('');
                                                            setSelectedRecordForReview(r);
                                                        }}>
                                                            Review punches
                                                        </Button>
                                                    )}
                                                    {canManage && r.lock_status !== 'finalized' && (
                                                        <Button
                                                            variant="secondary"
                                                            onClick={() => {
                                                                setModalError(null);
                                                                setSelectedRecordForAdjust(r);
                                                                setAdjustStatus(adjustedStatusOptions.some(({ value }) => value === r.status) ? r.status : '');
                                                                setAdjustWorkedMinutes(r.total_worked_minutes);
                                                                setAdjustOtMinutes(r.overtime_minutes);
                                                                setAdjustReason('');
                                                                setShowAdjustModal(true);
                                                            }}
                                                        >
                                                            Adjust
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
                    <Pagination meta={attendanceRecords.data?.meta} onPageChange={setRecordsPage} disabled={loading} />
                </div>
            </TabPanel>

            <TabPanel tabsId={tabsId} tabId="anomalies" active={currentTab}>
                <div className="space-y-4">
                    {canManage && (
                        <form className="flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs"
                            onSubmit={(event) => { event.preventDefault(); void handleScanAnomalies(); }}
                        >
                            <Input label="Date to scan" type="date" value={scanDate} max={businessDateInputValue()} onChange={(event) => setScanDate(event.target.value)} required />
                            <Button type="submit" variant="secondary" loading={scanning}>Scan attendance</Button>
                            {scanResult && <p className="text-sm text-slate-700" role="status">{scanResult}</p>}
                        </form>
                    )}

                    <ErrorAlert error={attendanceAnomalies.error} inline />
                    {attendanceAnomalies.loading ? <LoadingState label="Loading attendance anomalies?" /> : (
                    <div className="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                        <table className="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-gray-700">
                            <thead className="bg-gray-50 dark:bg-gray-800">
                                <tr>
                                    <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Date</th>
                                    <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Employee</th>
                                    <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Shift</th>
                                    <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Anomaly Type</th>
                                    <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">First In / Last Out</th>
                                    <th className="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-300">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                                {anomalies.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="py-8 text-center text-gray-500">
                                            No attendance anomalies found.
                                        </td>
                                    </tr>
                                ) : (
                                    anomalies.map((a) => (
                                        <tr key={a.id}>
                                            <td className="px-4 py-3 font-medium text-gray-900 dark:text-gray-100">
                                                {formatBusinessDate(a.attendance_date.slice(0, 10))}
                                            </td>
                                            <td className="px-4 py-3 text-gray-800 dark:text-gray-200">
                                                {a.employee?.display_name ?? 'Unknown employee'}
                                            </td>
                                            <td className="px-4 py-3 text-gray-600 dark:text-gray-400">
                                                {a.shift?.name ?? 'Standard Shift'}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span className="inline-flex items-center rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-semibold text-rose-800 dark:bg-rose-950/50 dark:text-rose-300">
                                                    {a.anomaly_type ? a.anomaly_type.replace('_', ' ').toUpperCase() : 'MISSING PUNCH'}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 font-mono text-xs text-gray-700 dark:text-gray-300">
                                                {formatBusinessDateTime(a.first_punch_in, 'Missing')} /{' '}
                                                {formatBusinessDateTime(a.last_punch_out, 'Missing')}
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {a.lock_status === 'finalized' && <StatusBadge status="finalized" />}
                                                {canManage && a.lock_status !== 'finalized' && (
                                                    <Button
                                                        variant="primary"
                                                        onClick={() => {
                                                            setModalError(null);
                                                            setSelectedRecordForQuickResolve(a);
                                                            setQuickInTime('');
                                                            setQuickOutTime('');
                                                            setQuickReason('');
                                                            setShowQuickResolveModal(true);
                                                        }}
                                                    >
                                                        Resolve Anomaly
                                                    </Button>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    )}
                    <Pagination meta={attendanceAnomalies.data?.meta} onPageChange={setAnomaliesPage} />
                </div>
            </TabPanel>

            {(canManage || canRegularize) && (
                <TabPanel tabsId={tabsId} tabId="regularizations" active={currentTab}>
                    <div className="space-y-4">
                        <ErrorAlert error={attendanceRegularizations.error} inline />
                        {attendanceRegularizations.loading ? <LoadingState label="Loading regularization requests?" /> : (
                        <div className="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                            <table className="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-gray-700">
                                <thead className="bg-gray-50 dark:bg-gray-800">
                                    <tr>
                                        <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Date</th>
                                        <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Employee</th>
                                        <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Reason</th>
                                        <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Proposed Times</th>
                                        <th className="px-4 py-3 font-medium text-gray-700 dark:text-gray-300">Status</th>
                                        <th className="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-300">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                                    {regularizations.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="py-6 text-center text-gray-500">
                                                No regularization requests found.
                                            </td>
                                        </tr>
                                    ) : (
                                        regularizations.map((reg) => (
                                            <tr key={reg.id}>
                                                <td className="px-4 py-3 font-medium text-gray-900 dark:text-gray-100">
                                                    {formatBusinessDate(reg.attendance_date.slice(0, 10))}
                                                </td>
                                                <td className="px-4 py-3 text-gray-800 dark:text-gray-200">
                                                    {reg.employee?.display_name ?? 'Unknown employee'}
                                                </td>
                                                <td className="px-4 py-3 text-gray-700 dark:text-gray-300">
                                                    <div className="font-medium">{reg.reason_code}</div>
                                                    <div className="text-xs text-gray-500">{reg.employee_notes}</div>
                                                </td>
                                                <td className="px-4 py-3 font-mono text-xs text-gray-700 dark:text-gray-300">
                                                    {formatBusinessDateTime(reg.proposed_clock_in, '?')} /{' '}
                                                    {formatBusinessDateTime(reg.proposed_clock_out, '?')}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <StatusBadge status={reg.status} />
                                                </td>
                                                <td className="px-4 py-3 text-right space-x-2">
                                                    {canManage && reg.status === 'pending' && (
                                                        <>
                                                            <Button variant="primary" onClick={() => handleActionRegularization(reg, true)}>
                                                                Approve
                                                            </Button>
                                                            <Button variant="danger" onClick={() => handleActionRegularization(reg, false)}>
                                                                Reject
                                                            </Button>
                                                        </>
                                                    )}
                                                    {(canRegularize || canManage) && reg.status === 'pending' && (
                                                        <Button variant="secondary" onClick={() => handleCancelRegularization(reg)}>
                                                            Withdraw
                                                        </Button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                        )}
                        <Pagination meta={attendanceRegularizations.data?.meta} onPageChange={setRegularizationsPage} />
                    </div>
                </TabPanel>
            )}

            {(canManage || canPunch) && (
                <TabPanel tabsId={tabsId} tabId="kiosk" active={currentTab}>
                    <div className="mx-auto max-w-2xl space-y-6">
                        <div className="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                            <h3 className="text-xl font-bold text-gray-900 dark:text-gray-100">Attendance QR kiosk</h3>
                        {canManage && (
                                <div className="mt-4 space-y-4 text-center">
                                {kioskError && <p role="alert" className="text-sm text-rose-700">{kioskError}</p>}
                                    <label className="block text-sm font-medium">
                                        Active kiosk
                                        <select
                                            className="ml-2 rounded-md border border-gray-300 bg-white px-3 py-1.5 dark:border-gray-700 dark:bg-gray-900"
                                            value={selectedKioskId ?? ''}
                                            onChange={(event) => {
                                                setKioskToken(null);
                                                setKioskExpiresIn(0);
                                                setSelectedKioskId(Number(event.target.value));
                                            }}
                                        >
                                            {kiosks.length === 0 && <option value="">No active kiosks</option>}
                                            {kiosks.map((kiosk) => <option key={kiosk.id} value={kiosk.id}>{kiosk.name} ({kiosk.kiosk_code})</option>)}
                                        </select>
                                    </label>
                                    {kioskToken && kioskExpiresIn > 0 ? (
                                        <>
                                            <QRCodeSVG
                                                className="mx-auto max-w-full"
                                                title="Scan with your phone to open the attendance punch form"
                                                marginSize={4}
                                                size={256}
                                                value={new URL(`/hr/attendance/kiosk#attendance-qr=${encodeURIComponent(kioskToken)}`, window.location.origin).href}
                                            />
                                            <p className="text-sm">Refreshes in {kioskExpiresIn} seconds</p>
                                        </>
                                    ) : selectedKioskId && <p className="text-sm">Waiting for the next QR code…</p>}
                                </div>
                            )}
                            {canPunch && <KioskPunchForm selfOnly={!canManage || !hasPermission(auth, hrPermissions.employeesView)} onPunch={fetchRecords} />}
                        </div>
                    </div>
                </TabPanel>
            )}

            <TabPanel tabsId={tabsId} tabId="geofences" active={currentTab}>
                <GeofencesAndKiosksTab canManage={canManage} onKiosksChanged={fetchKiosks} />
            </TabPanel>

            {canManage && (
                <TabPanel tabsId={tabsId} tabId="import" active={currentTab} keepMounted>
                    <div className="space-y-6">
                        <div className="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                            <h3 className="text-base font-semibold text-gray-900 dark:text-gray-100">
                                Import attendance
                            </h3>
                            <p className="mt-1 text-sm text-gray-500">
                                Upload a CSV or Excel file, or paste CSV rows. Review the validation results before importing.
                            </p>

                            <div className="mt-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                                <div>
                                    <label htmlFor={`${tabsId}-import-file`} className="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                        Upload CSV or Excel file
                                    </label>
                                    <input
                                        ref={importFileInput}
                                        id={`${tabsId}-import-file`}
                                        type="file"
                                        accept=".csv,.txt,.xlsx"
                                        disabled={importLoading}
                                        className="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:rounded-md file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100 dark:file:bg-indigo-900/50 dark:file:text-indigo-300"
                                        onChange={(e) => {
                                            setImportFile(e.target.files?.[0] ?? null);
                                            setImportPreview(null);
                                            setImportSuccessMessage(null);
                                        }}
                                    />
                                    {importFile && (
                                        <Button size="sm" variant="ghost" className="mt-2" disabled={importLoading} onClick={clearImportFile}>
                                            Remove file
                                        </Button>
                                    )}
                                </div>

                                <div>
                                    <label htmlFor={`${tabsId}-import-csv`} className="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                        Or paste CSV rows
                                    </label>
                                    <textarea
                                        id={`${tabsId}-import-csv`}
                                        disabled={importLoading || Boolean(importFile)}
                                        rows={4}
                                        className="mt-1 block w-full rounded-md border border-gray-300 font-mono text-xs p-2 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                        placeholder="employee_code,date,time,punch_type,notes&#10;EMP-01,2026-11-25,08:00:00,in,Morning shift"
                                        value={importCsvContent}
                                        onChange={(e) => {
                                            setImportCsvContent(e.target.value);
                                            setImportPreview(null);
                                            setImportSuccessMessage(null);
                                        }}
                                    />
                                </div>
                            </div>

                            <div className="mt-4 flex gap-2">
                                <Button
                                    variant="primary"
                                    onClick={handlePreviewImport}
                                    disabled={importLoading || (!importFile && !importCsvContent)}
                                >
                                    {importLoading ? 'Validating...' : 'Preview import'}
                                </Button>
                            </div>
                        </div>

                        {importSuccessMessage && (
                            <div role="status" className="rounded-md bg-emerald-50 p-4 text-sm font-semibold text-emerald-800 border border-emerald-200">
                                {importSuccessMessage}
                            </div>
                        )}

                        {importPreview && (
                            <div className="space-y-4 rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                                <div className="flex items-center justify-between">
                                    <div>
                                        <h4 className="font-semibold text-gray-900 dark:text-gray-100">Import preview</h4>
                                        <p className="text-sm text-gray-500">
                                            Total: {importPreview.total_rows} | Valid:{' '}
                                            <span className="font-bold text-emerald-600">{importPreview.valid_rows}</span> | Invalid:{' '}
                                            <span className="font-bold text-rose-600">{importPreview.invalid_rows}</span>
                                        </p>
                                    </div>
                                    <Button
                                        variant="primary"
                                        onClick={handleCommitImport}
                                        disabled={importPreview.invalid_rows > 0 || importPreview.valid_rows === 0 || importLoading}
                                    >
                                        {importLoading ? 'Committing...' : 'Import punches'}
                                    </Button>
                                </div>

                                <div className="max-h-80 overflow-y-auto rounded border border-gray-200 dark:border-gray-700">
                                    <table className="min-w-full divide-y divide-gray-200 text-left text-xs dark:divide-gray-700">
                                        <thead className="bg-gray-50 dark:bg-gray-850">
                                            <tr>
                                                <th className="px-3 py-2 font-medium">Row</th>
                                                <th className="px-3 py-2 font-medium">Emp Code</th>
                                                <th className="px-3 py-2 font-medium">Name</th>
                                                <th className="px-3 py-2 font-medium">Date & Time</th>
                                                <th className="px-3 py-2 font-medium">Type</th>
                                                <th className="px-3 py-2 font-medium">Status / Errors</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                                            {importPreview.rows.map((row) => (
                                                <tr key={row.row_number} className={row.is_valid ? '' : 'bg-rose-50/50 dark:bg-rose-950/20'}>
                                                    <td className="px-3 py-2 font-mono">{row.row_number}</td>
                                                    <td className="px-3 py-2 font-medium">{row.employee_code}</td>
                                                    <td className="px-3 py-2">{row.employee_name ?? '—'}</td>
                                                    <td className="px-3 py-2 font-mono">{row.date} {row.time}</td>
                                                    <td className="px-3 py-2 uppercase">{row.punch_type}</td>
                                                    <td className="px-3 py-2">
                                                        {row.is_valid ? (
                                                            <span className="text-emerald-600 font-semibold">VALID</span>
                                                        ) : (
                                                            <span className="text-rose-600 font-medium">{row.errors.join('; ')}</span>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </div>
                </TabPanel>
            )}

            {/* Modal: Quick Resolve Missing Punch */}
            <Modal
                open={showQuickResolveModal && selectedRecordForQuickResolve !== null}
                title="Quick Resolve Missing Punch"
                onClose={() => setShowQuickResolveModal(false)}
            >
                {selectedRecordForQuickResolve && (
                    <form onSubmit={handleQuickResolveSubmit} className="space-y-4">
                        <ErrorAlert error={modalError} inline />
                        <p className="text-xs text-gray-500">
                            Employee: {selectedRecordForQuickResolve.employee?.display_name ?? 'Unknown employee'} | Date: {selectedRecordForQuickResolve.attendance_date}
                        </p>
                        <div>
                            <label className="text-sm font-medium text-gray-700 dark:text-gray-300">
                                First Clock In Timestamp
                            </label>
                            <input
                                type="text"
                                className="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                value={quickInTime}
                                onChange={(e) => setQuickInTime(e.target.value)}
                                placeholder="YYYY-MM-DD HH:MM:SS"
                            />
                        </div>
                        <div>
                            <label className="text-sm font-medium text-gray-700 dark:text-gray-300">
                                Last Clock Out Timestamp
                            </label>
                            <input
                                type="text"
                                className="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                value={quickOutTime}
                                onChange={(e) => setQuickOutTime(e.target.value)}
                                placeholder="YYYY-MM-DD HH:MM:SS"
                            />
                        </div>
                        <div>
                            <label className="text-sm font-medium text-gray-700 dark:text-gray-300">
                                Resolution Reason (Audit Trail)
                            </label>
                            <input
                                type="text"
                                className="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                value={quickReason}
                                onChange={(e) => setQuickReason(e.target.value)}
                                placeholder="e.g. Card tap failure confirmed by shift lead"
                                required
                            />
                        </div>
                        <div className="mt-6 flex justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setShowQuickResolveModal(false)}>
                                Cancel
                            </Button>
                            <Button variant="primary" type="submit" disabled={!quickReason}>
                                Apply Quick Fix
                            </Button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Modal: Request Regularization */}
            <Modal
                open={showRegularizeModal}
                title="Submit Attendance Regularization"
                onClose={() => { if (!submittingRegularization) setShowRegularizeModal(false); }}
            >
                <form onSubmit={handleRegularizeSubmit} className="space-y-4">
                    <ErrorAlert error={modalError} inline />
                    <EmployeeLookupSelect
                        label="Employee"
                        value={selectedEmployee}
                        onChange={setSelectedEmployee}
                        selfOnly={!canManage || !canChooseEmployee}
                    />
                    <Input label="Attendance date" type="date" value={regDate} max={businessDateInputValue()} required
                        onChange={(event) => { setRegDate(event.target.value); setRegOutDate(''); }} />
                    <Select label="Correction type" value={regType} placeholder={null}
                        onChange={(event) => setRegType(event.target.value as HrAttendanceRegularization['regularization_type'])}
                        options={[
                            { value: 'missing_in', label: 'Missing clock-in' },
                            { value: 'missing_out', label: 'Missing clock-out' },
                            { value: 'both_missing', label: 'Both punches missing' },
                            { value: 'incorrect_time', label: 'Incorrect punch time' },
                            { value: 'forgot_to_punch', label: 'Forgot to punch' },
                            { value: 'on_duty', label: 'On duty or client visit' },
                        ]}
                    />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Corrected clock-in" type="time" value={regInTime} onChange={(event) => setRegInTime(event.target.value)}
                            required={regType === 'missing_in' || regType === 'both_missing'} />
                        <Input label="Corrected clock-out" type="time" value={regOutTime} onChange={(event) => setRegOutTime(event.target.value)}
                            required={regType === 'missing_out' || regType === 'both_missing'} />
                    </div>
                    {regOutTime && (
                        <Input label="Clock-out date" type="date" min={regDate} max={businessDateInputValue()} value={regOutDate || regDate}
                            onChange={(event) => setRegOutDate(event.target.value)} />
                    )}
                    <Input label="Reason" value={regReason} onChange={(event) => setRegReason(event.target.value)} maxLength={32} required />
                    <Textarea label="Notes" rows={3} value={regNotes} onChange={(event) => setRegNotes(event.target.value)} required />
                    <div className="mt-6 flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={submittingRegularization} onClick={() => setShowRegularizeModal(false)}>Cancel</Button>
                        <Button variant="primary" type="submit" loading={submittingRegularization}
                            disabled={!selectedEmployee || !regNotes.trim() || (!regInTime && !regOutTime)}>
                            Submit Request
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Direct Adjust Attendance */}
            <Modal
                open={showAdjustModal && selectedRecordForAdjust !== null}
                title="Adjust attendance"
                onClose={() => { if (!adjustSubmitting) setShowAdjustModal(false); }}
            >
                {selectedRecordForAdjust && (
                    <form onSubmit={handleDirectAdjustSubmit} className="space-y-4">
                        <ErrorAlert error={modalError} inline />
                        <p className="text-sm text-slate-600 dark:text-slate-300">This adjustment remains in effect when new punches arrive. Use Review punches to recalculate after comparing the evidence.</p>
                        <Select label="Status" value={adjustStatus} onChange={(event) => setAdjustStatus(event.target.value)} required
                            error={fieldError(modalError, 'new_status')} options={adjustedStatusOptions} />
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input label="Worked minutes" type="number" min={0} max={65535} value={adjustWorkedMinutes} required
                                onChange={(event) => setAdjustWorkedMinutes(Number(event.target.value))}
                                error={fieldError(modalError, 'new_worked_minutes')} />
                            <Input label="Overtime minutes" type="number" min={0} max={adjustWorkedMinutes} value={adjustOtMinutes} required
                                onChange={(event) => setAdjustOtMinutes(Number(event.target.value))}
                                error={fieldError(modalError, 'new_overtime_minutes')} />
                        </div>
                        <Textarea label="Reason for the adjustment" rows={3} value={adjustReason} required
                            onChange={(event) => setAdjustReason(event.target.value)} error={fieldError(modalError, 'adjustment_reason')} />
                        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                            <Button variant="secondary" type="button" disabled={adjustSubmitting} onClick={() => setShowAdjustModal(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" loading={adjustSubmitting} disabled={!adjustReason.trim()}>
                                Save adjustment
                            </Button>
                        </div>
                    </form>
                )}
            </Modal>

            <Modal open={selectedRecordForReview !== null} title="Review recorded punches"
                onClose={() => { if (!reviewSubmitting) setSelectedRecordForReview(null); }}>
                {selectedRecordForReview && (
                    <form onSubmit={handleUseRecordedPunches} className="space-y-4">
                        <ErrorAlert error={modalError} inline />
                        <div className="space-y-1">
                            <p className="break-words font-medium">{selectedRecordForReview.employee?.display_name ?? 'Unknown employee'}</p>
                            <p className="text-sm text-slate-600 dark:text-slate-300">{formatBusinessDate(selectedRecordForReview.attendance_date.slice(0, 10))}</p>
                            <p className="text-sm">{selectedRecordForReview.manual_override_exists ? 'Reviewed' : 'Recorded'} total of {selectedRecordForReview.total_worked_minutes} minutes</p>
                        </div>
                        {(selectedRecordForReview.punches?.length ?? 0) > 0 ? (
                            <ul aria-label="Recorded punches" className="max-h-56 divide-y overflow-y-auto rounded-lg border border-slate-200 dark:border-slate-700">
                                {selectedRecordForReview.punches?.map((punch) => (
                                    <li key={punch.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                                        <div>
                                            <p className="font-medium">{humanize(punch.punch_type)}</p>
                                            <p className="text-slate-600 dark:text-slate-300">{formatBusinessDateTime(punch.punch_time)}</p>
                                        </div>
                                        <StatusBadge status={punch.is_ignored ? 'pending' : 'verified'} label={punch.is_ignored ? 'Excluded' : humanize(punch.punch_source)} />
                                    </li>
                                ))}
                            </ul>
                        ) : <p className="text-sm text-slate-600 dark:text-slate-300">No punches have been recorded for this day.</p>}
                        {canManage && selectedRecordForReview.adjustments_exists && <AttendanceAdjustmentHistory recordId={selectedRecordForReview.id} />}
                        {canManage && selectedRecordForReview.manual_override_exists && selectedRecordForReview.lock_status !== 'finalized' && (
                            <>
                                <p className="text-sm text-slate-600 dark:text-slate-300">Recalculating uses the available punches, shift, and leave records. The current adjustment remains in the audit history.</p>
                                <Textarea label="Reason for recalculating" rows={3} required maxLength={1000} value={reviewReason}
                                    onChange={(event) => setReviewReason(event.target.value)} error={fieldError(modalError, 'reason')} />
                            </>
                        )}
                        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                            <Button variant="secondary" type="button" disabled={reviewSubmitting} onClick={() => setSelectedRecordForReview(null)}>Close</Button>
                            {canManage && selectedRecordForReview.manual_override_exists && selectedRecordForReview.lock_status !== 'finalized' && (
                                <Button type="submit" loading={reviewSubmitting} disabled={!reviewReason.trim() || modalError?.status === 409}>Use recorded punches</Button>
                            )}
                        </div>
                    </form>
                )}
            </Modal>

            {/* Modal: Lock Attendance Period */}
            <Modal
                open={showLockModal}
                title="Lock Attendance Period"
                onClose={() => setShowLockModal(false)}
                closeDisabled={lockSubmitting}
            >
                <form onSubmit={handleLockPeriodSubmit} className="space-y-4">
                    <ErrorAlert error={modalError} inline />
                    <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md p-3">
                        Finalizing an attendance period locks all open records in the selected date range. Finalized records cannot be edited or regularized.
                    </p>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label className="text-sm font-medium text-gray-700 dark:text-gray-300">Start Date</label>
                            <input
                                type="date"
                                className="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                value={lockStartDate}
                                onChange={(e) => setLockStartDate(e.target.value)}
                                required
                            />
                        </div>
                        <div>
                            <label className="text-sm font-medium text-gray-700 dark:text-gray-300">End Date</label>
                            <input
                                type="date"
                                className="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                min={lockStartDate || undefined}
                                max={businessDateInputValue()}
                                value={lockEndDate}
                                onChange={(e) => setLockEndDate(e.target.value)}
                                required
                            />
                        </div>
                    </div>
                    <div className="mt-6 flex justify-end gap-2">
                        <Button variant="secondary" type="button" onClick={() => setShowLockModal(false)}>
                            Cancel
                        </Button>
                        <Button variant="danger" type="submit" disabled={lockSubmitting}>
                            {lockSubmitting ? 'Finalizing...' : 'Finalize & Lock Period'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {confirmDialog}
        </div>
    );
}
