/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Route, Routes } from 'react-router-dom';
import { TestRouter } from '@/test/TestRouter';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import VehicleServicePaymentPreparePage from './VehicleServicePaymentPreparePage';

const apiMocks = vi.hoisted(() => ({
    createVehicleServicePayment: vi.fn(), checkVehicleServiceCredit: vi.fn(), keepVehicleServiceInvoiceOnCredit: vi.fn(),
    getVehicleServiceJob: vi.fn(),
    getVehicleServicePaymentOptions: vi.fn(),
}));

const invoiceApiMocks = vi.hoisted(() => ({
    getInvoiceSignedPrintLink: vi.fn(),
}));

const navigationMocks = vi.hoisted(() => ({
    openSameOriginPreview: vi.fn((loadUrl: () => Promise<string>) => loadUrl()),
}));

vi.mock('../vehicleServiceApi', () => apiMocks);
vi.mock('@/modules/invoice/invoiceApi', () => invoiceApiMocks);
vi.mock('@/shared/utils/safeNavigation', () => navigationMocks);

describe('VehicleServicePaymentPreparePage', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        apiMocks.getVehicleServiceJob.mockResolvedValue(job());
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [{
                id: 3,
                code: 'CASH',
                name: 'Cash',
                method_type: 'cash',
                requires_reference: false,
                requires_instrument_details: false,
            }],
        });
        apiMocks.createVehicleServicePayment.mockResolvedValue({
            id: 99,
            payment_number: 'PAY-99',
            document_status: 'approved',
            posting_status: 'posted',
            allocation_status: 'fully_allocated',
        });
        invoiceApiMocks.getInvoiceSignedPrintLink.mockResolvedValue({
            print_url: '/signed/invoices/11/print',
            pdf_url: '/signed/invoices/11/pdf',
        });
    });

    it('submits the exact job version with the selected payment method', async () => {
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        expect(screen.getByLabelText('Payment date')).toHaveValue('2026-06-20');
        expect(screen.getByRole('combobox', { name: 'Invoice number' })).toHaveValue('11');
        await user.type(screen.getByLabelText('Cash received'), '100');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            expected_version: 7,
            invoice_id: 11,
            payment_date: '2026-06-20',
            lines: [expect.objectContaining({
                payment_method_id: 3,
                reference_number: undefined,
            })],
        })));
        expect(await screen.findByText('Payment created and allocated successfully')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Print bill' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Finalize payment' })).not.toBeInTheDocument();
    });

    it('preselects only a payable invoice from the link when the job has several invoices', async () => {
        const twoInvoiceJob = job();
        twoInvoiceJob.invoice_links.push({
            id: 2,
            invoice_id: 12,
            invoice_number: 'INV-12',
            invoice_total: '50.000000',
            balance_due: '50.000000',
            invoice_status: 'posted',
            status: 'active',
            can_receive_payment: true,
        });
        apiMocks.getVehicleServiceJob.mockResolvedValue(twoInvoiceJob);

        const user = userEvent.setup();
        renderPage('/vehicle-service/jobs/9/payment?invoice_id=12');

        expect(await screen.findByRole('combobox', { name: 'Invoice number' })).toHaveValue('12');
        await user.type(screen.getByLabelText('Cash received'), '50');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({ invoice_id: 12 })));
    });

    it('keeps normal invoice selection when no valid linked invoice was requested', async () => {
        const twoInvoiceJob = job();
        twoInvoiceJob.invoice_links.push({
            id: 2,
            invoice_id: 12,
            invoice_number: 'INV-12',
            invoice_total: '50.000000',
            balance_due: '50.000000',
            invoice_status: 'posted',
            status: 'active',
            can_receive_payment: true,
        });
        apiMocks.getVehicleServiceJob.mockResolvedValue(twoInvoiceJob);

        renderPage('/vehicle-service/jobs/9/payment?invoice_id=999');

        expect(await screen.findByRole('combobox', { name: 'Invoice number' })).toHaveValue('');
        expect(screen.getByRole('button', { name: 'Finalize payment' })).toBeDisabled();
    });

    it('uses transaction instrument details without exposing an internal Finance account', async () => {
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [{
                id: 4,
                code: 'BANK',
                name: 'Bank Transfer',
                method_type: 'bank_transfer',
                requires_reference: true,
                requires_instrument_details: true,
            }],
        });
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        expect(screen.queryByLabelText('Internal bank account')).not.toBeInTheDocument();
        const bankReference = screen.getAllByLabelText('Reference details').find((field) => !field.hasAttribute('disabled'));
        if (!bankReference) throw new Error('Bank reference field unavailable');
        await user.type(bankReference, 'TRX-100');
        await user.click(screen.getByText('Additional transaction details'));
        await user.type(screen.getByLabelText('External bank'), 'Customer Bank');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            expected_version: 7,
            lines: [expect.objectContaining({
                payment_method_id: 4,
                reference_number: 'TRX-100',
                instrument_number: 'TRX-100',
                external_bank_name: 'Customer Bank',
            })],
        })));
    });

    it('prints the settled invoice from the same page after payment completion', async () => {
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        await user.type(screen.getByLabelText('Cash received'), '100');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await screen.findByText('Payment created and allocated successfully');
        await user.click(screen.getByRole('button', { name: 'Print bill' }));

        await waitFor(() => expect(invoiceApiMocks.getInvoiceSignedPrintLink).toHaveBeenCalledWith(11));
        await expect(navigationMocks.openSameOriginPreview.mock.results[0]?.value).resolves.toBe('/signed/invoices/11/print');
    });

    it('shows the remaining balance and payment methods after a full payment posts', async () => {
        const paidJob = job('1550.000000');
        paidJob.invoice_links[0].balance_due = '0.000000';
        paidJob.invoice_links[0].can_receive_payment = false;
        apiMocks.getVehicleServiceJob.mockResolvedValueOnce(job('1550.000000')).mockResolvedValueOnce(paidJob);
        apiMocks.createVehicleServicePayment.mockResolvedValue({
            id: 99, payment_number: 'PAY-99', posting_status: 'posted', allocated_amount: '1550.000000',
        });
        const user = userEvent.setup();
        renderPage();

        await user.type(await screen.findByLabelText('Cash received'), '2000');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));
        await screen.findByText('Payment created and allocated successfully');

        expect(screen.getAllByText('Outstanding balance')).toHaveLength(2);
        screen.getAllByText('Outstanding balance').forEach((label) => {
            expect(label.parentElement).toHaveTextContent(/0\.00/);
        });
        expect(screen.getByText('Payment total').parentElement).toHaveTextContent(/1,550\.00/);
        expect(screen.getByText('Across 1 method')).toBeInTheDocument();
        expect(screen.getByText('Cash amount applied').parentElement).toHaveTextContent(/1,550\.00/);
        expect(screen.getByText('Change to return').parentElement).toHaveTextContent(/450\.00/);
        expect(screen.getByText('Fully settled')).toBeInTheDocument();
    });

    it('calculates cash change in the UI and submits only the amount applied to the invoice', async () => {
        apiMocks.getVehicleServiceJob.mockResolvedValue(job('1000'));
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        const receivedField = screen.getByLabelText('Cash received');
        await user.type(receivedField, '500');
        expect(screen.getByText('Cash amount applied').parentElement).toHaveTextContent(/500\.00/);
        expect(screen.getByText('Change to return').parentElement).toHaveTextContent(/0\.00/);

        await user.clear(receivedField);
        await user.type(receivedField, '5000');

        expect(screen.getAllByText(/1,000\.00/).length).toBeGreaterThan(0);
        expect(screen.getByText(/4,000\.00/)).toBeInTheDocument();
        expect(screen.queryByText(/5,000\.00/)).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));
        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            lines: [{ amount: '1000.000000', payment_method_id: 3, reference_number: undefined }],
        })));
        expect(JSON.stringify(apiMocks.createVehicleServicePayment.mock.calls[0])).not.toContain('5000');
    });

    it('applies cash to the full balance when every other method amount is zero', async () => {
        apiMocks.getVehicleServiceJob.mockResolvedValue(job('1900.000000'));
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [
                { id: 3, code: 'CASH', name: 'Cash', method_type: 'cash', requires_reference: false, requires_instrument_details: false },
                { id: 4, code: 'CARD', name: 'Card', method_type: 'card', requires_reference: false, requires_instrument_details: false },
                { id: 5, code: 'BANK', name: 'Bank transfer', method_type: 'bank_transfer', requires_reference: false, requires_instrument_details: false },
            ],
        });
        const user = userEvent.setup();
        renderPage();

        const cash = await screen.findByLabelText('Cash received');
        await user.type(cash, '2000');

        expect(screen.getByRole('combobox', { name: 'Invoice number' })).toHaveValue('11');
        expect(cash).toHaveValue('2000');
        expect(screen.getByLabelText('Card amount')).toHaveValue('0.00');
        expect(screen.getByLabelText('Bank transfer amount')).toHaveValue('0.00');
        expect(screen.getByText('Cash amount applied').parentElement).toHaveTextContent(/1,900\.00/);
        expect(screen.getByText('Change to return').parentElement).toHaveTextContent(/100\.00/);
        expect(screen.getByText('Payment total').parentElement).toHaveTextContent(/1,900\.00/);

        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));
        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            lines: [{ amount: '1900.000000', payment_method_id: 3, reference_number: undefined }],
        })));
    });

    it('shows card brands as radio choices and submits the selected brand', async () => {
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [{
                id: 8,
                code: 'CARD',
                name: 'Card',
                method_type: 'card',
                requires_reference: false,
                requires_instrument_details: false,
            }],
        });
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: 'VISA' }));
        await user.clear(screen.getByLabelText('Card amount'));
        await user.type(screen.getByLabelText('Card amount'), '75');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            lines: [expect.objectContaining({ amount: '75', payment_method_id: 8, card_brand: 'visa' })],
        })));
    });

    it('preserves cheque payment submission with instrument evidence', async () => {
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [{
                id: 14,
                code: 'CHEQUE',
                name: 'Cheque',
                method_type: 'cheque',
                requires_reference: true,
                requires_instrument_details: true,
            }],
        });
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        await waitFor(() => expect(screen.getByLabelText('Cheque amount')).toHaveValue('100.00'));
        expect(screen.getByLabelText('Cheque amount')).toBeInTheDocument();
        await user.click(screen.getByText('Additional transaction details'));
        await user.type(screen.getByLabelText('Cheque number'), 'CHQ-14');
        await user.type(screen.getByLabelText('External bank'), 'Issuing bank');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            lines: [expect.objectContaining({
                payment_method_id: 14,
                reference_number: 'CHQ-14',
                instrument_number: 'CHQ-14',
                external_bank_name: 'Issuing bank',
            })],
        })));
    });

    it('preserves wallet payment and its source transaction reference', async () => {
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: false,
            methods: [{
                id: 15,
                code: 'WALLET',
                name: 'Mobile wallet',
                method_type: 'mobile_wallet',
                requires_reference: true,
                requires_instrument_details: true,
            }],
        });
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('heading', { name: 'Record payment' })).toBeInTheDocument();
        await waitFor(() => expect(screen.getByLabelText('Wallet amount')).toHaveValue('100.00'));
        expect(screen.getByLabelText('Wallet amount')).toBeInTheDocument();
        await user.click(screen.getByText('Additional transaction details'));
        await user.type(screen.getByLabelText('Wallet reference'), 'WLT-15');
        await user.type(screen.getByLabelText('Provider'), 'Wallet provider');
        await user.click(screen.getByRole('button', { name: 'Finalize payment' }));

        await waitFor(() => expect(apiMocks.createVehicleServicePayment).toHaveBeenCalledWith(9, expect.objectContaining({
            lines: [expect.objectContaining({
                payment_method_id: 15,
                reference_number: 'WLT-15',
                instrument_number: 'WLT-15',
                external_bank_name: 'Wallet provider',
            })],
        })));
    });

    it('freezes payment choices while credit is confirmed and prints the outstanding invoice without a receipt', async () => {
        let finish!: () => void;
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({ job_version: 7, credit_allowed: true, methods: [] });
        apiMocks.checkVehicleServiceCredit.mockResolvedValue({ can_keep_on_credit: true });
        apiMocks.keepVehicleServiceInvoiceOnCredit.mockReturnValue(new Promise<void>(resolve => { finish = resolve; }));
        const user = userEvent.setup();
        renderPage();
        await user.click(await screen.findByRole('radio', { name: 'Credit payment' }));
        await user.click(screen.getByRole('button', { name: 'Keep invoice on credit' }));
        await waitFor(() => expect(apiMocks.keepVehicleServiceInvoiceOnCredit).toHaveBeenCalledWith(9, { invoice_id: 11, expected_version: 7 }));
        expect(screen.getByRole('combobox', { name: 'Invoice number' })).toBeDisabled();
        expect(screen.getByRole('radio', { name: 'Direct payment' })).toBeDisabled();
        await act(async () => finish());
        await user.click(await screen.findByRole('button', { name: 'Print bill' }));
        await waitFor(() => expect(invoiceApiMocks.getInvoiceSignedPrintLink).toHaveBeenCalledWith(11));
        expect(apiMocks.createVehicleServicePayment).not.toHaveBeenCalled();
        expect(screen.queryByText('Payment created and allocated successfully')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Keep invoice on credit' })).not.toBeInTheDocument();
    });

    it('offers Credit Payment only when the backend reports credit approval', async () => {
        apiMocks.getVehicleServicePaymentOptions.mockResolvedValue({
            job_version: 7,
            credit_allowed: true,
            methods: [],
        });
        const user = userEvent.setup();
        renderPage();

        expect(await screen.findByRole('radio', { name: 'Credit payment' })).toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: 'Credit payment' }));
        expect(screen.getByText(/will remain on this customer account/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Keep invoice on credit' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Finalize payment' })).not.toBeInTheDocument();
    });
});

function renderPage(path = '/vehicle-service/jobs/9/payment') {
    return render(
        <TestRouter initialEntries={[path]}>
            <Routes>
                <Route path="/vehicle-service/jobs/:id/payment" element={<VehicleServicePaymentPreparePage />} />
            </Routes>
        </TestRouter>,
    );
}

function job(invoiceBalance = '100.000000') {
    return {
        id: 9,
        row_version: 7,
        job_number: 'JOB-1',
        job_date: '2026-06-20',
        type: 'full_service',
        customer_id: 5,
        vehicle_id: 6,
        supervisor_commission_type: 'none',
        supervisor_commission_value: '0.000000',
        supervisor_commission_amount: '0.000000',
        status: 'invoiced',
        subtotal: invoiceBalance,
        discount_total: '0.000000',
        tax_total: '0.000000',
        charge_total: '0.000000',
        grand_total: invoiceBalance,
        invoice_links: [{
            id: 1,
            invoice_id: 11,
            invoice_number: 'INV-11',
            invoice_total: invoiceBalance,
            balance_due: invoiceBalance,
            invoice_status: 'posted',
            status: 'active',
            can_receive_payment: true,
        }],
        payment_links: [],
    };
}
