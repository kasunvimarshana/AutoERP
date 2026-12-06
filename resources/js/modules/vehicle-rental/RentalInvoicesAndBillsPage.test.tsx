/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import React from 'react';
import { MemoryRouter } from 'react-router-dom';
import RentalInvoicesAndBillsPage from './RentalInvoicesAndBillsPage';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import { getAgreement, getPaymentReceiptPrintUrl, recordAgreementPayment } from './agreementApi';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type TermKey } from './agreements';
import { exportDocument } from '@/shared/utils/reportExport';
import * as rentalBillingApi from './rentalBillingApi';

const session = vi.hoisted(() => ({
    roles: [] as string[],
    permissions: [
        'vehicle-rental.customer-agreements.view',
        'vehicle-rental.owner-agreements.view',
        'vehicle-rental.customer-agreements.bill',
        'vehicle-rental.owner-agreements.bill',
    ] as string[],
    permissionsLoaded: true,
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => session,
}));

vi.mock('./rentalBillingApi', () => ({
    listRentalBillingDocuments: vi.fn(),
    getRentalBillingSummary: vi.fn(),
    getRentalBillingDetail: vi.fn(),
    updateRentalBillingDocument: vi.fn(),
    cancelRentalBillingDocument: vi.fn(),
}));

vi.mock('./agreementApi', () => ({
    searchCustomerAgreements: vi.fn(),
    searchOwnerAgreements: vi.fn(),
    getAgreement: vi.fn(),
    getPaymentReceiptPrintUrl: vi.fn(),
    recordAgreementPayment: vi.fn(),
    generateOwnerSettlementBill: vi.fn(),
}));

vi.mock('@/modules/payment/paymentApi', () => ({
    listUsablePaymentMethods: vi.fn().mockResolvedValue({
        data: [{ id: 1, name: 'Cash', method_type: 'cash' }],
    }),
}));

vi.mock('@/shared/utils/reportExport', async (importOriginal) => ({
    ...await importOriginal<typeof import('@/shared/utils/reportExport')>(),
    exportDocument: vi.fn(),
}));

const mockSummary: rentalBillingApi.RentalBillingSummary = {
    customer_ar: {
        total_invoiced: '120000.000000',
        total_collected: '80000.000000',
        total_outstanding: '40000.000000',
        overdue_count: 1,
        overdue_amount: '15000.000000',
    },
    owner_ap: {
        total_gross_billed: '90000.000000',
        total_wht_withheld: '9000.000000',
        total_net_paid: '50000.000000',
        total_outstanding: '31000.000000',
        overdue_count: 0,
        overdue_amount: '0.000000',
    },
};

const mockArDoc: rentalBillingApi.RentalBillingDocument = {
    id: 1,
    invoice_number: 'INV-2026-0001',
    invoice_type: 'sales',
    direction: 'outbound',
    status: 'posted',
    balance_status: 'partially_paid',
    invoice_date: '2026-09-01',
    due_date: '2026-09-30',
    currency: { id: 1, code: 'LKR', symbol: 'Rs' },
    subtotal: '50000.000000',
    tax_total: '0.000000',
    discount_total: '0.000000',
    grand_total: '50000.000000',
    paid_total: '20000.000000',
    credit_total: '0.000000',
    balance_due: '30000.000000',
    wht_amount: '0.000000',
    gross_amount: '50000.000000',
    party: { id: 10, type: 'customer', name: 'Acme Logistics', code: 'CUST-001', phone: '0771234567' },
    agreement: { id: 100, reference: 'AGR-CUST-100', kind: 'customer', status: 'active', starts_on: '2026-09-01', ends_on: '2026-12-31' },
    vehicle: { id: 5, registration_number: 'WP-CAS-1234', make_model: 'Toyota Prius' },
    driver_name: 'Sunil Perera',
    row_version: 1,
    created_at: '2026-09-01T10:00:00Z',
};

const mockApDoc: rentalBillingApi.RentalBillingDocument = {
    id: 2,
    invoice_number: 'BILL-2026-0002',
    invoice_type: 'purchase',
    direction: 'inbound',
    status: 'posted',
    balance_status: 'unpaid',
    invoice_date: '2026-09-01',
    due_date: '2026-09-20',
    currency: { id: 1, code: 'LKR', symbol: 'Rs' },
    subtotal: '60000.000000',
    tax_total: '0.000000',
    discount_total: '0.000000',
    grand_total: '54000.000000',
    paid_total: '0.000000',
    credit_total: '0.000000',
    balance_due: '54000.000000',
    wht_amount: '6000.000000',
    gross_amount: '60000.000000',
    party: { id: 20, type: 'supplier', name: 'Kamal Silva (Owner)', code: 'OWN-002', phone: '0719876543' },
    agreement: { id: 200, reference: 'AGR-OWN-200', kind: 'owner', status: 'active', starts_on: '2026-09-01', ends_on: '2026-12-31' },
    vehicle: { id: 6, registration_number: 'WP-CAB-5678', make_model: 'Nissan Caravan' },
    driver_name: null,
    row_version: 1,
    created_at: '2026-09-01T11:00:00Z',
};

const mockDetail: rentalBillingApi.RentalBillingDetail = {
    ...mockArDoc,
    document_title: 'Invoice',
    lines: [
        {
            id: 1,
            line_number: 1,
            description: 'Monthly Rental Base Charge',
            quantity: '1.000000',
            unit_price: '50000.000000',
            discount_amount: '0.000000',
            subtotal: '50000.000000',
            tax_total: '0.000000',
            grand_total: '50000.000000',
            line_type: 'service',
        },
    ],
    adjustments: [],
    payments: [
        {
            id: 1,
            payment_id: 88,
            payment_number: 'REC-0088',
            payment_date: '2026-09-10',
            allocation_date: '2026-09-11',
            method_name: 'Bank Transfer',
            reference: 'REF-77221',
            allocated_amount: '20000.000000',
            realized_at: '2026-09-10T12:00:00Z',
            status: 'active',
            status_label: 'Applied',
            applied: true,
            payment_posted: true,
            receipt_url: '/api/v1/payments/88/receipt',
        },
    ],
    telematics: {
        has_charts: true,
        trips_count: 2,
        commercial_km: '1500.000000',
        normal_ot_hours: '2.50',
        double_ot_hours: '1.00',
        triple_ot_hours: '0.00',
        night_outs: 1,
        vehicles: ['WP-CAB-1234'],
        drivers: ['Sunil Perera'],
    },
    financial_breakdown: {
        base_rent_amount: '50000.000000',
        excess_km_amount: '0.000000',
        overtime_amount: '0.000000',
        night_out_amount: '0.000000',
        tolls_amount: '0.000000',
        additions_amount: '0.000000',
        deductions_amount: '0.000000',
        net_subtotal: '50000.000000',
        tax_amount: '0.000000',
        wht_withheld: '0.000000',
        maintenance_deductions: '0.000000',
        grand_total: '50000.000000',
        paid_total: '20000.000000',
        balance_due: '30000.000000',
    },
    statement_url: '/api/v1/vehicle-rental/billing/documents/1/statement',
    print_url: '/api/v1/invoices/1/print',
    pdf_url: '/api/v1/invoices/1/pdf',
    notes: 'Initial test note',
    cancellation_reason: null,
    can_cancel: false,
    can_edit: false,
    can_record_payment: true,
    can_print: true,
};

const renderPage = () => render(
    <MemoryRouter>
        <RentalInvoicesAndBillsPage />
    </MemoryRouter>
);

describe('RentalInvoicesAndBillsPage', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(rentalBillingApi.getRentalBillingSummary).mockResolvedValue(mockSummary);
        vi.mocked(rentalBillingApi.listRentalBillingDocuments).mockResolvedValue({
            data: [mockArDoc],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });
        vi.mocked(rentalBillingApi.getRentalBillingDetail).mockResolvedValue(mockDetail);
    });

    it('renders the initial page with AR metrics and customer invoices table', async () => {
        renderPage();

        expect(screen.getByText('Invoices & Vehicle Owner Bills')).toBeInTheDocument();
        expect(screen.getByText('Customer Invoices (AR)')).toBeInTheDocument();
        expect(screen.getByText('Vehicle Owner Bills (AP)')).toBeInTheDocument();

        await waitFor(() => {
            expect(screen.getByText('INV-2026-0001')).toBeInTheDocument();
            expect(screen.getByText('Acme Logistics')).toBeInTheDocument();
            expect(screen.getByText('WP-CAS-1234')).toBeInTheDocument();
        });

        // AR metrics visible
        expect(screen.getByText('Total Invoiced (AR)')).toBeInTheDocument();
        expect(screen.getByText('Total Collected')).toBeInTheDocument();
        expect(screen.getByText('Outstanding Receivables')).toBeInTheDocument();
        expect(screen.getByText('Overdue Receivables')).toBeInTheDocument();
    });

    it('switches between Customer Invoices tab and Vehicle Owner Bills tab', async () => {
        vi.mocked(rentalBillingApi.listRentalBillingDocuments).mockResolvedValueOnce({
            data: [mockArDoc],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        }).mockResolvedValueOnce({
            data: [{ ...mockApDoc, currency: { id: 2, code: 'JPY', symbol: '¥', decimal_places: 0 } }],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });

        renderPage();

        await waitFor(() => {
            expect(screen.getByText('INV-2026-0001')).toBeInTheDocument();
        });

        // Switch to AP tab
        const apTab = screen.getByRole('tab', { name: /Vehicle Owner Bills \(AP\)/i });
        fireEvent.click(apTab);

        await waitFor(() => {
            expect(rentalBillingApi.listRentalBillingDocuments).toHaveBeenCalledWith(
                expect.objectContaining({ direction: 'inbound' }),
                expect.any(AbortSignal)
            );
            expect(screen.getByText('BILL-2026-0002')).toBeInTheDocument();
            expect(screen.getByText('Kamal Silva (Owner)')).toBeInTheDocument();
            expect(screen.getByText('Owner Charges at Stated Rates')).toBeInTheDocument();
            expect(screen.getByText('Withholding Tax')).toBeInTheDocument();
            expect(screen.getByText(/^(JP)?¥60,000$/u)).toBeInTheDocument();
        });
    });

    it('filters documents when search or status changes', async () => {
        renderPage();

        const searchInput = screen.getByLabelText('Search');
        fireEvent.change(searchInput, { target: { value: 'Acme' } });

        await waitFor(() => {
            expect(rentalBillingApi.listRentalBillingDocuments).toHaveBeenCalledWith(
                expect.objectContaining({ search: 'Acme' }),
                expect.any(AbortSignal)
            );
        });

        const statusSelect = screen.getByLabelText('Document Status');
        fireEvent.change(statusSelect, { target: { value: 'posted' } });

        await waitFor(() => {
            expect(rentalBillingApi.listRentalBillingDocuments).toHaveBeenCalledWith(
                expect.objectContaining({ status: 'posted' }),
                expect.any(AbortSignal)
            );
        });
    });

    it('opens document detail modal when View is clicked', async () => {
        renderPage();

        await waitFor(() => {
            expect(screen.getByText('INV-2026-0001')).toBeInTheDocument();
        });

        const viewButton = screen.getByRole('button', { name: 'View' });
        fireEvent.click(viewButton);

        await waitFor(() => {
            expect(rentalBillingApi.getRentalBillingDetail).toHaveBeenCalledWith(1);
            expect(screen.getByText('Monthly Rental Base Charge')).toBeInTheDocument();
            expect(screen.getByText('Customer receipt allocations')).toBeInTheDocument();
            expect(screen.getByText('REC-0088')).toBeInTheDocument();
        });
        expect(screen.getByRole('columnheader', { name: 'Payment date' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Allocation date' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Print receipt' })).toBeInTheDocument();
    });

    it('labels unposted allocation documents as payment records', async () => {
        vi.mocked(rentalBillingApi.getRentalBillingDetail).mockResolvedValueOnce({
            ...mockDetail,
            balance_status: 'overdue',
            balance_status_label: 'Overdue · partially settled',
            can_view_payment_receipt: true,
            payments: [{ ...mockDetail.payments[0], status: 'pending', status_label: 'Awaiting posting', applied: false, payment_posted: false }],
        });
        renderPage();
        fireEvent.click(await screen.findByRole('button', { name: 'View' }));

        expect(await screen.findByText('Overdue · partially settled')).toBeInTheDocument();
        expect(screen.getByRole('cell', { name: 'Awaiting posting' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Print payment record' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Print receipt' })).toBeNull();
    });

    it.each([
        [AgreementKind.Customer, mockArDoc, 'Record Customer Receipt', 'Print receipt'],
        [AgreementKind.Owner, { ...mockApDoc, balance_due: '54000.001234' }, 'Record Owner Disbursement', 'Print voucher'],
    ] as const)('posts a %s payment from billing detail and keeps print available after refresh', async (kind, document, submitLabel, printLabel) => {
        const linked = document.agreement!;
        const refreshed = vi.fn();
        const billingDetail = {
            ...mockDetail, ...document, can_view_payment_receipt: true, exchange_rate: '1.250000',
        };
        vi.mocked(rentalBillingApi.getRentalBillingDetail).mockResolvedValueOnce(billingDetail)
            .mockResolvedValueOnce({ ...billingDetail, status: 'paid', balance_due: '0.000000', can_record_payment: false });
        vi.mocked(getAgreement).mockResolvedValue({
            id: linked.id!,
            reference: linked.reference,
            row_version: 4,
            status: AgreementStatus.Active,
            basis: RentalBasis.Monthly,
            driver_mode: DriverMode.SelfDrive,
            party: { id: document.party.id!, name: document.party.name },
            currency: { id: document.currency.id!, code: document.currency.code, name: document.currency.code },
            agreed_on: '2026-09-01',
            starts_on: '2026-09-01',
            executing_on: null,
            ends_on: null,
            notes: null,
            terms: Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>,
        });
        vi.mocked(recordAgreementPayment).mockResolvedValue({
            id: 99, payment_number: 'PMT-99', payment_date: '2026-12-05',
            payment_type: kind === AgreementKind.Customer ? 'customer_receipt' : 'supplier_payment',
            direction: kind === AgreementKind.Customer ? 'inbound' : 'outbound',
            document_status: 'approved', posting_status: 'posted', row_version: 5,
            total_amount: document.balance_due, allocated_amount: document.balance_due, unapplied_amount: '0.000000',
            methods: [], allocations: [],
        });
        vi.mocked(getPaymentReceiptPrintUrl).mockReturnValue('/api/v1/payments/99/receipt/export/print');
        render(<MemoryRouter><RentalBillingDocumentDetailModal open documentId={document.id} onClose={vi.fn()} onDocumentUpdated={refreshed} /></MemoryRouter>);

        const record = await screen.findByRole('button', { name: kind === AgreementKind.Customer ? 'Receive customer payment' : 'Disburse owner payment' });
        fireEvent.click(record);
        const form = await screen.findByRole('dialog', { name: kind === AgreementKind.Customer ? /Receive Customer Payment/ : /Disburse Owner Payment/ });
        const method = await within(form).findByRole('option', { name: 'Cash / cash' });
        fireEvent.change(method.closest('select')!, { target: { value: '1' } });
        expect(within(form).getByLabelText('Exchange Rate')).toHaveValue(1.25);
        const amount = within(form).getByLabelText('Amount');
        fireEvent.change(amount, { target: { value: '1' } });
        fireEvent.change(amount, { target: { value: document.balance_due } });
        expect(amount).toHaveValue(document.balance_due);
        fireEvent.click(within(form).getByRole('button', { name: submitLabel }));

        const print = await within(form).findByRole('button', { name: printLabel });
        expect(refreshed).toHaveBeenCalledOnce();
        expect(rentalBillingApi.getRentalBillingDetail).toHaveBeenCalledTimes(2);
        expect(recordAgreementPayment).toHaveBeenCalledWith(kind, linked.id, expect.objectContaining({
            expected_version: 4,
            allocations: [{ invoice_id: document.id, amount: document.balance_due }],
            exchange_rate: '1.250000',
            lines: [expect.objectContaining({ amount: document.balance_due })],
        }));
        fireEvent.click(print);
        expect(exportDocument).toHaveBeenCalledWith('/api/v1/payments/99/receipt/export/print', 'print');
        fireEvent.click(within(form).getByRole('button', { name: 'Done' }));
        expect(form).not.toBeInTheDocument();
    });

    it('opens billing cycle creation modal when + Billing Cycle Invoice is clicked', async () => {
        renderPage();

        const createCycleBtn = screen.getByRole('button', { name: '+ Billing Cycle Invoice' });
        fireEvent.click(createCycleBtn);

        await waitFor(() => {
            expect(screen.getByText('Generate Consolidated Billing Cycle Invoice')).toBeInTheDocument();
            expect(screen.getByText('Consolidated Billing Cycle')).toBeInTheDocument();
            expect(screen.getByText('Advance Base Rent')).toBeInTheDocument();
        });
    });

    it('opens owner settlement modal when + Owner Settlement Bill is clicked', async () => {
        renderPage();

        const createOwnerBillBtn = screen.getByRole('button', { name: '+ Owner Settlement Bill' });
        fireEvent.click(createOwnerBillBtn);

        await waitFor(() => {
            expect(screen.getByText('Generate Inbound AP Supplier Bill')).toBeInTheDocument();
            expect(screen.getByLabelText('Settlement Period Start')).toBeInTheDocument();
            expect(screen.getByLabelText('Settlement Period End')).toBeInTheDocument();
            expect(screen.getByLabelText('WHT Rate (%)')).toBeInTheDocument();
        });
    });

    it('hides billing creation buttons when user has only view permissions', async () => {
        session.permissions = [
            'vehicle-rental.customer-agreements.view',
            'vehicle-rental.owner-agreements.view',
        ];

        renderPage();

        await waitFor(() => {
            expect(screen.getByText('Invoices & Vehicle Owner Bills')).toBeInTheDocument();
        });

        expect(screen.queryByRole('button', { name: '+ Advance Base Rent' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: '+ Billing Cycle Invoice' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: '+ Owner Settlement Bill' })).not.toBeInTheDocument();

        // Restore full permissions for subsequent tests
        session.permissions = [
            'vehicle-rental.customer-agreements.view',
            'vehicle-rental.owner-agreements.view',
            'vehicle-rental.customer-agreements.bill',
            'vehicle-rental.owner-agreements.bill',
        ];
    });

    it('defaults to AP tab and hides AR tab when user only has owner view permission', async () => {
        session.permissions = [
            'vehicle-rental.owner-agreements.view',
            'vehicle-rental.owner-agreements.bill',
        ];

        vi.mocked(rentalBillingApi.listRentalBillingDocuments).mockResolvedValue({
            data: [mockApDoc],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });

        renderPage();

        await waitFor(() => {
            expect(rentalBillingApi.listRentalBillingDocuments).toHaveBeenCalledWith(
                expect.objectContaining({ direction: 'inbound' }),
                expect.any(AbortSignal)
            );
            expect(screen.getByText('BILL-2026-0002')).toBeInTheDocument();
        });

        expect(screen.queryByText('Customer Invoices (AR)')).not.toBeInTheDocument();
        expect(screen.getByText('Vehicle Owner Bills (AP)')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: '+ Billing Cycle Invoice' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: '+ Owner Settlement Bill' })).toBeInTheDocument();

        // Restore permissions
        session.permissions = [
            'vehicle-rental.customer-agreements.view',
            'vehicle-rental.owner-agreements.view',
            'vehicle-rental.customer-agreements.bill',
            'vehicle-rental.owner-agreements.bill',
        ];
    });
});
