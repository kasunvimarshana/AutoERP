/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementPaymentModal } from './AgreementPaymentModal';
import { allocateAgreementPayment, getPartyOpenRentalDocuments, recordAgreementPayment, recordPartyRentalPayment, type AgreementPayment } from './agreementApi';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type Agreement, type TermKey } from './agreements';

vi.mock('@/modules/payment/paymentApi', () => ({
    listUsablePaymentMethods: vi.fn().mockResolvedValue({
        data: [{ id: 1, name: 'Cash', method_type: 'cash' }],
    }),
}));

vi.mock('./agreementApi', () => ({
    allocateAgreementPayment: vi.fn(),
    allocatePartyRentalPayment: vi.fn(),
    getPartyOpenRentalDocuments: vi.fn(),
    recordAgreementPayment: vi.fn(),
    recordPartyRentalPayment: vi.fn(),
    getPaymentReceiptPrintUrl: vi.fn(),
}));

const agreement: Agreement = {
    id: 12,
    reference: 'RENTAL-A',
    row_version: 3,
    status: AgreementStatus.Active,
    basis: RentalBasis.Monthly,
    driver_mode: DriverMode.SelfDrive,
    party: { id: 5, name: 'Customer A' },
    currency: { id: 1, name: 'US Dollar', code: 'USD' },
    agreed_on: '2026-01-01',
    executing_on: null,
    starts_on: '2026-01-01',
    ends_on: null,
    notes: null,
    terms: Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>,
};
const invoice = {
    id: 30,
    invoice_number: 'INV-30',
    invoice_date: '2026-01-01',
    invoice_type: 'sales',
    document_kind: 'invoice',
    status: 'posted',
    grand_total: '100.00',
    paid_total: '0.00',
    balance_due: '100.00',
    currency_id: 1,
    exchange_rate: '300.000000',
};

it('keeps tender and selected balances when loading other agreements and reuses the request key after a failed response', async () => {
    vi.mocked(getPartyOpenRentalDocuments).mockResolvedValue({
        party: { id: 5, name: 'Customer A', code: 'A', kind: 'customer' },
        agreements: [],
        summary: { total_open_balance: null, total_documents_count: 2, active_agreements_count: 2, party_unapplied_advance: null },
        documents: [
            { ...invoice, direction: 'outbound', currency_code: 'USD', total_amount: '100.00', remaining_amount: '100.00' },
            { ...invoice, id: 31, invoice_number: 'INV-OTHER-CURRENCY', direction: 'outbound', currency_id: 2, currency_code: 'EUR', total_amount: '100.00', remaining_amount: '100.00' },
        ],
    });
    const request = vi.mocked(recordPartyRentalPayment).mockRejectedValue(new Error('Connection interrupted'));
    render(<AgreementPaymentModal open kind={AgreementKind.Customer} agreement={agreement} openInvoices={[invoice]}
        initialInvoiceId={invoice.id} onClose={vi.fn()} onPaymentSuccess={vi.fn()} />);

    const method = await screen.findByRole('option', { name: 'Cash / cash' });
    fireEvent.change(method.closest('select')!, { target: { value: '1' } });
    fireEvent.click(screen.getByLabelText('Include other agreements'));

    const submit = screen.getByRole('button', { name: 'Record Customer Receipt' });
    await waitFor(() => {
        expect(screen.getByLabelText('Allocation for INV-30')).toHaveValue('100.00');
        expect(screen.getByLabelText('Exchange Rate')).toHaveValue(300);
        expect(screen.queryByText('INV-OTHER-CURRENCY')).not.toBeInTheDocument();
        expect(submit).toBeEnabled();
    });
    fireEvent.click(submit);
    expect(await screen.findByText('Connection interrupted')).toBeInTheDocument();
    fireEvent.click(submit);
    await waitFor(() => expect(request).toHaveBeenCalledTimes(2));
    const [first, second] = request.mock.calls.map(call => call[2]);
    expect(first.idempotency_key).toBeTruthy();
    expect(second.idempotency_key).toBe(first.idempotency_key);
    expect(second.allocations).toEqual([{ invoice_id: 30, amount: '100.00' }]);
    expect(second.exchange_rate).toBe('300.000000');

    fireEvent.click(screen.getByRole('button', { name: 'Clear' }));
    expect(submit).toBeDisabled();
    expect(screen.getByText('Enter an allocation for the document you opened.')).toBeInTheDocument();
});

it.each([AgreementKind.Customer, AgreementKind.Owner])('blocks a %s payment while the date or allocation is invalid', async kind => {
    const request = vi.mocked(recordAgreementPayment);
    request.mockClear();
    render(<AgreementPaymentModal open kind={kind} agreement={agreement} openInvoices={[invoice]}
        initialInvoiceId={invoice.id} onClose={vi.fn()} onPaymentSuccess={vi.fn()} />);

    const method = await screen.findByRole('option', { name: 'Cash / cash' });
    fireEvent.change(method.closest('select')!, { target: { value: '1' } });
    const submit = screen.getByRole('button', { name: kind === AgreementKind.Customer ? 'Record Customer Receipt' : 'Record Owner Disbursement' });
    await waitFor(() => expect(submit).toBeEnabled());
    const date = screen.getByLabelText('Payment Date');
    fireEvent.change(date, { target: { value: '2099-01-01' } });
    expect(submit).toBeDisabled();
    fireEvent.submit(submit.closest('form')!);
    expect(request).not.toHaveBeenCalled();
    fireEvent.change(date, { target: { value: businessDateInputValue() } });
    fireEvent.click(screen.getByRole('button', { name: 'Clear' }));
    expect(submit).toBeDisabled();
    expect(screen.getByText('Enter an allocation for the document you opened.')).toBeVisible();
});

it('validates the date before applying an existing advance without requiring a new tender', async () => {
    const initialPayment: AgreementPayment = {
        id: 9, payment_number: 'ADV-09', payment_date: '2026-01-02', payment_type: 'advance',
        direction: 'inbound', document_status: 'approved', posting_status: 'posted', row_version: 4,
        total_amount: '100.000000', allocated_amount: '0.000000', unapplied_amount: '100.000000',
        currency_id: 1, currency_code: 'USD', methods: [], allocations: [],
    };
    const request = vi.mocked(allocateAgreementPayment).mockResolvedValue(initialPayment);
    render(<AgreementPaymentModal open kind={AgreementKind.Customer} agreement={agreement} openInvoices={[invoice]}
        initialPayment={initialPayment} onClose={vi.fn()} onPaymentSuccess={vi.fn()} />);
    await waitFor(() => expect(screen.getByLabelText('Allocation Date')).toHaveValue(businessDateInputValue()));
    fireEvent.change(screen.getByLabelText('Allocation for INV-30'), { target: { value: '70.001234' } });
    const date = screen.getByLabelText('Allocation Date');
    const submit = screen.getByRole('button', { name: 'Confirm Allocation' });
    fireEvent.change(date, { target: { value: '2026-01-01' } });
    expect(submit).toBeDisabled();
    fireEvent.change(date, { target: { value: '2026-01-02' } });
    expect(submit).toBeEnabled();
    fireEvent.click(submit);
    await waitFor(() => expect(request).toHaveBeenCalledWith(AgreementKind.Customer, agreement.id, 9, {
        expected_version: 4,
        allocation_date: '2026-01-02',
        allocations: [{ invoice_id: 30, amount: '70.001234' }],
    }));
});
