/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState } from 'react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { AccessDeniedPage } from '@/app/errors/AccessDeniedPage';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { useDebounce } from '@/shared/hooks/useDebounce';
import { formatBusinessDateTime, formatBusinessDateTimeWithSeconds } from '@/shared/utils/businessDate';
import { LoadingState } from '@/shared/components/LoadingState';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Modal } from '@/shared/components/Modal';
import { EmployeeLookupSelect } from './components/EmployeeLookupSelect';
import {
    createBiometricDevice,
    deleteBiometricDevice,
    listBiometricDeviceUsers,
    listBiometricDevices,
    listBiometricRawLogs,
    mapBiometricDeviceUser,
    pingBiometricDevice,
    reprocessBiometricDeviceLogs,
    syncBiometricDevice,
    unmapBiometricDeviceUser,
    updateBiometricDevice,
    uploadBiometricFileLog,
} from './hrApi';
import { hrPermissions } from './hrPermissions';
import type {
    BiometricProtocol,
    DeviceHealthResult,
    EmployeeIdentity,
    HrBiometricDevice,
    HrBiometricDevicePayload,
    HrBiometricDeviceUser,
} from './hrTypes';

export default function BiometricDeviceManagementPage() {
    const auth = useAuth();
    const canView = hasPermission(auth, hrPermissions.biometricView);
    const canManage = hasPermission(auth, hrPermissions.biometricManage);
    const canSync = hasPermission(auth, hrPermissions.biometricSync);
    const { confirm, confirmDialog } = useConfirmDialog();

    const [error, setError] = useState<string | null>(null);
    const [successMessage, setSuccessMessage] = useState<string | null>(null);

    // Filters
    const [protocolFilter, setProtocolFilter] = useState<string>('');
    const [statusFilter, setStatusFilter] = useState<string>('');
    const [searchFilter, setSearchFilter] = useState('');
    const [devicePage, setDevicePage] = useState(1);
    const search = useDebounce(searchFilter);

    // Add / Edit Modal state
    const [showDeviceModal, setShowDeviceModal] = useState(false);
    const [editingDevice, setEditingDevice] = useState<HrBiometricDevice | null>(null);
    const [deviceCode, setDeviceCode] = useState('');
    const [deviceName, setDeviceName] = useState('');
    const [protocol, setProtocol] = useState<BiometricProtocol>('zkteco_push');
    const [ipAddress, setIpAddress] = useState('');
    const [port, setPort] = useState<string>('');
    const [serialNumber, setSerialNumber] = useState('');
    const [commKey, setCommKey] = useState('');
    const [authToken, setAuthToken] = useState('');
    const [clearCommKey, setClearCommKey] = useState(false);
    const [clearAuthToken, setClearAuthToken] = useState(false);
    const [isEnabled, setIsEnabled] = useState(true);
    const [autoMapUsers, setAutoMapUsers] = useState(true);
    const [deviceSubmitting, setDeviceSubmitting] = useState(false);
    const [deviceError, setDeviceError] = useState<ApiError | null>(null);

    // Diagnostics Modal
    const [showPingModal, setShowPingModal] = useState(false);
    const [pingResult, setPingResult] = useState<DeviceHealthResult | null>(null);
    const [pinging, setPinging] = useState(false);
    const [activeDeviceForPing, setActiveDeviceForPing] = useState<HrBiometricDevice | null>(null);

    // Users Mapping Modal
    const [showUsersModal, setShowUsersModal] = useState(false);
    const [activeDeviceForUsers, setActiveDeviceForUsers] = useState<HrBiometricDevice | null>(null);
    const [deviceUsers, setDeviceUsers] = useState<HrBiometricDeviceUser[]>([]);
    const [usersLoading, setUsersLoading] = useState(false);
    const [mappingPin, setMappingPin] = useState('');
    const [mappingCard, setMappingCard] = useState('');
    const [mappingEmployee, setMappingEmployee] = useState<EmployeeIdentity | null>(null);
    const [mappingSubmitting, setMappingSubmitting] = useState(false);
    const [editingMapping, setEditingMapping] = useState<HrBiometricDeviceUser | null>(null);
    const [mappingError, setMappingError] = useState<ApiError | null>(null);

    // Raw Logs Modal
    const [showLogsModal, setShowLogsModal] = useState(false);
    const [activeDeviceForLogs, setActiveDeviceForLogs] = useState<HrBiometricDevice | null>(null);
    const [logPage, setLogPage] = useState(1);
    const [logFilters, setLogFilters] = useState({ sync_status: '', date: '' });
    const [logStatusFilter, setLogStatusFilter] = useState<string>('');
    const [logDateFilter, setLogDateFilter] = useState<string>('');

    // USB File Upload Modal
    const [showUploadModal, setShowUploadModal] = useState(false);
    const [activeDeviceForUpload, setActiveDeviceForUpload] = useState<HrBiometricDevice | null>(null);
    const [uploadFile, setUploadFile] = useState<File | null>(null);
    const [uploading, setUploading] = useState(false);

    const deviceList = useApi((signal) => listBiometricDevices({
        protocol: protocolFilter || undefined,
        status: statusFilter || undefined,
        search: search || undefined,
        page: devicePage,
        per_page: 25,
    }, signal), [protocolFilter, statusFilter, search, devicePage], canView);
    const { reload: loadDevices, loading } = deviceList;
    const devices = deviceList.data?.data ?? [];

    const deviceLogs = useApi((signal) => listBiometricRawLogs(activeDeviceForLogs!.id, {
        sync_status: logFilters.sync_status || undefined,
        date: logFilters.date || undefined,
        page: logPage,
        per_page: 25,
    }, signal), [activeDeviceForLogs?.id, logFilters, logPage], canView && showLogsModal && Boolean(activeDeviceForLogs));
    const rawLogs = deviceLogs.data?.data ?? [];

    if (!canView) {
        return <AccessDeniedPage message="You do not have permission to view biometric attendance devices." />;
    }

    const openAddDevice = () => {
        setDeviceError(null);
        setEditingDevice(null);
        setDeviceCode('');
        setDeviceName('');
        setProtocol('zkteco_push');
        setIpAddress('');
        setPort('');
        setSerialNumber('');
        setCommKey('');
        setAuthToken('');
        setClearCommKey(false);
        setClearAuthToken(false);
        setIsEnabled(true);
        setAutoMapUsers(true);
        setShowDeviceModal(true);
    };

    const openEditDevice = (dev: HrBiometricDevice) => {
        setDeviceError(null);
        setEditingDevice(dev);
        setDeviceCode(dev.device_code);
        setDeviceName(dev.name);
        setProtocol(dev.protocol);
        setIpAddress(dev.ip_address || '');
        setPort(dev.port ? String(dev.port) : '');
        setSerialNumber(dev.serial_number || '');
        setCommKey('');
        setAuthToken('');
        setClearCommKey(false);
        setClearAuthToken(false);
        setIsEnabled(dev.is_enabled);
        setAutoMapUsers(dev.auto_map_users);
        setShowDeviceModal(true);
    };

    const handleSaveDevice = async (e: React.FormEvent) => {
        e.preventDefault();
        if (deviceSubmitting) return;
        setDeviceSubmitting(true);
        setDeviceError(null);

        const payload: HrBiometricDevicePayload = {
            device_code: deviceCode,
            name: deviceName,
            protocol,
            ip_address: ipAddress || null,
            port: port ? Number(port) : null,
            serial_number: serialNumber || null,
            comm_key: clearCommKey ? null : commKey || undefined,
            auth_token: clearAuthToken ? null : authToken || undefined,
            status: editingDevice ? editingDevice.status : 'active',
            is_enabled: isEnabled,
            auto_map_users: autoMapUsers,
            row_version: editingDevice ? editingDevice.row_version : 1,
        };

        try {
            if (editingDevice) {
                await updateBiometricDevice(editingDevice.id, {
                    ...payload,
                    expected_version: editingDevice.row_version,
                });
                setSuccessMessage(`Device [${deviceName}] updated successfully.`);
            } else {
                await createBiometricDevice(payload);
                setSuccessMessage(`Device [${deviceName}] created successfully.`);
            }
            setShowDeviceModal(false);
            loadDevices();
        } catch (err: unknown) {
            setDeviceError(toApiError(err));
        } finally {
            setDeviceSubmitting(false);
        }
    };

    const handleDeleteDevice = async (dev: HrBiometricDevice) => {
        const confirmed = await confirm({
            title: 'Remove attendance device',
            message: `Remove ${dev.name} from service? Devices with punch history are disabled and kept for audit.`,
            confirmLabel: 'Remove device',
            danger: true,
        });
        if (!confirmed) return;
        try {
            await deleteBiometricDevice(dev.id, dev.row_version);
            setSuccessMessage(`Device [${dev.name}] deleted/disabled.`);
            loadDevices();
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Failed to delete device');
        }
    };

    const handlePing = async (dev: HrBiometricDevice) => {
        setActiveDeviceForPing(dev);
        setShowPingModal(true);
        setPinging(true);
        setPingResult(null);

        try {
            const res = await pingBiometricDevice(dev.id);
            setPingResult(res);
            loadDevices();
        } catch (err: unknown) {
            setPingResult({
                isReachable: false,
                errorMessage: err instanceof Error ? err.message : 'Ping request failed',
            });
        } finally {
            setPinging(false);
        }
    };

    const handleSync = async (dev: HrBiometricDevice) => {
        try {
            const res = await syncBiometricDevice(dev.id);
            if (res.data.isSuccess) {
                setSuccessMessage(`Synced ${dev.name}. Received ${res.data.fetchedCount} punch records.`);
            } else {
                setError(res.data.errorMessage ?? 'Device sync failed');
            }
            loadDevices();
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Device sync failed');
        }
    };

    const resetMappingForm = () => {
        setEditingMapping(null);
        setMappingError(null);
        setMappingPin('');
        setMappingCard('');
        setMappingEmployee(null);
    };

    const openUsersModal = async (dev: HrBiometricDevice) => {
        setActiveDeviceForUsers(dev);
        setShowUsersModal(true);
        setUsersLoading(true);
        setDeviceUsers([]);
        resetMappingForm();
        try {
            const res = await listBiometricDeviceUsers(dev.id);
            setDeviceUsers(res || []);
        } catch (err: unknown) {
            setMappingError(toApiError(err));
        } finally {
            setUsersLoading(false);
        }
    };

    const handleAddUserMapping = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!activeDeviceForUsers || !mappingEmployee || !mappingPin.trim() || mappingSubmitting) return;

        setMappingSubmitting(true);
        setMappingError(null);
        try {
            await mapBiometricDeviceUser(activeDeviceForUsers.id, {
                biometric_user_id: mappingPin.trim(),
                employee_id: mappingEmployee.id,
                card_number: mappingCard.trim() || undefined,
                expected_version: editingMapping?.row_version,
            });
            setSuccessMessage(`Mapped PIN [${mappingPin}] to [${mappingEmployee.display_name}].`);
            resetMappingForm();

            const res = await listBiometricDeviceUsers(activeDeviceForUsers.id);
            setDeviceUsers(res || []);
            loadDevices();
        } catch (err: unknown) {
            setMappingError(toApiError(err));
        } finally {
            setMappingSubmitting(false);
        }
    };

    const handleRemoveUserMapping = async (mapping: HrBiometricDeviceUser) => {
        if (!activeDeviceForUsers || mappingSubmitting) return;
        const confirmed = await confirm({
            title: 'Remove employee mapping',
            message: `Remove the link for device PIN ${mapping.biometric_user_id}?`,
            confirmLabel: 'Remove mapping',
            danger: true,
        });
        if (!confirmed) return;
        setMappingSubmitting(true);
        setMappingError(null);
        try {
            await unmapBiometricDeviceUser(activeDeviceForUsers.id, mapping.id, mapping.row_version);
            if (editingMapping?.id === mapping.id) resetMappingForm();
            setSuccessMessage('User mapping removed.');
            const res = await listBiometricDeviceUsers(activeDeviceForUsers.id);
            setDeviceUsers(res || []);
            loadDevices();
        } catch (err: unknown) {
            setMappingError(toApiError(err));
        } finally {
            setMappingSubmitting(false);
        }
    };

    const handleReprocessLogs = async () => {
        if (!activeDeviceForUsers) return;
        try {
            const res = await reprocessBiometricDeviceLogs(activeDeviceForUsers.id);
            setSuccessMessage(res.message);
            loadDevices();
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Failed to reprocess unmapped logs');
        }
    };

    const openRawLogsModal = (device: HrBiometricDevice) => {
        setActiveDeviceForLogs(device);
        setLogPage(1);
        setLogFilters({ sync_status: '', date: '' });
        setLogStatusFilter('');
        setLogDateFilter('');
        setShowLogsModal(true);
    };

    const openUploadModal = (dev: HrBiometricDevice) => {
        setActiveDeviceForUpload(dev);
        setUploadFile(null);
        setShowUploadModal(true);
    };

    const handleFileUpload = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!activeDeviceForUpload || !uploadFile) return;

        setUploading(true);
        try {
            const res = await uploadBiometricFileLog(activeDeviceForUpload.id, uploadFile);
            setSuccessMessage(res.message);
            setShowUploadModal(false);
            loadDevices();
        } catch (err: unknown) {
            setError(err instanceof Error ? err.message : 'Failed to import file');
        } finally {
            setUploading(false);
        }
    };

    return (
        <div className="min-w-0 space-y-5">
            <ContentHeader
                title="Biometric Device Management"
                description="Manage attendance devices, employee mappings, and punch logs."
                actions={
                    canManage ? (
                        <Button variant="primary" onClick={openAddDevice}>
                            Add device
                        </Button>
                    ) : undefined
                }
            />

            {error && (
                <div role="alert" className="rounded-lg bg-red-50 p-4 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-400">
                    {error}
                </div>
            )}

            {successMessage && (
                <div role="status" className="rounded-lg bg-emerald-50 p-4 text-sm text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-400">
                    {successMessage}
                </div>
            )}

            <ErrorAlert error={deviceList.error} inline />

            <div className="flex flex-wrap items-end gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                <div className="w-full sm:flex-1">
                    <Input label="Search devices" placeholder="Name, code, IP, or serial number" value={searchFilter}
                        onChange={(event) => { setSearchFilter(event.target.value); setDevicePage(1); }} />
                </div>
                <Select label="Protocol" value={protocolFilter} placeholder="All protocols" onChange={(event) => { setProtocolFilter(event.target.value); setDevicePage(1); }}
                    options={[
                        { value: 'zkteco_push', label: 'ZKTeco push' }, { value: 'zkteco_socket', label: 'ZKTeco socket' },
                        { value: 'hikvision_isapi', label: 'Hikvision ISAPI' }, { value: 'dahua_cgi', label: 'Dahua CGI' },
                        { value: 'generic_webhook', label: 'Generic webhook' }, { value: 'usb_import', label: 'USB file import' },
                    ]} />
                <Select label="Status" value={statusFilter} placeholder="All statuses" onChange={(event) => { setStatusFilter(event.target.value); setDevicePage(1); }}
                    options={[
                        { value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' },
                        { value: 'offline', label: 'Offline' }, { value: 'error', label: 'Error' },
                    ]} />
                <Button variant="secondary" onClick={loadDevices}>Refresh</Button>
            </div>

            {/* Devices Table */}
            <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs dark:border-slate-800 dark:bg-slate-900">
                {loading ? (
                    <LoadingState label="Loading biometric devices..." />
                ) : devices.length === 0 ? (
                    <div className="p-12 text-center text-slate-500">
                        No biometric devices configured yet. Click "Add device" to register one.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm text-slate-600 dark:text-slate-300">
                            <thead className="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:border-slate-800 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-4 py-3">Device Code & Name</th>
                                    <th className="px-4 py-3">Protocol</th>
                                    <th className="px-4 py-3">Endpoint / Serial</th>
                                    <th className="px-4 py-3">Status</th>
                                    <th className="px-4 py-3">Last Heartbeat / Sync</th>
                                    <th className="px-4 py-3 text-right">Punches Synced</th>
                                    <th className="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
                                {devices.map((dev) => (
                                    <tr key={dev.id} className="hover:bg-slate-50/50 dark:hover:bg-slate-800/30">
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-slate-900 dark:text-slate-100">{dev.name}</div>
                                            <div className="text-xs text-slate-400 font-mono">{dev.device_code}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className="inline-flex items-center rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                                {dev.protocol.replace('_', ' ').toUpperCase()}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 font-mono text-xs">
                                            {dev.ip_address ? `${dev.ip_address}:${dev.port || 80}` : dev.serial_number || 'Cloud Webhook'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <StatusBadge status={dev.status} />
                                        </td>
                                        <td className="px-4 py-3 text-xs">
                                            <div>Sync: {dev.last_sync_at ? formatBusinessDateTime(dev.last_sync_at) : 'Never'}</div>
                                            <div className="text-slate-400">Ping: {dev.last_ping_at ? formatBusinessDateTime(dev.last_ping_at) : 'Never'}</div>
                                        </td>
                                        <td className="px-4 py-3 text-right font-medium text-slate-900 dark:text-slate-100">
                                            {dev.total_punches_synced.toLocaleString()}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="flex items-center justify-end gap-1.5">
                                                {dev.is_enabled && <Button size="sm" variant="ghost" onClick={() => handlePing(dev)} title="Test device connection">Ping</Button>}
                                                {canSync && dev.is_enabled && ['zkteco_socket', 'hikvision_isapi', 'dahua_cgi'].includes(dev.protocol) && (
                                                    <Button size="sm" variant="ghost" onClick={() => handleSync(dev)} title="Trigger Log Sync">
                                                        Sync
                                                    </Button>
                                                )}
                                                <Button size="sm" variant="ghost" onClick={() => openUsersModal(dev)} title="Mapped Users">
                                                    Users
                                                </Button>
                                                <Button size="sm" variant="ghost" onClick={() => openRawLogsModal(dev)} title="Raw Punch Logs">
                                                    Logs
                                                </Button>
                                                {dev.protocol === 'usb_import' && (
                                                    <Button size="sm" variant="ghost" onClick={() => openUploadModal(dev)} title="Upload Flash File">
                                                        Upload
                                                    </Button>
                                                )}
                                                {canManage && (
                                                    <>
                                                        <Button size="sm" variant="ghost" onClick={() => openEditDevice(dev)}>
                                                            Edit
                                                        </Button>
                                                        <Button size="sm" variant="danger" onClick={() => handleDeleteDevice(dev)}>
                                                            Delete
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            <Pagination meta={deviceList.data?.meta} onPageChange={setDevicePage} disabled={loading} />

            {/* Add / Edit Device Modal */}
            <Modal
                open={showDeviceModal}
                title={editingDevice ? `Edit Device [${editingDevice.name}]` : 'Add New Biometric Device'}
                onClose={() => { if (!deviceSubmitting) setShowDeviceModal(false); }}
            >
                <form onSubmit={handleSaveDevice} className="space-y-4">
                    <ErrorAlert error={deviceError} inline />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Input label="Device code" value={deviceCode} onChange={(event) => setDeviceCode(event.target.value)} required maxLength={32} />
                        <Input label="Device name" value={deviceName} onChange={(event) => setDeviceName(event.target.value)} required maxLength={100} />
                    </div>

                    <Select label="Integration protocol" value={protocol} required placeholder={null}
                        onChange={(event) => setProtocol(event.target.value as BiometricProtocol)}
                        options={[
                            { value: 'zkteco_push', label: 'ZKTeco ADMS / iClock push' },
                            { value: 'zkteco_socket', label: 'ZKTeco standalone socket' },
                            { value: 'hikvision_isapi', label: 'Hikvision ISAPI' },
                            { value: 'dahua_cgi', label: 'Dahua CGI' },
                            { value: 'generic_webhook', label: 'Generic webhook' },
                            { value: 'usb_import', label: 'USB file import' },
                        ]}
                    />

                    {protocol !== 'dahua_cgi' && <div className="rounded-lg break-words bg-indigo-50 p-3 text-xs text-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-300">
                        {protocol === 'zkteco_push' && (
                            <p>
                                <strong>ZKTeco ADMS Setup:</strong> In machine menu under Comm. &gt; Cloud Server / ADMS, set Server Address to this server's domain/IP, Server Port to 80/443, and ensure the Serial Number below matches the device sticker.
                            </p>
                        )}
                        {protocol === 'zkteco_socket' && (
                            <p>
                                <strong>ZKTeco TCP Socket Setup:</strong> Enter the LAN static IP or VPN address and TCP port (default 4370). Ensure AutoERP worker processes have direct network access.
                            </p>
                        )}
                        {protocol === 'hikvision_isapi' && (
                            <p>
                                <strong>Hikvision Setup:</strong> Provide camera/terminal IP address and admin Comm Key (password). AutoERP will query /ISAPI/AccessControl/AcsEvent.
                            </p>
                        )}
                        {protocol === 'generic_webhook' && (
                            <p>
                                <strong>Generic Webhook URL:</strong> Configure your edge gateway to POST punches to <code>/api/v1/hr/biometric/push/webhook/{deviceCode}</code> with the Bearer Auth Token below.
                            </p>
                        )}
                        {protocol === 'usb_import' && (
                            <p>
                                <strong>USB Import:</strong> Use the "Upload" action to ingest <code>1_attlog.dat</code> or CSV punch dumps directly.
                            </p>
                        )}
                    </div>}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Input label="IP address" value={ipAddress} onChange={(event) => setIpAddress(event.target.value)} maxLength={45} />
                        <Input label="Port" type="number" min={1} max={65535} value={port} onChange={(event) => setPort(event.target.value)} />
                        <Input label="Serial number" value={serialNumber} onChange={(event) => setSerialNumber(event.target.value)} maxLength={64} />
                        <div>
                            <Input label="Device password" type="password" value={commKey}
                                onChange={(event) => setCommKey(event.target.value)} disabled={clearCommKey} maxLength={64}
                                autoComplete="new-password" hint={editingDevice ? 'Leave blank to keep the current password.' : undefined}
                            />
                            {editingDevice && (
                                <label className="mt-2 flex items-center gap-2 text-sm">
                                    <input type="checkbox" checked={clearCommKey} onChange={(event) => setClearCommKey(event.target.checked)} />
                                    Clear device password
                                </label>
                            )}
                        </div>
                    </div>

                    <Input label="Device or webhook token" type="password" value={authToken}
                        onChange={(event) => setAuthToken(event.target.value)} disabled={clearAuthToken} maxLength={128}
                        autoComplete="new-password" hint={editingDevice ? 'Leave blank to keep the current token.' : undefined}
                    />
                    {editingDevice && (
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={clearAuthToken} onChange={(event) => setClearAuthToken(event.target.checked)} />
                            Clear device token
                        </label>
                    )}

                    <div className="flex flex-wrap items-center gap-4 pt-2">
                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                            <input
                                type="checkbox"
                                checked={isEnabled}
                                onChange={(e) => setIsEnabled(e.target.checked)}
                                className="rounded border-slate-300 text-indigo-600"
                            />
                            Device Enabled
                        </label>
                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                            <input
                                type="checkbox"
                                checked={autoMapUsers}
                                onChange={(e) => setAutoMapUsers(e.target.checked)}
                                className="rounded border-slate-300 text-indigo-600"
                            />
                            Auto-Match PIN to Employee Number
                        </label>
                    </div>

                    <div className="flex justify-end gap-3 pt-4 border-t border-slate-200 dark:border-slate-800">
                        <Button variant="secondary" onClick={() => setShowDeviceModal(false)} disabled={deviceSubmitting}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" disabled={deviceSubmitting}>
                            {deviceSubmitting ? 'Saving...' : editingDevice ? 'Update Device' : 'Create Device'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Diagnostics / Ping Modal */}
            <Modal
                open={showPingModal}
                title={`Device Diagnostics: ${activeDeviceForPing?.name || ''}`}
                onClose={() => setShowPingModal(false)}
            >
                <div className="space-y-4">
                    {pinging ? (
                        <LoadingState label="Connecting to biometric device..." />
                    ) : pingResult ? (
                        <div className="space-y-3">
                            <div className="flex items-center gap-3">
                                <StatusBadge
                                    status={pingResult.isReachable ? 'active' : 'offline'}
                                    label={pingResult.isReachable ? 'Online' : 'Offline'}
                                />
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                    {pingResult.isReachable ? 'Device connection established successfully' : 'Device unreachable'}
                                </span>
                            </div>

                            {pingResult.isReachable ? (
                                <div className="grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-4 text-xs dark:bg-slate-800/60">
                                    <div>
                                        <span className="font-semibold text-slate-500">Latency:</span> {pingResult.responseTimeMs} ms
                                    </div>
                                    <div>
                                        <span className="font-semibold text-slate-500">Firmware:</span> {pingResult.firmwareVersion || 'N/A'}
                                    </div>
                                    <div>
                                        <span className="font-semibold text-slate-500">Device Clock:</span> {pingResult.deviceTime || 'Synchronized'}
                                    </div>
                                    <div>
                                        <span className="font-semibold text-slate-500">Clock Drift:</span> {pingResult.clockDriftSeconds ?? 0}s
                                    </div>
                                </div>
                            ) : (
                                <div className="rounded-lg bg-rose-50 p-4 text-xs text-rose-700 dark:bg-rose-950/40 dark:text-rose-400">
                                    <strong>Failure Reason:</strong> {pingResult.errorMessage || 'Timeout or network unreachable'}
                                </div>
                            )}
                        </div>
                    ) : null}

                    <div className="flex justify-end pt-3">
                        <Button variant="secondary" onClick={() => setShowPingModal(false)}>
                            Close
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Users Mapping Modal */}
            <Modal
                open={showUsersModal}
                title={`Biometric User Mappings: ${activeDeviceForUsers?.name || ''}`}
                onClose={() => { if (!mappingSubmitting) setShowUsersModal(false); }}
            >
                <div className="space-y-4">
                    <ErrorAlert error={mappingError} inline />
                    {canManage && (
                        <form onSubmit={handleAddUserMapping} className="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3 dark:border-slate-800 dark:bg-slate-800/40">
                            <div className="text-sm font-semibold text-slate-700 dark:text-slate-200">{editingMapping ? 'Edit employee mapping' : 'Link a device PIN to an employee'}</div>
                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <Input label="Device PIN" value={mappingPin} onChange={(event) => setMappingPin(event.target.value)}
                                    readOnly={Boolean(editingMapping)} disabled={mappingSubmitting} required maxLength={64} />
                                <Input label="Card number" value={mappingCard} onChange={(event) => setMappingCard(event.target.value)}
                                    disabled={mappingSubmitting} maxLength={64} />
                                <div>
                                    <EmployeeLookupSelect value={mappingEmployee} onChange={setMappingEmployee} />
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-end gap-2 pt-1">
                                {editingMapping ? (
                                    <Button size="sm" variant="secondary" disabled={mappingSubmitting} onClick={resetMappingForm}>Cancel edit</Button>
                                ) : (
                                    <Button size="sm" variant="secondary" disabled={mappingSubmitting} onClick={handleReprocessLogs}>Reprocess unmapped punches</Button>
                                )}
                                <Button size="sm" variant="primary" type="submit" loading={mappingSubmitting} disabled={!mappingEmployee || !mappingPin.trim()}>
                                    {editingMapping ? 'Save mapping' : 'Link employee'}
                                </Button>
                            </div>
                        </form>
                    )}

                    <div className="max-h-64 overflow-auto rounded-lg border border-slate-200 dark:border-slate-800">
                        {usersLoading ? (
                            <LoadingState label="Loading user mappings..." />
                        ) : deviceUsers.length === 0 ? (
                            <div className="p-6 text-center text-xs text-slate-500">
                                No mapped users found for this device.
                            </div>
                        ) : (
                            <table className="w-full text-left text-xs text-slate-600 dark:text-slate-300">
                                <thead className="bg-slate-100 dark:bg-slate-800 text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Device PIN</th>
                                        <th className="px-3 py-2">Card No</th>
                                        <th className="px-3 py-2">Mapped Employee</th>
                                        <th className="px-3 py-2 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
                                    {deviceUsers.map((u) => (
                                        <tr key={u.id}>
                                            <td className="px-3 py-2 font-mono font-semibold">{u.biometric_user_id}</td>
                                            <td className="px-3 py-2 font-mono">{u.card_number || '-'}</td>
                                            <td className="px-3 py-2">
                                                {u.employee ? (
                                                    <span>{u.employee.display_name} ({u.employee.employee_number})</span>
                                                ) : (
                                                    <span className="text-rose-500">Unlinked</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {canManage && (
                                                    <div className="flex flex-wrap justify-end gap-1">
                                                        <Button size="sm" variant="secondary" disabled={mappingSubmitting} onClick={() => {
                                                            setEditingMapping(u);
                                                            setMappingError(null);
                                                            setMappingPin(u.biometric_user_id);
                                                            setMappingCard(u.card_number ?? '');
                                                            setMappingEmployee(u.employee ?? null);
                                                        }}>Edit</Button>
                                                        <Button size="sm" variant="danger" disabled={mappingSubmitting} onClick={() => handleRemoveUserMapping(u)}>Remove</Button>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>

                    <div className="flex justify-end pt-2">
                        <Button variant="secondary" disabled={mappingSubmitting} onClick={() => setShowUsersModal(false)}>
                            Close
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Raw Logs & Audit Modal */}
            <Modal
                open={showLogsModal}
                title={`Raw Punch Logs: ${activeDeviceForLogs?.name || ''}`}
                onClose={() => setShowLogsModal(false)}
            >
                <div className="space-y-4">
                    <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => {
                        event.preventDefault();
                        setLogPage(1);
                        setLogFilters({ sync_status: logStatusFilter, date: logDateFilter });
                    }}>
                        <Select label="Sync status" value={logStatusFilter} placeholder="All statuses" onChange={(event) => setLogStatusFilter(event.target.value)}
                            options={[
                                { value: 'pending', label: 'Pending' }, { value: 'processed', label: 'Processed' },
                                { value: 'unmapped_user', label: 'Unmapped user' }, { value: 'duplicate', label: 'Duplicate' },
                                { value: 'failed', label: 'Failed' },
                            ]} />
                        <Input label="Punch date" type="date" value={logDateFilter} onChange={(event) => setLogDateFilter(event.target.value)} />
                        <Button size="sm" variant="secondary" type="submit">Apply filters</Button>
                    </form>
                    <ErrorAlert error={deviceLogs.error} inline />

                    <div className="max-h-80 overflow-y-auto rounded-lg border border-slate-200 dark:border-slate-800">
                        {deviceLogs.loading ? (
                            <LoadingState label="Loading raw logs..." />
                        ) : rawLogs.length === 0 ? (
                            <div className="p-8 text-center text-xs text-slate-500">
                                No raw punch logs found.
                            </div>
                        ) : (
                            <table className="w-full text-left text-xs text-slate-600 dark:text-slate-300">
                                <thead className="bg-slate-100 dark:bg-slate-800 text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Punch Time</th>
                                        <th className="px-3 py-2">PIN</th>
                                        <th className="px-3 py-2">Employee</th>
                                        <th className="px-3 py-2">Direction</th>
                                        <th className="px-3 py-2">Verify</th>
                                        <th className="px-3 py-2">Status</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
                                    {rawLogs.map((log) => (
                                        <tr key={log.id}>
                                            <td className="px-3 py-2 font-mono text-[11px]">
                                                {formatBusinessDateTimeWithSeconds(log.punch_time)}
                                            </td>
                                            <td className="px-3 py-2 font-mono">{log.biometric_user_id}</td>
                                            <td className="px-3 py-2">
                                                {log.employee ? (
                                                    <span>{log.employee.display_name}</span>
                                                ) : (
                                                    <span className="text-amber-500">Unmapped PIN</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 uppercase font-medium">{log.punch_state}</td>
                                            <td className="px-3 py-2 capitalize">{log.verify_method}</td>
                                            <td className="px-3 py-2">
                                                <StatusBadge status={log.sync_status} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>

                    <Pagination meta={deviceLogs.data?.meta} onPageChange={setLogPage} disabled={deviceLogs.loading} />
                    <div className="flex justify-end pt-2">
                        <Button variant="secondary" onClick={() => setShowLogsModal(false)}>
                            Close
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* USB Flash Upload Modal */}
            <Modal
                open={showUploadModal}
                title={`Upload Flash Log File: ${activeDeviceForUpload?.name || ''}`}
                onClose={() => setShowUploadModal(false)}
            >
                <form onSubmit={handleFileUpload} className="space-y-4">
                    <p className="text-xs text-slate-500">
                        Upload a ZKTeco <code>1_attlog.dat</code> file or comma-separated CSV attendance log from an offline flash drive.
                    </p>
                    <input
                        required
                        type="file"
                        accept=".dat,.csv,.txt"
                        className="w-full text-xs"
                        onChange={(e) => setUploadFile(e.target.files?.[0] || null)}
                    />
                    <div className="flex justify-end gap-3 pt-4 border-t border-slate-200 dark:border-slate-800">
                        <Button variant="secondary" onClick={() => setShowUploadModal(false)} disabled={uploading}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" disabled={uploading || !uploadFile}>
                            {uploading ? 'Importing...' : 'Upload & Process Logs'}
                        </Button>
                    </div>
                </form>
            </Modal>
            {confirmDialog}
        </div>
    );
}
