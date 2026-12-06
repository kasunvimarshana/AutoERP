/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { Link } from 'react-router-dom';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { reportingPermissions } from '@/modules/reporting/reportingPermissions';
import { LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Panel } from '@/shared/components/Panel';
import { INCIDENT_PERMISSION } from './incidentEvidence';
import { agreementPermissions } from './agreements';
import { CHART_PERMISSION } from './runningCharts';
import { FINANCE_PERMISSION } from './vehicleFinanceApi';
import { USE_PERMISSION } from './vehicleUse';
import { canViewWorkReport, workReportCard } from './reports/rentalWorkReports';

interface ReportCard {
    title: string;
    description: string;
    to: string;
    permission?: string;
    badge?: string;
    badgeColor?: string;
    workReport?: ReturnType<typeof workReportCard>['workReport'];
}

interface ReportSection {
    category: string;
    description: string;
    reports: ReportCard[];
}

export default function RentalReportsPage() {
    const auth = useAuth();
    const canViewCharts = hasPermission(auth, CHART_PERMISSION.view);
    const canViewSharedReports = auth.enabledModulesLoaded
        && parseEnabledTenantModules(auth.enabledModules)?.has(TENANT_MODULE_CODE.REPORTING)
        && hasPermission(auth, reportingPermissions.view);
    const sections: ReportSection[] = [
        {
            category: 'Fleet Operations & Compliance Reports',
            description: 'Physical fleet utilization, custody tracking, regulatory licence expirations, and trip sheets.',
            reports: [
                workReportCard('reservation-pipeline'),
                workReportCard('dispatch-schedule'),
                workReportCard('return-schedule'),
                {
                    title: 'Fleet Utilization & Status Report',
                    description: 'Physical asset availability, custody status, planned assignments, ownership type, period distance, and utilization rates.',
                    to: '/vehicle-rental/reports/fleet-utilization',
                    badge: 'Fleet Operations',
                    badgeColor: 'bg-blue-100 text-blue-800 border-blue-200',
                },
                {
                    title: 'Vehicle Revenue Licence Expiry Report',
                    description: 'Find upcoming renewals, expired licences, and gaps in vehicle licence records.',
                    to: '/vehicle-rental/reports/revenue-licenses',
                    badge: 'Compliance',
                    badgeColor: 'bg-rose-100 text-rose-800 border-rose-200',
                },
                {
                    title: 'Vehicle Insurance Expiry Report',
                    description: 'Review insurance policy expiry dates, upcoming renewals, and missing policy records.',
                    to: '/vehicle-rental/reports/insurance-expiry',
                },
                {
                    title: 'Running Chart 31-Day Matrix Sheet',
                    description: 'Official monthly trip sheet with daily odometers, comparative/cumulative mileage, overtime hours, night outs, and pass outlays.',
                    to: '/vehicle-rental/running-chart/report',
                    permission: CHART_PERMISSION.view,
                    badge: 'Lessee & Owner Sheet',
                    badgeColor: 'bg-emerald-100 text-emerald-800 border-emerald-200',
                },
                {
                    title: 'Vehicle Availability Query',
                    description: 'Search fleet availability across planned dispatches and active customer custody to prevent booking collisions.',
                    to: '/vehicle-rental/vehicles/available',
                    permission: USE_PERMISSION.view,
                    badge: 'Dispatch',
                    badgeColor: 'bg-slate-100 text-slate-700 border-slate-200',
                },
            ],
        },
        {
            category: 'Commercial Revenue & Receivables',
            description: 'Customer rental billing, lease cycles, extra usage revenue, and customer aging analysis.',
            reports: [
                workReportCard('customer-renewals'),
                workReportCard('customer-billing-cycles'),
                workReportCard('security-deposits'),
                {
                    title: 'Rental Revenue & Commercial Billing Summary',
                    description: 'Customer agreement revenue totals, base rent billing, excess distance charges, overtime, night outs, and toll reimbursements.',
                    to: '/vehicle-rental/reports/rental-revenue',
                    badge: 'Revenue P&L',
                    badgeColor: 'bg-blue-100 text-blue-800 border-blue-200',
                },
                {
                    title: "Lessee's Outstanding Age Analysis",
                    description: 'Customer receivables aging report grouped by client, rental agreement reference, and individual vehicle with aging days.',
                    to: '/vehicle-rental/reports/lessee-outstanding',
                    badge: 'Receivables Aging',
                    badgeColor: 'bg-amber-100 text-amber-800 border-amber-200',
                },
                {
                    title: 'Customer Agreements & Base Rent Billing',
                    description: 'Active commercial customer contracts, base rent billing cycles, usage charge assessments, and security deposit receipts.',
                    to: '/vehicle-rental/customer/agreements',
                    permission: agreementPermissions.customer.view,
                    badge: 'Contracts',
                    badgeColor: 'bg-slate-100 text-slate-800 border-slate-200',
                },
            ],
        },
        {
            category: 'Supplier Payables & Financial Performance',
            description: 'External owner supply settlements, vehicle profit & loss, direct operating costs, and risk management.',
            reports: [
                workReportCard('owner-renewals'),
                workReportCard('owner-billing-cycles'),
                workReportCard('expense-recoveries'),
                {
                    title: 'Vehicle Owner Disbursement & Payables Ledger',
                    description: 'Posted owner bills, recorded withholding, and allocated payments.',
                    to: '/vehicle-rental/reports/owner-disbursements',
                    badge: 'Lessor Payables',
                    badgeColor: 'bg-blue-100 text-blue-800 border-blue-200',
                },
                ...(canViewSharedReports ? [{
                    title: 'Rental Owner Payment Vouchers',
                    description: 'Review each cash or cheque voucher, its status, and the rental bills it covers.',
                    to: '/reports/vehicle-rental.owner-vouchers',
                }] : []),
                {
                    title: 'Rental Document Reconciliation',
                    description: 'Trace customer and owner documents through agreement sources, payment allocations, balances, and posted journals.',
                    to: '/vehicle-rental/reports/reconciliation',
                },
                {
                    title: 'Fleet Vehicle Profitability & Unit Economics',
                    description: 'Vehicle-level profit & loss, direct operating costs (owner lease, fuel, maintenance, tolls), gross margins, and per-kilometer economics.',
                    to: '/vehicle-rental/reports/vehicle-profitability',
                    badge: 'Unit Economics',
                    badgeColor: 'bg-emerald-100 text-emerald-800 border-emerald-200',
                },
                {
                    title: 'Rental Incident & Damage Risk Report',
                    description: 'Recorded incidents, review outcomes, and evidence counts.',
                    to: '/vehicle-rental/reports/incidents-summary',
                    permission: INCIDENT_PERMISSION.view,
                    badge: 'Risk & Claims',
                    badgeColor: 'bg-rose-100 text-rose-800 border-rose-200',
                },
                {
                    title: 'Vehicle Finance & Bank Leasing Payables',
                    description: 'Bank leasing contracts, installment amortization schedules, due status sync, and inbound supplier invoices.',
                    to: '/vehicle-rental/finance-agreements',
                    permission: FINANCE_PERMISSION.view,
                    badge: 'Bank Leases',
                    badgeColor: 'bg-slate-100 text-slate-800 border-slate-200',
                },
            ],
        },
    ];
    if (canViewSharedReports) {
        sections.push({
            category: 'Rental Registers',
            description: 'Browse and export detailed records using the Reporting module.',
            reports: [
                ['Daily Running Chart', 'running-chart', 'Review trip readings and recorded usage by chart.'],
                ['Driver Overtime and Night-Out', 'driver-overtime', 'Review overtime tiers and night-outs per chart.'],
                ['Customer Rental Agreements', 'customer-agreements', 'Review customer agreements by their service start dates.'],
                ['Owner Rental Agreements', 'owner-agreements', 'Review owner agreements and supplied vehicles.'],
                ['Rental Reservations', 'reservations', 'Browse recorded reservations across all lifecycle statuses.'],
                ['Vehicle Lease Installments', 'lease-installments', 'Review the due schedule, recorded payments, and balances.'],
                ['Fleet Rental Expenses', 'expenses', 'Review rental costs by expense date, vehicle, and currency.'],
            ].map(([title, key, description]) => ({ title, description, to: `/reports/vehicle-rental.${key}` })),
        });
    }

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Vehicle Rental Reports & Business Intelligence"
                description="Comprehensive reporting suite covering fleet operational custody, regulatory compliance, commercial revenue, lessor disbursements, and asset profitability."
            />

            {/* Featured Running Chart Banner */}
            {canViewCharts && <div className="rounded-2xl border border-blue-200 bg-gradient-to-r from-blue-50/80 via-slate-50 to-white p-6 shadow-sm">
                <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                    <div>
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800">
                            Sri Lankan Monthly Basis Standard (pmdeblogsheet2.frx / pmcre1logsheet2.frx)
                        </span>
                        <h2 className="mt-2 text-xl font-bold text-slate-900">
                            Running Chart Landscape A4 Matrix Sheet
                        </h2>
                        <p className="mt-1 max-w-2xl text-sm text-slate-600">
                            Generate the complete 31-day operational sheet with comparative & cumulative mileage, overtime hours, night outs, expressway toll passes, and driver/owner signatures in both Lessee and Owner modes.
                        </p>
                    </div>
                    <div className="shrink-0 flex items-center gap-3">
                        <LinkButton
                            to="/vehicle-rental/running-chart/report"
                            size="md"
                        >
                            Open Running Chart Sheet
                        </LinkButton>
                    </div>
                </div>
            </div>}

            {/* Report Sections */}
            <div className="space-y-6">
                {sections.map(section => (
                    <Panel key={section.category} title={section.category}>
                        <p className="mb-4 text-xs text-slate-500">{section.description}</p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {section.reports.filter(report => report.workReport
                                ? canViewWorkReport(auth, report.workReport)
                                : !report.permission || hasPermission(auth, report.permission)).map(report => (
                                <Link
                                    key={report.title}
                                    to={report.to}
                                    className="group relative flex flex-col justify-between rounded-xl border border-slate-200 bg-slate-50/50 p-4 transition hover:border-blue-300 hover:bg-white hover:shadow-sm"
                                >
                                    <div>
                                        <div className="flex items-center justify-between gap-2">
                                            <h3 className="font-semibold text-slate-900 group-hover:text-blue-600 transition">
                                                {report.title}
                                            </h3>
                                            {report.badge && (
                                                <span className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider ${report.badgeColor ?? 'bg-slate-100 text-slate-700'}`}>
                                                    {report.badge}
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-1.5 text-xs text-slate-600 line-clamp-2">
                                            {report.description}
                                        </p>
                                    </div>
                                    <span className="mt-3 inline-flex items-center gap-1 text-xs font-semibold text-blue-600 group-hover:underline">
                                        View report &rarr;
                                    </span>
                                </Link>
                            ))}
                        </div>
                    </Panel>
                ))}
            </div>
        </div>
    );
}
