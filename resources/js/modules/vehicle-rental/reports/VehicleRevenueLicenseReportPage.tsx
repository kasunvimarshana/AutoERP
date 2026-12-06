/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvimarshana@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { toApiError } from '@/shared/api/apiError';
import {
    exportRentalReport,
    fetchVehicleInsuranceExpiryReport,
    fetchVehicleRevenueLicenseReport,
    type VehicleRevenueLicenseReportData,
    type VehicleRevenueLicenseReportParams,
} from '../rentalReportsApi';
import { useRentalReport } from './useRentalReport';

const initialFilters: VehicleRevenueLicenseReportParams = { status: 'all' };

const statusStyles = {
    expired: 'bg-rose-100 text-rose-900',
    expiring_soon: 'bg-amber-100 text-amber-950',
    active: 'bg-emerald-100 text-emerald-900',
    missing: 'bg-slate-100 text-slate-800',
};

const statusOptions = [
    { value: 'all', label: 'All licence statuses' },
    { value: 'expired', label: 'Expired' },
    { value: 'expiring_soon', label: 'Expiring soon' },
    { value: 'active', label: 'Valid beyond warning window' },
    { value: 'missing', label: 'Needs review' },
];

const evidenceOptions = [
    { value: '', label: 'All evidence' },
    { value: 'document', label: 'Vehicle document' },
    { value: 'legacy', label: 'Legacy vehicle metadata' },
    { value: 'missing_expiry', label: 'Expiry date missing' },
    { value: 'invalid_dates', label: 'Invalid licence dates' },
    { value: 'future_issue', label: 'Issue date is in the future' },
    { value: 'inactive', label: 'Pending or revoked licence' },
    { value: 'no_record', label: 'No licence on file' },
];

const ownershipOptions = [
    { value: '', label: 'All ownership types' },
    { value: 'company', label: 'Company owned' },
    { value: 'owner_leased', label: 'Owner leased' },
    { value: 'unverified', label: 'Supply unverified' },
];

const vehicleStatusOptions = [
    { value: '', label: 'All vehicle statuses' },
    { value: 'active', label: 'Active' },
    { value: 'rented', label: 'Rented' },
    { value: 'reserved', label: 'Reserved' },
    { value: 'under_service', label: 'Under service' },
    { value: 'blocked', label: 'Blocked' },
    { value: 'inactive', label: 'Inactive' },
    { value: 'sold', label: 'Sold' },
    { value: 'scrapped', label: 'Scrapped' },
];

function LicenceRow({ row }: { row: VehicleRevenueLicenseReportData['data'][number] }) {
    return (
        <tr>
            <td className="p-3">
                <div className="font-semibold text-slate-900">{row.vehicle_no}</div>
                {row.fleet_number !== row.vehicle_no && <div>{row.fleet_number}</div>}
                <div>{row.vehicle_status}</div>
            </td>
            <td className="p-3">
                <div>{row.ownership_type}</div>
                {row.owner_name && <div>{row.owner_name}</div>}
                {row.owner_agreement && <div>{row.owner_agreement}</div>}
                {row.ownership_records.filter(name => name !== row.owner_name).map(name =>
                    <div key={name}>Ownership record {name}</div>)}
            </td>
            <td className="p-3">{row.document_number}</td>
            <td className="whitespace-nowrap p-3">{row.issued_date ?? '—'}</td>
            <td className="whitespace-nowrap p-3">{row.raw_expire_date ?? '—'}</td>
            <td className="whitespace-nowrap p-3">{row.days_remaining_label}</td>
            <td className="p-3">
                <span className={'inline-block rounded-full px-2 py-1 font-semibold ' + statusStyles[row.status]}>{row.status_label}</span>
            </td>
            <td className="p-3">
                <div>{row.evidence_label}</div>
                {row.document_status && <div>Record marked {row.document_status.toLowerCase()}</div>}
                {!row.raw_expire_date && row.recorded_expire_date && <div>Recorded expiry {row.recorded_expire_date}</div>}
            </td>
        </tr>
    );
}

export default function VehicleRevenueLicenseReportPage({ insurance = false }: { insurance?: boolean }) {
    const title = insurance ? 'Vehicle Insurance Expiry Report' : 'Vehicle Revenue Licence Expiry Report';
    const document = insurance ? 'policy' : 'licence';
    const documentTitle = insurance ? 'Policy' : 'Licence';
    const endpoint = insurance ? 'insurance-expiry' : 'revenue-licenses';
    const [filters, setFilters] = useState(initialFilters);
    const [exporting, setExporting] = useState<'print' | 'pdf' | null>(null);
    const { appliedFilters, data, error, hasPendingFilters, loading, run, setError } = useRentalReport(
        initialFilters, insurance ? fetchVehicleInsuranceExpiryReport : fetchVehicleRevenueLicenseReport,
    );
    const pending = hasPendingFilters({ ...filters, page: appliedFilters.page });
    const pagination = data?.pagination;

    function update<Key extends keyof VehicleRevenueLicenseReportParams>(key: Key, value: VehicleRevenueLicenseReportParams[Key]) {
        setFilters(previous => ({ ...previous, [key]: value }));
    }

    function applyFilters(event: FormEvent) {
        event.preventDefault();
        const ready = { ...filters, search: filters.search?.trim() || undefined, page: undefined };
        setFilters(ready);
        run(ready);
    }

    async function exportReport(format: 'print' | 'pdf') {
        if (!data) return;
        setExporting(format);
        setError(null);
        const preview = format === 'print' ? window.open('', '_blank') : null;
        if (preview) preview.document.body.textContent = 'Preparing report…';
        try {
            const params = Object.fromEntries(Object.entries(appliedFilters).filter(([key]) => key !== 'page'));
            const extension = format === 'pdf' ? 'pdf' : 'html';
            const filename = insurance ? 'insurance-expiry' : 'revenue-licences';
            await exportRentalReport(endpoint, params, format, preview, `${filename}-${data.header.as_of_date}.${extension}`);
        } catch (failure) {
            preview?.close();
            setError(toApiError(failure));
        } finally {
            setExporting(null);
        }
    }

    return (
        <div className="space-y-6">
            <ContentHeader
                title={title}
                description={insurance ? 'Find policies due for renewal and vehicles with missing or incomplete insurance records.'
                    : 'Find upcoming renewals, expired licences, and gaps in vehicle licence records.'}
                actions={<div className="flex flex-wrap gap-2">
                    <LinkButton to="/vehicle-rental/reports" variant="secondary">Reports Hub</LinkButton>
                    {data && <>
                        <Button variant="secondary" disabled={pending || exporting !== null} loading={exporting === 'print'} onClick={() => void exportReport('print')}>Print Preview</Button>
                        <Button disabled={pending || exporting !== null} loading={exporting === 'pdf'} onClick={() => void exportReport('pdf')}>Download PDF</Button>
                    </>}
                </div>}
            />

            <Panel title="Filters">
                <form aria-label={`${documentTitle} expiry filters`} onSubmit={applyFilters} className="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <Input label="Search" type="search" maxLength={255} placeholder={`Vehicle, ${document}, or owner`} value={filters.search ?? ''}
                        onChange={event => update('search', event.target.value || undefined)} error={error?.fields.search?.[0]} />
                    <Select label={`${documentTitle} status`} options={insurance ? [{ value: 'all', label: 'All policy statuses' }, ...statusOptions.slice(1)] : statusOptions} value={filters.status} placeholder={null}
                        onChange={event => update('status', event.target.value as VehicleRevenueLicenseReportParams['status'])} error={error?.fields.status?.[0]} />
                    <Select label="Evidence" options={insurance ? evidenceOptions.filter(option => option.value !== 'legacy')
                        .map(option => ({ ...option, label: option.label.replace('licence', 'insurance policy') })) : evidenceOptions} value={filters.evidence ?? ''}
                        onChange={event => update('evidence', (event.target.value || undefined) as VehicleRevenueLicenseReportParams['evidence'])} error={error?.fields.evidence?.[0]} />
                    <Input label="Warning window (days)" type="number" min={0} step={1} placeholder="30" value={filters.warning_days ?? ''}
                        onChange={event => update('warning_days', event.target.value || undefined)} error={error?.fields.warning_days?.[0]} />
                    <Input label="Expiry from" type="date" max={filters.end_date || undefined} value={filters.start_date ?? ''}
                        onChange={event => update('start_date', event.target.value || undefined)} error={error?.fields.start_date?.[0]} />
                    <Input label="Expiry through" type="date" min={filters.start_date || undefined} value={filters.end_date ?? ''}
                        onChange={event => update('end_date', event.target.value || undefined)} error={error?.fields.end_date?.[0]} />
                    <Select label="Ownership" options={ownershipOptions} value={filters.ownership_type ?? ''}
                        onChange={event => update('ownership_type', (event.target.value || undefined) as VehicleRevenueLicenseReportParams['ownership_type'])} error={error?.fields.ownership_type?.[0]} />
                    <Select label="Vehicle status" options={vehicleStatusOptions} value={filters.vehicle_status ?? ''}
                        onChange={event => update('vehicle_status', (event.target.value || undefined) as VehicleRevenueLicenseReportParams['vehicle_status'])} error={error?.fields.vehicle_status?.[0]} />
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={loading}>Apply Filters</Button>
                        <Button type="button" variant="secondary" disabled={loading} onClick={() => {
                            setFilters(initialFilters);
                            run(initialFilters);
                        }}>Reset Filters</Button>
                    </div>
                    {(filters.start_date || filters.end_date) && <p className="text-sm text-slate-600 xl:col-span-3">Expiry dates exclude records without a verified expiry.</p>}
                </form>
            </Panel>

            <ErrorAlert error={error} inline />
            {loading && <LoadingState label={`Generating ${document} expiry report…`} />}
            {data && <>
                <div className="space-y-1 text-sm text-slate-700">
                    <p>As of {data.header.as_of_date} · Warning window {data.header.warning_days} days</p>
                    <p>{data.header.filter_summary.join(' · ')}</p>
                </div>
                {pending && <p className="text-sm text-slate-600">Apply the edited filters before exporting.</p>}
                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
                    {[
                        ['Matching vehicles', data.summary.total_vehicles],
                        [insurance ? 'Expired policies' : 'Expired licences', data.summary.expired_count],
                        ['Expiring soon', data.summary.expiring_soon_count],
                        ['Valid beyond warning window', data.summary.active_count],
                        ['Needs review', data.summary.missing_count],
                    ].map(([label, count]) => (
                        <div key={label} className="rounded-lg border border-slate-200 bg-white p-3">
                            <dt className="text-sm text-slate-600">{label}</dt>
                            <dd className="mt-1 text-2xl font-bold text-slate-900">{count}</dd>
                        </div>
                    ))}
                </dl>
                <Panel title={`${documentTitle} details`}>
                    {data.data.length > 0 ? <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={`${documentTitle} details table`}>
                        <table className="w-full text-left text-sm text-slate-700">
                            <thead className="bg-slate-50 text-slate-900">
                                <tr>{['Vehicle', 'Ownership and owner', `${documentTitle} number`, 'Issued', 'Expiry', 'Days to expiry', 'Status', 'Evidence'].map(label =>
                                    <th key={label} scope="col" className="p-3">{label}</th>
                                )}</tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {data.data.map(row => <LicenceRow key={row.vehicle_id} row={row} />)}
                            </tbody>
                        </table>
                    </div> : <p className="py-2 text-sm text-slate-600">No vehicles match these filters.</p>}
                </Panel>
                {pagination && pagination.total > pagination.per_page && <nav aria-label={`${documentTitle} report pages`} className="flex items-center gap-3">
                    <Button variant="secondary" disabled={pending || pagination.page <= 1}
                        onClick={() => run({ ...appliedFilters, page: pagination.page - 1 })}>Previous</Button>
                    <span className="text-sm">Page {pagination.page} of {Math.ceil(pagination.total / pagination.per_page)}</span>
                    <Button variant="secondary" disabled={pending || pagination.page * pagination.per_page >= pagination.total}
                        onClick={() => run({ ...appliedFilters, page: pagination.page + 1 })}>Next</Button>
                </nav>}
            </>}
        </div>
    );
}
