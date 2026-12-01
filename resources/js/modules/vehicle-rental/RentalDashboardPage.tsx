/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { QuantityDisplay } from '@/shared/components/QuantityDisplay';
import { fetchRentalDashboard, type RentalDashboardSummary } from './rentalDashboardApi';
import { RESERVATION_PERMISSION, RESERVATION_REGISTER_PATH } from './reservationApi';
import { FINANCE_PERMISSION, FINANCE_REGISTER_PATH } from './vehicleFinanceApi';
import { EXPENSE_PERMISSION, EXPENSE_REGISTER_PATH } from './rentalExpenseApi';
import { USE_PERMISSION, USE_REGISTER_PATH } from './vehicleUse';
import { CHART_PERMISSION, CHART_REGISTER_PATH } from './runningCharts';
import { INCIDENT_PERMISSION, INCIDENT_REGISTER_PATH } from './incidentEvidence';
import { AgreementKind, agreementPath, agreementPermissions } from './agreements';
import { RENTAL_REPORTS_PATH, RENTAL_REPORTS_PERMISSION } from './rentalReportsApi';

const customerAgreements = agreementPath(AgreementKind.Customer);
const ownerAgreements = agreementPath(AgreementKind.Owner);

const shortcuts = [
    { to: '/vehicle-rental/vehicles/available', label: 'Check Availability', permissions: [USE_PERMISSION.view] },
    { to: RESERVATION_REGISTER_PATH, label: 'Advance Reservations', permissions: [RESERVATION_PERMISSION.view] },
    { to: customerAgreements, label: 'Customer Agreements', permissions: [agreementPermissions.customer.view] },
    { to: ownerAgreements, label: 'Owner Agreements', permissions: [agreementPermissions.owner.view] },
    { to: USE_REGISTER_PATH, label: 'Vehicle Use & Custody', permissions: [USE_PERMISSION.view] },
    { to: CHART_REGISTER_PATH, label: 'Running Charts', permissions: [CHART_PERMISSION.view] },
    { to: '/vehicle-rental/running-chart/report', label: 'Print Running Chart', permissions: [RENTAL_REPORTS_PERMISSION, CHART_PERMISSION.view] },
    { to: EXPENSE_REGISTER_PATH, label: 'Fleet Expenses', permissions: [EXPENSE_PERMISSION.view] },
    { to: FINANCE_REGISTER_PATH, label: 'Vehicle Finance', permissions: [FINANCE_PERMISSION.view] },
    { to: INCIDENT_REGISTER_PATH, label: 'Damage Incidents', permissions: [INCIDENT_PERMISSION.view] },
    { to: RENTAL_REPORTS_PATH, label: 'Reports & Intelligence', permissions: [RENTAL_REPORTS_PERMISSION] },
];

export default function RentalDashboardPage() {
    const auth = useAuth();
    const canView = (permission: string) => hasPermission(auth, permission);
    const visibleShortcuts = shortcuts.filter(shortcut => shortcut.permissions.every(canView));
    const [data, setData] = useState<RentalDashboardSummary | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        fetchRentalDashboard(controller.signal)
            .then(res => {
                if (!controller.signal.aborted) {
                    setData(res);
                    setError(null);
                }
            })
            .catch(failure => {
                if (!controller.signal.aborted) {
                    setData(null);
                    setError(toApiError(failure));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, []);

    function reload() {
        setLoading(true);
        fetchRentalDashboard()
            .then(res => { setData(res); setError(null); })
            .catch(failure => { setData(null); setError(toApiError(failure)); })
            .finally(() => setLoading(false));
    }

    const m = data?.metrics;

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Vehicle Rental Operations Dashboard"
                description="Live operational overview of rental agreements, customer reservations, active fleet allocations, running charts, and vehicle finances."
                actions={<Button variant="secondary" onClick={reload} disabled={loading}>Reload</Button>}
            />

            <ErrorAlert error={error} inline />

            {loading ? (
                <LoadingState label="Loading rental dashboard…" />
            ) : m ? (
                <>
                    {/* KPI Summary Cards */}
                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Active Customer Rentals</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-slate-900">{m.active_customer_agreements}</span>
                                {canView(agreementPermissions.customer.view) && <Link to={customerAgreements} className="text-xs font-medium text-blue-600 hover:underline">View</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Owner Supply Agreements</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-slate-900">{m.active_owner_agreements}</span>
                                {canView(agreementPermissions.owner.view) && <Link to={ownerAgreements} className="text-xs font-medium text-blue-600 hover:underline">View</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Vehicles In Custody</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-emerald-600">{m.vehicles_in_custody}</span>
                                {canView(USE_PERMISSION.view) && <Link to={USE_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">Register</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Planned Deployments</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-amber-600">{m.planned_vehicle_uses}</span>
                                {canView(USE_PERMISSION.view) && <Link to={USE_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">View</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Pending Reservations</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-blue-600">{m.pending_reservations}</span>
                                {canView(RESERVATION_PERMISSION.view) && <Link to={RESERVATION_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">Bookings</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Due Finance Installments</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-rose-600">{m.due_finance_installments}</span>
                                {canView(FINANCE_PERMISSION.view) && <Link to={FINANCE_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">Finance</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Pending Expenses</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-amber-600">{m.pending_expenses}</span>
                                {canView(EXPENSE_PERMISSION.view) && <Link to={EXPENSE_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">Expenses</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Active Incidents</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-rose-600">{m.active_vehicle_incidents}</span>
                                {canView(INCIDENT_PERMISSION.view) && <Link to={INCIDENT_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">Incidents</Link>}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Active Fleet Outside Custody</span>
                            <div className="mt-2 flex items-baseline justify-between">
                                <span className="text-2xl font-bold text-slate-900">{m.available_fleet} <span className="text-sm font-normal text-slate-500">/ {m.total_fleet}</span></span>
                                <span className="text-xs text-slate-500">Active vehicles</span>
                            </div>
                        </div>
                    </div>

                    {/* Operational Navigation Shortcuts */}
                    {visibleShortcuts.length > 0 && <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h3 className="text-sm font-semibold uppercase tracking-wider text-slate-500">Operations & Workflow Hub</h3>
                        <div className="mt-3 flex flex-wrap gap-2">
                            {visibleShortcuts.map(shortcut => (
                                <LinkButton key={shortcut.to} to={shortcut.to} variant="secondary">{shortcut.label}</LinkButton>
                            ))}
                        </div>
                    </div>}

                    {/* Recent Operational Running Charts */}
                    {data.recent_running_charts && data.recent_running_charts.length > 0 && (
                        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                                <h3 className="font-semibold text-slate-900">Recent Running Charts</h3>
                                {canView(CHART_PERMISSION.view) && <Link to={CHART_REGISTER_PATH} className="text-xs font-medium text-blue-600 hover:underline">View All</Link>}
                            </div>
                            <div className="mt-3 overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                            {['Chart Reference', 'Vehicle', 'Customer Ref', 'Recorded Window', 'Distance', 'Status'].map(h => (
                                                <th className="px-3 py-2" key={h}>{h}</th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {data.recent_running_charts.map(chart => (
                                            <tr key={chart.id} className="transition-colors hover:bg-blue-50/40">
                                                <td className="px-3 py-2 font-medium text-slate-900">{chart.reference}</td>
                                                <td className="px-3 py-2 text-slate-700">{chart.vehicle_label}</td>
                                                <td className="px-3 py-2 text-slate-600">{chart.customer_reference ?? '—'}</td>
                                                <td className="px-3 py-2 text-slate-600">
                                                    {formatBusinessDateTime(chart.starts_at)} — {formatBusinessDateTime(chart.ends_at)}
                                                </td>
                                                <td className="px-3 py-2 font-semibold text-slate-900">
                                                    {chart.total_km ? <><QuantityDisplay value={chart.total_km} /> km</> : '—'}
                                                </td>
                                                <td className="px-3 py-2"><StatusBadge status={chart.status} /></td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </>
            ) : null}
        </div>
    );
}
