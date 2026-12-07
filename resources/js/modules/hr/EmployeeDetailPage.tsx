/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { lazy, Suspense, useCallback, useEffect, useState } from 'react';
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
import { Tabs } from '@/shared/components/Tabs';
import { useOnDemandTab } from '@/shared/hooks/useOnDemandTab';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { EmployeeSummaryCard } from './components/EmployeeSummaryCard';
import { getEmployee, getEmployeeAccount, linkEmployeeAccount, searchEmployeeAccounts } from './hrApi';
import { hrPermissions } from './hrPermissions';
import type { Employee } from './hrTypes';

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
    const auth = useAuth();
    const canUpdate = hasPermission(auth, hrPermissions.employeesUpdate);
    const canLinkAccount = canUpdate && hasPermission(auth, accessPermissions.usersManageOrganizationAccess);
    const canOpenServiceJobs = useTenantRouteAccess('/vehicle-service/jobs');
    const id = Number(useParams().id);
    const [employee, setEmployee] = useState<Employee | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);
    const [account, setAccount] = useState<NamedResource | null>(null);
    const [showAccount, setShowAccount] = useState(false);
    const [accountBusy, setAccountBusy] = useState(false);
    const [accountReady, setAccountReady] = useState(false);
    const [accountError, setAccountError] = useState<ApiError | null>(null);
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
    if (!employee) return <ErrorAlert error={error} />;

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
                actions={canUpdate ? <LinkButton to={`/hr/employees/${id}/edit`}>Edit</LinkButton> : undefined}
            />
            <ErrorAlert error={error} />
            <EntityDetailLayout actions={<>
                {canLinkAccount && <Button variant="secondary" className="w-full" onClick={() => void openAccount()}>Manage sign-in account</Button>}
                {canOpenServiceJobs && <LinkButton to="/vehicle-service/jobs" variant="secondary" className="w-full">Assign service job</LinkButton>}
                <Button type="button" variant="secondary" className="w-full" onClick={() => tab.openTab('availability')}>Check availability</Button>
                <Button type="button" variant="secondary" className="w-full" onClick={() => tab.openTab('licenses')}>Review licenses</Button>
            </>}>
                <Panel className="p-0">
                    <Tabs<Tab> active={tab.activeTab} onChange={tab.openTab} tabs={tabs} />
                    <div className="p-5">
                        {tab.activeTab === 'summary' && <EmployeeSummaryCard employee={employee} />}
                        <Suspense fallback={<LoadingState label="Loading tab..." />}>
                            {tab.openedTabs.has('contacts') && <div hidden={tab.activeTab !== 'contacts'}><EmployeeContactTab employeeId={id} /></div>}
                            {tab.openedTabs.has('addresses') && <div hidden={tab.activeTab !== 'addresses'}><EmployeeAddressTab employeeId={id} /></div>}
                            {tab.openedTabs.has('documents') && <div hidden={tab.activeTab !== 'documents'}><EmployeeDocumentTab employeeId={id} /></div>}
                            {tab.openedTabs.has('skills') && <div hidden={tab.activeTab !== 'skills'}><EmployeeSkillTab employeeId={id} canManage={canUpdate} /></div>}
                            {tab.openedTabs.has('certifications') && <div hidden={tab.activeTab !== 'certifications'}><EmployeeCertificationTab employeeId={id} canManage={canUpdate} /></div>}
                            {tab.openedTabs.has('licenses') && <div hidden={tab.activeTab !== 'licenses'}><EmployeeLicenseTab employeeId={id} canManage={canUpdate} /></div>}
                            {tab.openedTabs.has('rates') && <div hidden={tab.activeTab !== 'rates'}><EmployeeRateTab employeeId={id} /></div>}
                            {tab.openedTabs.has('availability') && <div hidden={tab.activeTab !== 'availability'}><EmployeeAvailabilityTab employee={employee} onEmployeeChange={setEmployee} /></div>}
                            {tab.openedTabs.has('credentials') && <div hidden={tab.activeTab !== 'credentials'}><EmployeeCredentialTab employeeId={id} canManage={canUpdate} /></div>}
                            {tab.openedTabs.has('history') && <div hidden={tab.activeTab !== 'history'}><EmployeeStatusHistoryTab employeeId={id} /></div>}
                        </Suspense>
                    </div>
                </Panel>
            </EntityDetailLayout>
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
