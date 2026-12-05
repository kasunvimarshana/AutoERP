/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { Button } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { RentalBillingSummaryMoney } from './RentalBillingSummaryMoney';
import { LoadingState } from '@/shared/components/LoadingState';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Pagination } from '@/shared/components/Pagination';
import { Tabs } from '@/shared/components/Tabs';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { AgreementKind, agreementPermissions } from './agreements';
import { BILLING_PERMISSION } from './baseRentBillingApi';
import {
    listRentalBillingDocuments,
    getRentalBillingSummary,
    type RentalBillingSummary,
    type PaginatedBillingDocuments,
} from './rentalBillingApi';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import { RentalInvoiceCreateModal } from './RentalInvoiceCreateModal';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import { RentalQuotationPreviewModal } from './RentalQuotationPreviewModal';
import { RentalOwnerBillPreviewModal } from './RentalOwnerBillPreviewModal';

const STATUS_OPTIONS = [
    { value: 'draft', label: 'Draft' },
    { value: 'approved', label: 'Approved' },
    { value: 'posted', label: 'Posted' },
    { value: 'partially_paid', label: 'Partially Paid' },
    { value: 'paid', label: 'Fully Paid' },
    { value: 'cancelled', label: 'Cancelled' },
];

const BALANCE_STATUS_OPTIONS = [
    { value: 'unpaid', label: 'Unpaid' },
    { value: 'partially_paid', label: 'Partially Paid' },
    { value: 'paid', label: 'Fully Paid' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'overpaid', label: 'Overpaid' },
];

export default function RentalInvoicesAndBillsPage() {
    const auth = useAuth();
    const canCustomerView = hasPermission(auth, agreementPermissions.customer.view);
    const canOwnerView = hasPermission(auth, agreementPermissions.owner.view);
    const canCustomerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Customer]);
    const canOwnerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Owner]);

    const [tab, setTab] = useState<'ar' | 'ap'>(() => (!canCustomerView && canOwnerView ? 'ap' : 'ar'));

    // Keep tab in sync with permissions if changed
    useEffect(() => {
        if (!canCustomerView && canOwnerView && tab === 'ar') {
            queueMicrotask(() => setTab('ap'));
        } else if (canCustomerView && !canOwnerView && tab === 'ap') {
            queueMicrotask(() => setTab('ar'));
        }
    }, [canCustomerView, canOwnerView, tab]);

    // Summary metrics
    const [summary, setSummary] = useState<RentalBillingSummary | null>(null);

    // List and pagination
    const [paginated, setPaginated] = useState<PaginatedBillingDocuments>({
        data: [],
        meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null },
    });
    const [loadingList, setLoadingList] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    // Filters
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [balanceFilter, setBalanceFilter] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [page, setPage] = useState(1);

    // Modals
    const [selectedDetailId, setSelectedDetailId] = useState<number | null>(null);
    const [invoiceCreateOpen, setInvoiceCreateOpen] = useState(false);
    const [invoiceCreateMode, setInvoiceCreateMode] = useState<'cycle' | 'base'>('cycle');
    const [invoiceCreatePrefill, setInvoiceCreatePrefill] = useState<{ agreementId?: number }>({});
    const [ownerSettlementOpen, setOwnerSettlementOpen] = useState(false);
    const [settlePrefill, setSettlePrefill] = useState<{ agreementId?: number; startDate?: string; endDate?: string; whtRate?: string }>({});
    const [quotationPreviewOpen, setQuotationPreviewOpen] = useState(false);
    const [ownerBillPreviewOpen, setOwnerBillPreviewOpen] = useState(false);

    const loadSummary = useCallback(async (signal?: AbortSignal) => {
        try {
            const data = await getRentalBillingSummary(signal);
            setSummary(data);
        } catch {
            // Non-critical, ignore summary error
        }
    }, []);

    const loadDocuments = useCallback(async (signal?: AbortSignal) => {
        setLoadingList(true);
        setError(null);
        try {
            const result = await listRentalBillingDocuments(
                {
                    direction: tab === 'ar' ? 'outbound' : 'inbound',
                    search: search.trim() || undefined,
                    status: statusFilter || undefined,
                    balance_status: balanceFilter || undefined,
                    date_from: dateFrom || undefined,
                    date_to: dateTo || undefined,
                    page,
                    per_page: 25,
                },
                signal
            );
            setPaginated(result);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setLoadingList(false);
        }
    }, [tab, search, statusFilter, balanceFilter, dateFrom, dateTo, page]);

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (!controller.signal.aborted) void loadSummary(controller.signal);
        });
        return () => controller.abort();
    }, [loadSummary]);

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (!controller.signal.aborted) void loadDocuments(controller.signal);
        });
        return () => controller.abort();
    }, [loadDocuments]);

    function handleTabSwitch(nextTab: 'ar' | 'ap') {
        if (nextTab === tab) return;
        setTab(nextTab);
        setPage(1);
    }

    function handleRefreshAll() {
        loadSummary();
        loadDocuments();
    }

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Invoices & Vehicle Owner Bills"
                description="Centralized financial billing cockpit for Customer Invoices (AR) and Vehicle Owner Payables (AP)."
                actions={
                    <>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={handleRefreshAll}
                            title="Refresh register data"
                        >
                            Refresh
                        </Button>

                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => {
                                if (tab === 'ar') {
                                    setQuotationPreviewOpen(true);
                                } else {
                                    setOwnerBillPreviewOpen(true);
                                }
                            }}
                            title={tab === 'ar' ? 'Preview Quotation Document' : 'Preview Pro-Forma Settlement'}
                        >
                            <span>📄</span>
                            <span className="ml-1">{tab === 'ar' ? 'Quotation Preview' : 'Settlement Preview'}</span>
                        </Button>

                        {canCustomerBill && (
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => {
                                        setInvoiceCreateMode('base');
                                        setInvoiceCreateOpen(true);
                                    }}
                                >
                                    + Advance Base Rent
                                </Button>

                                <Button
                                    type="button"
                                    variant="primary"
                                    onClick={() => {
                                        setInvoiceCreateMode('cycle');
                                        setInvoiceCreateOpen(true);
                                    }}
                                >
                                    + Billing Cycle Invoice
                                </Button>
                            </>
                        )}

                        {canOwnerBill && (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => setOwnerSettlementOpen(true)}
                            >
                                + Owner Settlement Bill
                            </Button>
                        )}
                    </>
                }
            />

            {/* Error Notification */}
            <ErrorAlert error={error} inline />

            {/* Direct Page Switcher */}
            <div className="flex items-center gap-4 text-xs font-semibold text-slate-500 border-b border-slate-200 pb-2">
                <span className="text-slate-400">Dedicated Views:</span>
                <Link
                    to="/vehicle-rental/customer-invoices"
                    className="text-blue-600 hover:text-blue-800 hover:underline font-semibold"
                >
                    Customer Invoices Page (AR) &rarr;
                </Link>
                <span className="text-slate-300">|</span>
                <Link
                    to="/vehicle-rental/owner-bills"
                    className="text-blue-600 hover:text-blue-800 hover:underline font-semibold"
                >
                    Vehicle Owner Bills Page (AP) &rarr;
                </Link>
            </div>

            {/* Navigation Tabs (AR vs AP) */}
            <Tabs
                tabs={[
                    ...(canCustomerView ? [{
                        id: 'ar' as const,
                        label: 'Customer Invoices (AR)',
                        badge: summary?.customer_ar ? (
                            <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${
                                summary.customer_ar.overdue_count > 0 ? 'bg-rose-100 text-rose-800' : 'bg-blue-100 text-blue-800'
                            }`}>
                                {summary.customer_ar.overdue_count > 0 ? `${summary.customer_ar.overdue_count} Overdue` : 'Active'}
                            </span>
                        ) : undefined,
                    }] : []),
                    ...(canOwnerView ? [{
                        id: 'ap' as const,
                        label: 'Vehicle Owner Bills (AP)',
                        badge: summary?.owner_ap ? (
                            <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${
                                summary.owner_ap.overdue_count > 0 ? 'bg-rose-100 text-rose-800' : 'bg-emerald-100 text-emerald-800'
                            }`}>
                                {summary.owner_ap.overdue_count > 0 ? `${summary.owner_ap.overdue_count} Overdue` : 'Active'}
                            </span>
                        ) : undefined,
                    }] : []),
                ]}
                active={tab}
                onChange={handleTabSwitch}
            />

            {/* Metric KPI Cards */}
            {tab === 'ar' && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Total Invoiced (AR)
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-slate-900">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.customer_ar} metric="total_invoiced" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Total gross charges billed</div>
                    </div>

                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Total Collected
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-emerald-600">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.customer_ar} metric="total_collected" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Paid customer receipts</div>
                    </div>

                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Outstanding Receivables
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-blue-600">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.customer_ar} metric="total_outstanding" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Current open receivables</div>
                    </div>

                    <div className="p-4 rounded-xl border border-rose-200 bg-rose-50/50 shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-rose-700">
                            Overdue Receivables
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-rose-600">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.customer_ar} metric="overdue_amount" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-rose-800">
                            {summary ? `${summary.customer_ar.overdue_count} invoices overdue` : '-'}
                        </div>
                    </div>
                </div>
            )}

            {tab === 'ap' && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Owner Charges at Stated Rates
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-slate-900">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.owner_ap} metric="total_gross_billed" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Gross lessor lease hire</div>
                    </div>

                    <div className="p-4 rounded-xl border border-amber-200 bg-amber-50/50 shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-amber-800">
                            Withholding Tax
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-amber-700">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.owner_ap} metric="total_wht_withheld" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-amber-800">Statutory tax retained</div>
                    </div>

                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Net Paid to Owners
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-emerald-600">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.owner_ap} metric="total_net_paid" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Total owner disbursements</div>
                    </div>

                    <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs">
                        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Outstanding Payables
                        </div>
                        <div className="mt-2 text-xl font-bold font-mono text-blue-600">
                            {summary ? <RentalBillingSummaryMoney summary={summary?.owner_ap} metric="total_outstanding" /> : '-'}
                        </div>
                        <div className="mt-1 text-xs text-slate-400">Net payable balance due</div>
                    </div>
                </div>
            )}

            {/* Filter Bar */}
            <div className="p-4 rounded-xl border border-slate-200 bg-white shadow-2xs space-y-4">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <Input
                        label="Search"
                        placeholder="Invoice #, party name, agreement ref..."
                        value={search}
                        onChange={e => {
                            setSearch(e.target.value);
                            setPage(1);
                        }}
                    />

                    <Select
                        label="Document Status"
                        options={STATUS_OPTIONS}
                        value={statusFilter}
                        onChange={e => {
                            setStatusFilter(e.target.value);
                            setPage(1);
                        }}
                        placeholder="All Statuses"
                    />

                    <Select
                        label="Balance Status"
                        options={BALANCE_STATUS_OPTIONS}
                        value={balanceFilter}
                        onChange={e => {
                            setBalanceFilter(e.target.value);
                            setPage(1);
                        }}
                        placeholder="All Balances"
                    />

                    <Input
                        label="From Date"
                        type="date"
                        value={dateFrom}
                        onChange={e => {
                            setDateFrom(e.target.value);
                            setPage(1);
                        }}
                    />

                    <Input
                        label="To Date"
                        type="date"
                        value={dateTo}
                        onChange={e => {
                            setDateTo(e.target.value);
                            setPage(1);
                        }}
                    />
                </div>
            </div>

            {/* Documents Table */}
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-2xs">
                {loadingList && <LoadingState label="Loading billing documents..." />}

                {!loadingList && (
                    <table className="min-w-full text-xs text-left divide-y divide-slate-200">
                        <thead className="bg-slate-50 text-slate-600 font-semibold">
                            <tr>
                                <th className="py-3 px-4">Document #</th>
                                <th className="py-3 px-4">Date</th>
                                <th className="py-3 px-4">Due Date</th>
                                <th className="py-3 px-4">{tab === 'ar' ? 'Customer' : 'Vehicle Owner'}</th>
                                <th className="py-3 px-4">Agreement Ref</th>
                                <th className="py-3 px-4">Vehicle</th>
                                {tab === 'ap' && <th className="py-3 px-4 text-right">Charges at Stated Rates</th>}
                                {tab === 'ap' && <th className="py-3 px-4 text-right">Withholding</th>}
                                <th className="py-3 px-4 text-right">{tab === 'ar' ? 'Grand Total' : 'Net Payable'}</th>
                                <th className="py-3 px-4 text-right">Paid</th>
                                <th className="py-3 px-4 text-right">Balance Due</th>
                                <th className="py-3 px-4 text-center">Status</th>
                                <th className="py-3 px-4 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 text-slate-800">
                            {paginated.data.map(doc => (
                                <tr
                                    key={doc.id}
                                    onClick={() => setSelectedDetailId(doc.id)}
                                    className="cursor-pointer hover:bg-slate-50/75 transition-colors"
                                >
                                    <td className="py-3 px-4 font-mono font-bold text-slate-900">
                                        {doc.invoice_number}
                                    </td>
                                    <td className="py-3 px-4 text-slate-600">
                                        {doc.invoice_date ?? '-'}
                                    </td>
                                    <td className="py-3 px-4 text-slate-600">
                                        {doc.due_date ?? '-'}
                                    </td>
                                    <td className="py-3 px-4">
                                        <div className="font-medium text-slate-900">{doc.party.name}</div>
                                        <div className="text-2xs text-slate-400">{doc.party.code}</div>
                                    </td>
                                    <td className="py-3 px-4 font-medium text-slate-700">
                                        {doc.agreement?.reference ?? '-'}
                                    </td>
                                    <td className="py-3 px-4">
                                        {doc.vehicle?.registration_number ? (
                                            <div>
                                                <div className="font-semibold text-slate-900">
                                                    {doc.vehicle.registration_number}
                                                </div>
                                                <div className="text-2xs text-slate-400">
                                                    {doc.vehicle.make_model}
                                                </div>
                                            </div>
                                        ) : (
                                            <span className="text-slate-400">-</span>
                                        )}
                                    </td>
                                    {tab === 'ap' && (
                                        <td className="py-3 px-4 text-right font-mono text-slate-700">
                                            <MoneyDisplay value={doc.gross_amount} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                        </td>
                                    )}
                                    {tab === 'ap' && (
                                        <td className="py-3 px-4 text-right font-mono text-amber-700">
                                            {Number(doc.wht_amount) > 0 ? (
                                                <>- <MoneyDisplay value={doc.wht_amount} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision /></>
                                            ) : (
                                                '-'
                                            )}
                                        </td>
                                    )}
                                    <td className="py-3 px-4 text-right font-mono font-bold text-slate-900">
                                        <MoneyDisplay value={doc.grand_total} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                    </td>
                                    <td className="py-3 px-4 text-right font-mono font-medium text-emerald-600">
                                        <MoneyDisplay value={doc.paid_total} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                    </td>
                                    <td className="py-3 px-4 text-right font-mono font-bold">
                                        <span className={Number(doc.balance_due) > 0 ? 'text-rose-600' : 'text-slate-400'}>
                                            <MoneyDisplay value={doc.balance_due} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                        </span>
                                    </td>
                                    <td className="py-3 px-4 text-center">
                                        <div className="flex flex-col items-center gap-1">
                                            <StatusBadge status={doc.status} />
                                            {doc.balance_status === 'overdue' && (
                                                <span className="text-2xs font-bold text-rose-700">Overdue</span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-3 px-4 text-right" onClick={e => e.stopPropagation()}>
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={() => setSelectedDetailId(doc.id)}
                                        >
                                            View
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                            {paginated.data.length === 0 && (
                                <tr>
                                    <td colSpan={tab === 'ap' ? 13 : 11} className="py-8 text-center text-slate-400">
                                        No billing documents found matching the selected filters.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                )}

                {/* Pagination */}
                <div className="p-4 border-t border-slate-200">
                    <Pagination
                        meta={paginated.meta}
                        onPageChange={nextPage => setPage(nextPage)}
                        disabled={loadingList}
                    />
                </div>
            </div>

            {/* Document Detail Modal */}
            <RentalBillingDocumentDetailModal
                open={Boolean(selectedDetailId)}
                documentId={selectedDetailId}
                onClose={() => setSelectedDetailId(null)}
                onDocumentUpdated={handleRefreshAll}
            />

            {/* Invoice Creation Wizard Modal */}
            <RentalInvoiceCreateModal
                open={invoiceCreateOpen}
                onClose={() => {
                    setInvoiceCreateOpen(false);
                    setInvoiceCreatePrefill({});
                }}
                initialMode={invoiceCreateMode}
                initialAgreementId={invoiceCreatePrefill.agreementId}
                onInvoiceCreated={handleRefreshAll}
            />

            {/* Owner Settlement Modal */}
            <OwnerSettlementModal
                open={ownerSettlementOpen}
                onClose={() => {
                    setOwnerSettlementOpen(false);
                    setSettlePrefill({});
                }}
                ownerAgreementId={settlePrefill.agreementId}
                defaultStartDate={settlePrefill.startDate}
                defaultEndDate={settlePrefill.endDate}
                defaultWhtRate={settlePrefill.whtRate}
                onBillGenerated={() => {
                    handleRefreshAll();
                }}
            />

            {/* Quotation Preview Modal */}
            <RentalQuotationPreviewModal
                open={quotationPreviewOpen}
                onClose={() => setQuotationPreviewOpen(false)}
                onProceedToCreateInvoice={(agreementId) => {
                    setInvoiceCreatePrefill({ agreementId });
                    setInvoiceCreateMode('cycle');
                    setInvoiceCreateOpen(true);
                }}
            />

            {/* Owner Bill Preview Modal */}
            <RentalOwnerBillPreviewModal
                open={ownerBillPreviewOpen}
                onClose={() => setOwnerBillPreviewOpen(false)}
                onProceedToGenerateBill={(agreementId, startDate, endDate, whtRate) => {
                    setSettlePrefill({ agreementId, startDate, endDate, whtRate });
                    setOwnerBillPreviewOpen(false);
                    setOwnerSettlementOpen(true);
                }}
            />
        </div>
    );
}
