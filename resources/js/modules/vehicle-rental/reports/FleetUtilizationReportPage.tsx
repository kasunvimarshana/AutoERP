/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { VehicleLookupSelect } from '@/modules/vehicle/components/VehicleLookupSelect';
import type { VehicleSummary } from '@/modules/vehicle/vehicleTypes';
import React, { useState } from 'react';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Panel } from '@/shared/components/Panel';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { toApiError } from '@/shared/api/apiError';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import {
    exportRentalReport,
    fetchFleetUtilizationReport,
    FleetUtilizationReportParams,
} from '../rentalReportsApi';
import { useRentalReport } from './useRentalReport';

export default function FleetUtilizationReportPage() {
    const today = businessDateInputValue();
    const startOfMonth = today.slice(0, 7) + '-01';

    const [vehicle, setVehicle] = useState<VehicleSummary | null>(null);
    const [params, setParams] = useState<FleetUtilizationReportParams>({
        start_date: startOfMonth,
        end_date: today,
        ownership_type: 'all',
        custody_status: 'all',
    });

    const { appliedFilters, data, error, hasPendingFilters, loading, run, setError } = useRentalReport(params, fetchFleetUtilizationReport);
    const pendingFilters = hasPendingFilters(params);
    const [busyExport, setBusyExport] = useState<'print' | 'pdf' | null>(null);

    const handleExport = async (format: 'print' | 'pdf') => {
        setBusyExport(format);
        const preview = format === 'print' ? window.open('', '_blank') : null;
        if (preview) {
            preview.document.title = 'Preparing report…';
            preview.document.body.textContent = 'Preparing report…';
        }
        try {
            await exportRentalReport('fleet-utilization', { ...appliedFilters }, format, preview, `fleet-utilization-${appliedFilters.start_date}-to-${appliedFilters.end_date}.${format === 'pdf' ? 'pdf' : 'html'}`);
        } catch (e) {
            preview?.close();
            setError(toApiError(e));
        } finally {
            setBusyExport(null);
        }
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        run(params);
    };

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Fleet Utilization & Vehicle Status Report"
                description="Comprehensive physical fleet operational custody, period kilometer distance, and asset utilization analysis."
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <LinkButton
                            to="/vehicle-rental/reports"
                            variant="secondary"
                            size="sm"
                        >
                            &larr; Reports Hub
                        </LinkButton>
                        {data && (
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    disabled={busyExport !== null || pendingFilters}
                                    loading={busyExport === 'print'}
                                    onClick={() => void handleExport('print')}
                                >
                                    Print Preview
                                </Button>
                                <Button
                                    type="button"
                                    disabled={busyExport !== null || pendingFilters}
                                    loading={busyExport === 'pdf'}
                                    onClick={() => void handleExport('pdf')}
                                >
                                    Download PDF
                                </Button>
                            </>
                        )}
                    </div>
                }
            />

            {/* Filter Parameter Form */}
            <Panel title="Report Parameters">
                <form onSubmit={handleSubmit} className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5 items-end">
                    <Input
                        type="date"
                        label="Start Date"
                        value={params.start_date}
                        onChange={e => setParams(p => ({ ...p, start_date: e.target.value }))}
                        required
                    />
                    <Input
                        type="date"
                        label="End Date"
                        value={params.end_date}
                        onChange={e => setParams(p => ({ ...p, end_date: e.target.value }))}
                        required
                    />
                    <Select
                        label="Ownership Type"
                        value={params.ownership_type}
                        onChange={e => setParams(p => ({ ...p, ownership_type: e.target.value as FleetUtilizationReportParams['ownership_type'] }))}
                        options={[
                            { value: 'all', label: 'All Ownerships' },
                            { value: 'company', label: 'Company Owned' },
                            { value: 'owner_leased', label: 'Owner Leased' },
                        ]}
                        placeholder={null}
                    />
                    <Select
                        label="Custody Status"
                        value={params.custody_status}
                        onChange={e => setParams(p => ({ ...p, custody_status: e.target.value as FleetUtilizationReportParams['custody_status'] }))}
                        options={[
                            { value: 'all', label: 'All Statuses' },
                            { value: 'in_custody', label: 'In Custody' },
                            { value: 'available', label: 'Idle in this report' },
                            { value: 'planned', label: 'Planned' },
                        ]}
                        placeholder={null}
                    />
                    <VehicleLookupSelect value={vehicle} onChange={item => {
                        setVehicle(item);
                        setParams(filters => ({ ...filters, vehicle_id: item?.id }));
                    }} />
                    <div className="flex items-end">
                        <Button
                            type="submit"
                            disabled={loading}
                            loading={loading}
                            className="w-full"
                        >
                            Generate Report
                        </Button>
                    </div>
                </form>
            </Panel>

            <ErrorAlert error={error} inline />
            {data && pendingFilters && <p className="text-sm text-slate-600">Generate the report to apply the edited filters before exporting.</p>}

            {data && (
                <>
                    <p className="text-sm text-slate-600">{data.header.duration} · Status at {data.header.status_at_label}</p>
                    {/* KPI Metrics */}
                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Total Fleet</div>
                            <div className="mt-1 text-2xl font-bold text-slate-900">{data.summary.total_vehicles}</div>
                            <div className="mt-1 text-[11px] text-slate-500">Fleet assets in scope</div>
                        </div>
                        <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-blue-700">In Custody</div>
                            <div className="mt-1 text-2xl font-bold text-blue-900">{data.summary.in_custody_count}</div>
                            <div className="mt-1 text-[11px] text-blue-600">On active rental trip</div>
                        </div>
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-emerald-700">Idle in this report</div>
                            <div className="mt-1 text-2xl font-bold text-emerald-900">{data.summary.available_count}</div>
                            <div className="mt-1 text-xs text-slate-600">{data.summary.planned_count} planned</div>
                        </div>
                        <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-blue-700">Fleet Utilization</div>
                            <div className="mt-1 text-2xl font-bold text-blue-900">{data.summary.average_utilization_rate == null ? '—' : `${data.summary.average_utilization_rate}%`}</div>
                            <div className="mt-1 text-[11px] text-blue-600 font-medium">
                                {data.summary.covered_custody_days} of {data.summary.supply_days} supply days used
                            </div>
                        </div>
                        <div className="rounded-xl border border-amber-200 bg-amber-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-amber-700">Total KM Driven</div>
                            <div className="mt-1 text-2xl font-bold text-amber-900">{data.summary.total_distance_km.toLocaleString(undefined, { maximumFractionDigits: 6 })}</div>
                            <div className="mt-1 text-[11px] text-amber-600">Sum of running chart distances</div>
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-4 shadow-sm">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-slate-700">Owner Leased</div>
                            <div className="mt-1 text-2xl font-bold text-slate-900">{data.summary.owner_leased_count}</div>
                            <div className="mt-1 text-[11px] text-slate-500">Supplier fleet units</div>
                        </div>
                    </div>

                    {/* Report Table */}
                    <Panel title={`Fleet Custody & Utilization (${data.rows.length} Vehicles)`}>
                        <p className="mb-3 text-sm text-slate-600">
                            Utilization divides custody days within verified supply by recorded company or lease supply days. Each workspace date counts once per vehicle through the status cutoff. Distance comes from finalized Running Charts that start in the period.
                        </p>
                        {data.summary.unverified_supply_count > 0 && <p className="text-sm text-amber-800">
                            {data.summary.unverified_supply_count} vehicles have rental activity with unverified supply.
                        </p>}
                        {data.summary.uncovered_custody_days > 0 && <p className="text-sm text-amber-800">
                            {data.summary.uncovered_custody_days} custody days lack matching supply evidence.
                        </p>}
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead>
                                    <tr className="border-b border-slate-200 bg-slate-50 text-slate-600">
                                        <th className="py-2.5 px-3 font-semibold">Vehicle</th>
                                        <th className="py-2.5 px-3 font-semibold">Ownership</th>
                                        <th className="py-2.5 px-3 font-semibold">Owner / Supplier</th>
                                        <th className="py-2.5 px-3 font-semibold">Custody Status</th>
                                        <th className="py-2.5 px-3 font-semibold">Current Customer</th>
                                        <th className="py-2.5 px-3 font-semibold">Agreement</th>
                                        <th className="py-2.5 px-3 font-semibold">Driver</th>
                                        <th className="py-2.5 px-3 font-semibold text-right">Odometer</th>
                                        <th className="py-2.5 px-3 font-semibold text-right">Period KM</th>
                                        <th className="py-2.5 px-3 font-semibold text-right">Custody Days</th>
                                        <th className="py-2.5 px-3 font-semibold text-right">Supply Days</th>
                                        <th className="py-2.5 px-3 font-semibold text-right">Utilization %</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {data.rows.map(row => (
                                        <tr key={row.vehicle_id} className="hover:bg-slate-50/80">
                                            <td className="py-2.5 px-3 font-semibold text-slate-900">
                                                {row.registration_number}
                                                <div className="text-[10px] text-slate-400 font-normal">{row.vehicle_make_model}</div>
                                            </td>
                                            <td className="py-2.5 px-3">
                                                <span className={`inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-medium ${
                                                    row.ownership_type === 'Owner Leased'
                                                        ? 'bg-blue-50 text-blue-700 border border-blue-200'
                                                        : 'bg-slate-100 text-slate-700'
                                                }`}>
                                                    {row.ownership_type}
                                                </span>
                                            </td>
                                            <td className="py-2.5 px-3 text-slate-700">{row.owner_name}</td>
                                            <td className="py-2.5 px-3">
                                                <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ${
                                                    row.status_key === 'in_custody'
                                                        ? 'bg-blue-100 text-blue-800'
                                                        : row.status_key === 'planned'
                                                        ? 'bg-amber-100 text-amber-800'
                                                        : 'bg-emerald-100 text-emerald-800'
                                                }`}>
                                                    {row.custody_status}
                                                </span>
                                            </td>
                                            <td className="py-2.5 px-3 text-slate-800 font-medium">{row.current_customer}</td>
                                            <td className="py-2.5 px-3 text-slate-600">{row.current_agreement}</td>
                                            <td className="py-2.5 px-3 text-slate-600">{row.current_driver}</td>
                                            <td className="py-2.5 px-3 text-right font-mono text-slate-700">{row.current_odometer}</td>
                                            <td className="py-2.5 px-3 text-right font-semibold text-slate-900">{row.period_distance_km.toLocaleString(undefined, { maximumFractionDigits: 6 })}</td>
                                            <td className="py-2.5 px-3 text-right text-slate-700">{row.days_in_custody}</td>
                                            <td className="py-2.5 px-3 text-right text-slate-700">{row.supply_days}</td>
                                            <td className="py-2.5 px-3 text-right">
                                                <div className="font-semibold text-slate-900">{row.utilization_rate == null ? '—' : `${row.utilization_rate}%`}</div>
                                                {row.utilization_rate != null && <div className="h-1.5 w-16 bg-slate-200 rounded-full ml-auto mt-0.5 overflow-hidden">
                                                    <div
                                                        className="h-full bg-blue-600 rounded-full"
                                                        style={{ width: `${row.utilization_rate}%` }}
                                                    />
                                                </div>}
                                            </td>
                                        </tr>
                                    ))}
                                    {data.rows.length === 0 && (
                                        <tr>
                                            <td colSpan={12} className="py-8 text-center text-slate-400">
                                                No fleet vehicles match the selected criteria.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </Panel>
                </>
            )}
        </div>
    );
}
