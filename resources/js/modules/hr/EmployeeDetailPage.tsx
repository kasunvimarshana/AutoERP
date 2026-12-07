/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { lazy, Suspense, useCallback, useEffect, useId, useState } from 'react';
import { useParams } from 'react-router-dom';
import { hasPermission } from '@/modules/auth/accessControl';
import { accessPermissions } from '@/modules/access/accessPermissions';
import { useAuth } from '@/modules/auth/AuthProvider';
import { useTenantRouteAccess } from '@/modules/auth/useTenantRouteAccess';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { EntityDetailLayout } from '@/shared/components/EntityDetailLayout';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Modal } from '@/shared/components/Modal';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { TabPanel, Tabs } from '@/shared/components/Tabs';
import { Textarea } from '@/shared/components/Textarea';
import { useOnDemandTab } from '@/shared/hooks/useOnDemandTab';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { EmployeeSummaryCard } from './components/EmployeeSummaryCard';
import { changeEmployeeStatus, getEmployee, getEmployeeAccount, linkEmployeeAccount, searchEmployeeAccounts } from './hrApi';
import { hrPermissions } from './hrPermissions';
import type { Employee, EmployeeStatus } from './hrTypes';

const EmployeeContactTab = lazy(() => import('./components/EmployeeContactTab').then((module) => ({ default: module.EmployeeContactTab })));
const EmployeeAddressTab = lazy(() => import('./components/EmployeeAddressTab').then((module) => ({ default: module.EmployeeAddressTab })));
const EmployeeDocumentTab = lazy(() => import('./components/EmployeeDocumentTab').then((module) => ({ default: module.EmployeeDocumentTab })));
const EmployeeSkillTab = lazy(() => import('./components/EmployeeSkillTab').then((module) => ({ default: module.EmployeeSkillTab })));
const EmployeeCertificationTab = lazy(() => import('./components/EmployeeCertificationTab').then((module) => ({ default: module.EmployeeCertificationTab })));
const EmployeeLicenseTab = lazy(() => import('./components/EmployeeLicenseTab').then((module) => ({ default: module.EmployeeLicenseTab })));
const EmployeeRateTab = lazy(() => import('./components/EmployeeRateTab').then((module) => ({ default: module.EmployeeRateTab })));
const EmployeeAvailabilityTab = lazy(() => import('./components/EmployeeAvailabilityTab').then((module) => ({ default: module.EmployeeAvailabilityTab })));
const EmployeeStatusHistoryTab = lazy(() => import('./components/EmployeeStatusHistoryTab').then((module) => ({ default: module.EmployeeStatusHistoryTab })));
const EmployeeCredentialTab = lazy(() => import('./components/EmployeeCredentialTab').then((module) => ({ default: module.EmployeeCredentialTab })));

type Tab = 'summary' | 'contacts' | 'addresses' | 'documents' | 'skills' | 'certifications' | 'licenses' | 'rates' | 'availability' | 'credentials' | 'history';

const tabs = [
    { id: 'summary', label: 'Summary' },
    { id: 'contacts', label: 'Contacts' },
    { id: 'addresses', label: 'Addresses' },
    { id: 'documents', label: 'Documents' },
    { id: 'skills', label: 'Skills' },
    { id: 'certifications', label: 'Certifications' },
    { id: 'licenses', label: 'Licenses' },
    { id: 'rates', label: 'Rates' },
    { id: 'availability', label: 'Availability' },
    { id: 'credentials', label: 'Badges & Credentials' },
    { id: 'history', label: 'Status History' },
] satisfies Array<{ id: Tab; label: string }>;

export default function EmployeeDetailPage() {
    const id = Number(useParams().id);

    return <EmployeeDetail key={id} id={id} />;
}

function EmployeeDetail({ id }: { id: number }) {
    const auth = useAuth();
    const canUpdate = hasPermission(auth, hrPermissions.employeesUpdate);
    const canLinkAccount = canUpdate && hasPermission(auth, accessPermissions.usersManageOrganizationAccess);
    const canOpenServiceJobs = useTenantRouteAccess('/vehicle-service/jobs');
    const tabsId = useId();
    const [employee, setEmployee] = useState<Employee | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);
    const [account, setAccount] = useState<NamedResource | null>(null);
    const [showAccount, setShowAccount] = useState(false);
    const [accountBusy, setAccountBusy] = useState(false);
    const [accountReady, setAccountReady] = useState(false);
    const [accountError, setAccountError] = useState<ApiError | null>(null);
    const [showStatus, setShowStatus] = useState(false);
    const [nextStatus, setNextStatus] = useState<EmployeeStatus | ''>('');
    const [statusReason, setStatusReason] = useState('');
    const [statusBusy, setStatusBusy] = useState(false);
    const [statusError, setStatusError] = useState<ApiError | null>(null);
    const tab = useOnDemandTab<Tab>('summary');
    const searchAccounts = useCallback((params: LookupLoadParams) => searchEmployeeAccounts(id, params), [id]);

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (controller.signal.aborted) return;
            setLoading(true);
            setError(null);
        });
        getEmployee(id, controller.signal)
            .then((value) => {
                if (!controller.signal.aborted) setEmployee(value);
            })
            .catch((requestError) => {
                if (!controller.signal.aborted) setError(toApiError(requestError));
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [id]);

    if (loading) return <LoadingState label="Loading employee..." />;
    if (!employee) return <ErrorAlert error={error} inline />;

    const statusOptions = (employee.allowed_status_transitions ?? []).map((status) => ({
        value: status,
        label: status[0].toUpperCase() + status.slice(1).replaceAll('_', ' '),
    }));

    const saveStatus = async () => {
        if (!nextStatus || statusBusy) return;
        setStatusError(null);
        setStatusBusy(true);
        try {
            setEmployee(await changeEmployeeStatus(id, nextStatus, employee.row_version, statusReason.trim() || undefined));
            setShowStatus(false);
            tab.openTab('history');
        } catch (requestError) {
            setStatusError(toApiError(requestError));
        } finally {
            setStatusBusy(false);
        }
    };

    const openAccount = async () => {
        setShowAccount(true);
        setAccountReady(false);
        setAccountError(null);
        setAccountBusy(true);
        try {
            setAccount(await getEmployeeAccount(id));
            setAccountReady(true);
        } catch (requestError) {
            setAccountError(toApiError(requestError));
        } finally {
            setAccountBusy(false);
        }
    };

    const saveAccount = async () => {
        setAccountError(null);
        setAccountBusy(true);
        try {
            setEmployee(await linkEmployeeAccount(id, account?.id ?? null, employee.row_version));
            setShowAccount(false);
        } catch (requestError) {
            setAccountError(toApiError(requestError));
        } finally {
            setAccountBusy(false);
        }
    };

    return (
        <div>
            <ContentHeader
                title={employee.display_name}
                description={`${employee.employee_number} / ${employee.designation?.name ?? 'No designation'}`}
                badge={<StatusBadge status={employee.status} />}
                actions={canUpdate ? <LinkButton to={`/hr/employees/${id}/edit`}>Edit</LinkButton> : undefined}
            />
            <ErrorAlert error={error} />
            <EntityDetailLayout actions={<>
                {canUpdate && statusOptions.length > 0 && <Button variant="secondary" className="w-full" onClick={() => {
                    setNextStatus('');
                    setStatusReason('');
                    setStatusError(null);
                    setShowStatus(true);
                }}>Change employment status</Button>}
                {canLinkAccount && <Button variant="secondary" className="w-full" onClick={() => void openAccount()}>Manage sign-in account</Button>}
                {canOpenServiceJobs && <LinkButton to="/vehicle-service/jobs" variant="secondary" className="w-full">Assign service job</LinkButton>}
                <Button type="button" variant="secondary" className="w-full" onClick={() => tab.openTab('availability')}>Check availability</Button>
                <Button type="button" variant="secondary" className="w-full" onClick={() => tab.openTab('licenses')}>Review licenses</Button>
            </>}>
                <Panel className="p-0">
                    <Tabs<Tab> id={tabsId} active={tab.activeTab} onChange={tab.openTab} tabs={tabs} ariaLabel="Employee profile sections" />
                    <div className="p-5">
                        <TabPanel tabsId={tabsId} tabId="summary" active={tab.activeTab}><EmployeeSummaryCard employee={employee} /></TabPanel>
                        <Suspense fallback={<LoadingState label="Loading tab..." />}>
                            <TabPanel tabsId={tabsId} tabId="contacts" active={tab.activeTab} keepMounted>{tab.openedTabs.has('contacts') && <EmployeeContactTab employeeId={id} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="addresses" active={tab.activeTab} keepMounted>{tab.openedTabs.has('addresses') && <EmployeeAddressTab employeeId={id} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="documents" active={tab.activeTab} keepMounted>{tab.openedTabs.has('documents') && <EmployeeDocumentTab employeeId={id} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="skills" active={tab.activeTab} keepMounted>{tab.openedTabs.has('skills') && <EmployeeSkillTab employeeId={id} canManage={canUpdate} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="certifications" active={tab.activeTab} keepMounted>{tab.openedTabs.has('certifications') && <EmployeeCertificationTab employeeId={id} canManage={canUpdate} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="licenses" active={tab.activeTab} keepMounted>{tab.openedTabs.has('licenses') && <EmployeeLicenseTab employeeId={id} canManage={canUpdate} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="rates" active={tab.activeTab} keepMounted>{tab.openedTabs.has('rates') && <EmployeeRateTab employeeId={id} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="availability" active={tab.activeTab} keepMounted>{tab.openedTabs.has('availability') && <EmployeeAvailabilityTab employee={employee} onEmployeeChange={setEmployee} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="credentials" active={tab.activeTab} keepMounted>{tab.openedTabs.has('credentials') && <EmployeeCredentialTab employeeId={id} canManage={canUpdate} />}</TabPanel>
                            <TabPanel tabsId={tabsId} tabId="history" active={tab.activeTab} keepMounted>{tab.openedTabs.has('history') && <EmployeeStatusHistoryTab employeeId={id} employeeVersion={employee.row_version} />}</TabPanel>
                        </Suspense>
                    </div>
                </Panel>
            </EntityDetailLayout>
            <Modal open={showStatus} title="Change employment status" onClose={() => { if (!statusBusy) setShowStatus(false); }}>
                <form className="space-y-4" onSubmit={(event) => { event.preventDefault(); void saveStatus(); }}>
                    <ErrorAlert error={statusError} inline />
                    <Select label="New status" value={nextStatus} onChange={(event) => setNextStatus(event.target.value as EmployeeStatus | '')} options={statusOptions} required />
                    <Textarea label="Reason" value={statusReason} onChange={(event) => setStatusReason(event.target.value)} />
                    {nextStatus === 'terminated' && <p className="text-sm text-rose-800">Termination is permanent. The employee’s record and status history are retained.</p>}
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={statusBusy} onClick={() => setShowStatus(false)}>Cancel</Button>
                        <Button type="submit" variant={nextStatus === 'terminated' ? 'danger' : 'primary'} loading={statusBusy}>Save status</Button>
                    </div>
                </form>
            </Modal>
            <Modal open={showAccount} title="Employee Sign-in Account" onClose={() => { if (!accountBusy) setShowAccount(false); }}>
                <ErrorAlert error={accountError} inline />
                <LookupSelect label="Tenant account" value={account} onChange={setAccount} search={searchAccounts} disabled={accountBusy || !accountReady}
                    loadOnOpen minSearchLength={0} hint="Clear the account to unlink this employee’s self-service access." />
                <div className="mt-4 flex justify-end gap-2">
                    <Button variant="secondary" disabled={accountBusy} onClick={() => setShowAccount(false)}>Cancel</Button>
                    <Button disabled={accountBusy || !accountReady} onClick={() => void saveAccount()}>Save account link</Button>
                </div>
            </Modal>
        </div>
    );
}
