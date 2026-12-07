/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, expect, it, vi } from 'vitest';
import { AgreementFinancialSummaryPanel } from './AgreementFinancialSummaryPanel';
import { allocateDeposit } from './depositApi';
import {
    getAgreementFinancialSummary,
    createAgreementFinancialAdjustment,
    refundAgreementPayment,
    type AgreementFinancialSummary,
} from './agreementApi';
import {
    AgreementKind,
    AgreementStatus,
    DriverMode,
    RentalBasis,
    TERM_LABELS,
    type Agreement,
    type TermKey,
} from './agreements';

vi.mock('@/modules/payment/paymentApi', () => ({
    listUsableRefundPaymentMethods: vi.fn().mockResolvedValue({
        data: [{ id: 1, name: 'Bank Transfer', method_type: 'bank_transfer' }],
    }),
}));

vi.mock('./agreementApi', () => ({
    getAgreementFinancialSummary: vi.fn(),
    createAgreementFinancialAdjustment: vi.fn(),
    refundAgreementPayment: vi.fn().mockResolvedValue({ id: 999 }),
    listBillingCycles: vi.fn().mockResolvedValue({ data: [] }),
    listReassignments: vi.fn().mockResolvedValue({ data: [] }),
    getPaymentReceiptPrintUrl: vi.fn(id => `/receipt/${id}`),
}));

vi.mock('./depositApi', () => ({ allocateDeposit: vi.fn() }));

vi.mock('./RentalBillingDocumentDetailModal', () => ({
    RentalBillingDocumentDetailModal: ({ documentId, onDocumentUpdated }: { documentId: number; onDocumentUpdated: () => void }) => (
        <button onClick={onDocumentUpdated}>Refresh document {documentId}</button>
    ),
}));

const mockAgreement: Agreement = {
    id: 12,
    reference: 'AG-CUST-100',
    row_version: 3,
    status: AgreementStatus.Active,
    basis: RentalBasis.Monthly,
    driver_mode: DriverMode.SelfDrive,
    party: { id: 5, name: 'Acme Logistics' },
    currency: { id: 1, name: 'US Dollar', code: 'USD' },
    agreed_on: '2026-09-01',
    executing_on: null,
    starts_on: '2026-09-07',
    ends_on: null,
    notes: null,
    terms: Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>,
};

const mockSummaryData: AgreementFinancialSummary = {
    can_apply_credit: true,
    payment_capabilities: { record: true, allocate: true, post_deposit: true, refund: true, reverse: true, view: true },
    agreement: {
        id: 12,
        reference: 'AG-CUST-100',
        kind: 'customer',
        status: 'active',
        currency: { id: 1, code: 'USD' },
        party: { id: 5, name: 'Acme Logistics', code: 'CUST-05' },
    },
    summary: {
        total_base_charges: '50000.000000',
        total_usage_charges: '5000.000000',
        total_allocations: '1200.000000',
        total_invoiced: '56200.000000',
        total_credit_notes: '2000.000000',
        total_debit_notes: '1200.000000',
        total_paid: '40000.000000',
        total_credit_allocated: '1000.000000',
        total_remaining_balance: '15200.000000',
        total_overpayments: '0.000000',
        total_unallocated_credit: '1000.000000',
        total_unposted_charges: '0.000000',
        total_unposted_credits: '0.000000',
        total_unapplied_advance: '3000.000000',
        net_account_balance: '11200.000000',
    },
    payments: [
        {
            id: 201,
            row_version: 2,
            payment_number: 'PAY-201',
            payment_date: '2026-09-10',
            payment_type: 'customer_receipt',
            direction: 'inbound',
            document_status: 'approved',
            posting_status: 'posted',
            total_amount: '10000.000000',
            allocated_amount: '7000.000000',
            unapplied_amount: '3000.000000',
            methods: [
                { id: 1, method_name: 'Bank Transfer', method_type: 'bank_transfer', amount: '10000.000000', reference: 'TRX-101' },
            ],
            allocations: [],
        },
    ],
    base_charges: [],
    usage_charges: [],
    allocations: [
        {
            id: 101,
            row_version: 1,
            sequence: 1,
            allocation_type: 'customer_recovery',
            allocation_type_label: 'Customer Recovery',
            net_amount: '1200.000000',
            total_amount: '1200.000000',
            status: 'confirmed',
            expense: {
                id: 45,
                expense_number: 'EXP-45',
                expense_type: 'Toll',
                expense_date: '2026-09-15',
                currency_code: 'USD',
            },
            invoice: {
                id: 88,
                invoice_number: 'INV-0088',
                status: 'posted',
                balance_status: 'overdue',
            },
        },
    ],
    documents: [
        {
            id: 88,
            invoice_number: 'INV-0088',
            invoice_date: '2026-09-16',
            due_date: '2026-09-30',
            invoice_type: 'debit',
            document_kind: 'debit_note',
            document_title: 'Debit Note',
            status: 'posted',
            balance_status: 'overdue',
            can_settle: true,
            currency_id: 1,
            currency_code: 'USD',
            grand_total: '1200.000000',
            paid_total: '0.000000',
            credit_total: '0.000000',
            balance_due: '1200.000000',
            notes: 'Highway toll recovery',
        },
    ],
    deposit: {
        requirement: '5000.000000',
        net_receipts: '5000.000000',
        pending_receipts: '0.000000',
        remaining: '0.000000',
        receipts_count: 1,
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(getAgreementFinancialSummary).mockResolvedValue(mockSummaryData);
});

it('renders financial summary metrics and linked documents', async () => {
    render(
        <MemoryRouter>
            <AgreementFinancialSummaryPanel
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                canManageAdjustments={true}
            />
        </MemoryRouter>,
    );

    await waitFor(() => {
        expect(screen.getByText('Linked Financial Documents')).toBeInTheDocument();
    });

    expect(screen.getByText('Total invoiced')).toBeInTheDocument();
    expect(screen.getAllByText('INV-0088')).toHaveLength(2);
    expect(within(screen.getByRole('button', { name: 'INV-0088' }).closest('tr')!).getByText('Overdue')).toBeInTheDocument();
    expect(screen.getByText('EXP-45')).toBeInTheDocument();
    expect(screen.getByText('Customer Recovery')).toBeInTheDocument();
    expect(screen.getByText('+ Issue Credit / Debit Note')).toBeInTheDocument();
});

it('uses the stored document title and refreshes agreement balances after document details change', async () => {
    vi.mocked(getAgreementFinancialSummary).mockResolvedValue({
        ...mockSummaryData,
        documents: [{
            ...mockSummaryData.documents[0],
            invoice_type: 'rental',
            document_kind: 'owner_payable_voucher',
            document_title: 'Owner Payable Voucher',
            status: 'approved',
            balance_status: 'unposted',
            can_settle: false,
        }],
    });
    render(<MemoryRouter><AgreementFinancialSummaryPanel kind={AgreementKind.Owner} agreement={mockAgreement} canManageAdjustments /></MemoryRouter>);

    const number = await screen.findByRole('button', { name: 'INV-0088' });
    const row = within(number.closest('tr')!);
    expect(row.getByText('Owner Payable Voucher')).toBeInTheDocument();
    expect(row.queryByRole('button', { name: 'Pay Bill' })).not.toBeInTheDocument();
    expect(row.getByText('—')).toBeInTheDocument();
    fireEvent.click(number);
    fireEvent.click(screen.getByRole('button', { name: 'Refresh document 88' }));
    await waitFor(() => expect(getAgreementFinancialSummary).toHaveBeenCalledTimes(2));
});

it('offers only open same-currency documents for targeted credits and clears the target on a debit note', async () => {
    const original = mockSummaryData.documents[0];
    vi.mocked(getAgreementFinancialSummary).mockResolvedValue({
        ...mockSummaryData,
        documents: [
            original,
            { ...original, id: 89, invoice_number: 'FOREIGN', currency_id: 2, currency_code: 'EUR' },
            { ...original, id: 90, invoice_number: 'DRAFT', status: 'draft', balance_status: 'unposted', can_settle: false },
            { ...original, id: 91, invoice_number: 'PAID', status: 'paid', balance_status: 'paid', balance_due: '0.000000', can_settle: false },
            { ...original, id: 92, invoice_number: 'CREDIT', invoice_type: 'credit', status: 'partially_paid', balance_status: 'credit_partially_applied', can_settle: false },
            { ...original, id: 93, invoice_number: 'LEGACY', can_settle: false },
        ],
    });
    render(<MemoryRouter><AgreementFinancialSummaryPanel kind={AgreementKind.Customer} agreement={mockAgreement} canManageAdjustments /></MemoryRouter>);

    fireEvent.click(await screen.findByRole('button', { name: '+ Issue Credit / Debit Note' }));
    const creditRow = within(screen.getByRole('button', { name: 'CREDIT' }).closest('tr')!);
    expect(creditRow.getByText('Credit partially applied')).toBeInTheDocument();
    expect(creditRow.queryByRole('button', { name: 'Receive Payment' })).not.toBeInTheDocument();
    const target = screen.getByLabelText('Apply Credit to Document (Optional)');
    expect(within(target).getAllByRole('option')).toHaveLength(2);
    fireEvent.change(target, { target: { value: '88' } });
    expect(screen.getByLabelText('Invoice Date')).toHaveAttribute('min', original.invoice_date);
    fireEvent.change(screen.getByLabelText('Adjustment Type'), { target: { value: 'debit_note' } });
    expect(target).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Adjustment Type'), { target: { value: 'credit_note' } });
    expect(screen.getByLabelText('Apply Credit to Document (Optional)')).toHaveValue('');
});

it('recalculates the deposit cap for the selected receipt and invoice and rejects an excess', async () => {
    const original = mockSummaryData.documents[0];
    const summary = {
        ...mockSummaryData,
        documents: [original, { ...original, id: 89, invoice_number: 'INV-0089', balance_due: '1000.000000' }],
        deposit: {
            ...mockSummaryData.deposit!,
            payments: [{
                id: 201, row_version: 2, payment_number: 'DEP-201', posting_status: 'posted', document_status: 'approved',
                unapplied_amount: '500.123456', total_amount: '950.123456',
            }, {
                id: 202, row_version: 4, payment_number: 'DEP-202', posting_status: 'posted', document_status: 'approved',
                unapplied_amount: '2500.000000', total_amount: '2500.000000',
            }],
        },
    };
    vi.mocked(getAgreementFinancialSummary).mockResolvedValue(summary);
    render(<MemoryRouter><AgreementFinancialSummaryPanel kind={AgreementKind.Customer} agreement={mockAgreement} canManageAdjustments /></MemoryRouter>);

    fireEvent.click(await screen.findByRole('button', { name: 'Allocate Security Deposit' }));
    const amount = screen.getByLabelText(/Amount to Allocate/);
    expect(amount).toHaveValue(500.123456);
    fireEvent.change(screen.getByLabelText('Deposit Payment Receipt'), { target: { value: '202' } });
    expect(amount).toHaveValue(1200);
    fireEvent.change(screen.getByLabelText('Target Outstanding Invoice'), { target: { value: '89' } });
    expect(amount).toHaveValue(1000);
    fireEvent.change(amount, { target: { value: '1000.000001' } });
    const confirm = screen.getByRole('button', { name: 'Confirm Deposit Allocation' });
    expect(confirm).toBeDisabled();
    fireEvent.change(amount, { target: { value: '999.999999' } });
    fireEvent.click(confirm);
    await waitFor(() => expect(allocateDeposit).toHaveBeenCalledWith(12, {
        payment_id: 202, expected_version: 4, invoice_id: 89, amount: '999.999999',
    }));
});

it('reuses the adjustment request key after an interrupted submission and reloads on success', async () => {
    vi.mocked(createAgreementFinancialAdjustment)
        .mockRejectedValueOnce(new Error('Request interrupted'))
        .mockResolvedValue({ id: 99, invoice_number: 'CN-0099', status: 'draft' });

    render(
        <MemoryRouter>
            <AgreementFinancialSummaryPanel
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                canManageAdjustments={true}
            />
        </MemoryRouter>,
    );

    await waitFor(() => {
        expect(screen.getByText('+ Issue Credit / Debit Note')).toBeInTheDocument();
    });

    fireEvent.click(screen.getByText('+ Issue Credit / Debit Note'));

    expect(screen.getByText('Issue Financial Adjustment for AG-CUST-100')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText(/Amount/), { target: { value: '2500.00' } });
    fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: 'Breakdown downtime compensation' } });

    const submit = screen.getByRole('button', { name: /Confirm & Issue Credit Note/ });
    fireEvent.click(submit);
    await waitFor(() => expect(submit).toBeEnabled());
    fireEvent.click(submit);

    await waitFor(() => {
        expect(createAgreementFinancialAdjustment).toHaveBeenCalledWith(
            AgreementKind.Customer,
            12,
            expect.objectContaining({
                expected_version: 3,
                adjustment_type: 'credit_note',
                amount: '2500.00',
                reason: 'Breakdown downtime compensation',
                idempotency_key: expect.any(String),
            }),
        );
    });

    expect(await screen.findByText(/Created draft CN-0099/)).toBeInTheDocument();
    expect(createAgreementFinancialAdjustment).toHaveBeenCalledTimes(2);
    expect(vi.mocked(createAgreementFinancialAdjustment).mock.calls[1][2])
        .toEqual(vi.mocked(createAgreementFinancialAdjustment).mock.calls[0][2]);
});

it('hides adjustment controls when user lacks manage permissions', async () => {
    render(
        <MemoryRouter>
            <AgreementFinancialSummaryPanel
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                canManageAdjustments={false}
            />
        </MemoryRouter>,
    );

    await waitFor(() => {
        expect(screen.getByText('Linked Financial Documents')).toBeInTheDocument();
    });

    expect(screen.queryByText('+ Issue Credit / Debit Note')).not.toBeInTheDocument();
});

it('renders net account standing metric card and unapplied advance', async () => {
    render(
        <MemoryRouter>
            <AgreementFinancialSummaryPanel
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                canManageAdjustments={true}
            />
        </MemoryRouter>,
    );

    await waitFor(() => {
        expect(screen.getByText('Net Account Standing')).toBeInTheDocument();
    });

    expect(screen.getByText('PAY-201')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Refund' })).toBeInTheDocument();
});

it('opens refund modal for payment with unapplied credit and submits refund with expected version', async () => {
    render(
        <MemoryRouter>
            <AgreementFinancialSummaryPanel
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                canManageAdjustments={true}
            />
        </MemoryRouter>,
    );

    await waitFor(() => {
        expect(screen.getByRole('button', { name: 'Refund' })).toBeInTheDocument();
    });

    fireEvent.click(screen.getByRole('button', { name: 'Refund' }));

    expect(await screen.findByText(/Process Refund · PAY-201/)).toBeInTheDocument();

    // Verify refund amount is prefilled with available unapplied amount
    const amountInput = screen.getByLabelText(/Refund Amount/) as HTMLInputElement;
    expect(amountInput.value).toBe('3000.000000');

    // Change amount to 1500 and enter reason
    fireEvent.change(amountInput, { target: { value: '1500.00' } });
    fireEvent.change(screen.getByLabelText(/Reason for Refund/), { target: { value: 'Partial advance refund' } });
    const method = await screen.findByLabelText('Refund payment method');
    fireEvent.change(method, { target: { value: '1' } });
    fireEvent.change(screen.getByLabelText(/Reference \/ Check #/), { target: { value: 'REFUND-101' } });

    const date = screen.getByLabelText('Refund Date') as HTMLInputElement;
    const originalDate = date.value;
    const confirm = screen.getByRole('button', { name: 'Confirm Refund' });
    fireEvent.change(date, { target: { value: '2099-01-01' } });
    expect(confirm).toBeDisabled();
    fireEvent.change(date, { target: { value: originalDate } });
    expect(confirm).toBeEnabled();
    fireEvent.click(confirm);

    await waitFor(() => {
        expect(refundAgreementPayment).toHaveBeenCalledWith(
            AgreementKind.Customer,
            12,
            201,
            expect.objectContaining({
                amount: '1500.00',
                reason: 'Partial advance refund',
                expected_version: 2,
                reference_number: 'REFUND-101',
                exchange_rate: '1.000000',
            }),
        );
    });

    expect(await screen.findByText(/Refund for PAY-201 processed successfully/)).toBeInTheDocument();
});
