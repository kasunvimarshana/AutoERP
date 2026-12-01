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
import { ApiError } from '@/shared/api/apiError';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { BaseRentBillingPanel } from './BaseRentBillingPanel';
import { billBaseRent, loadBaseCharges, reissueBaseRent, voidBaseCharge } from './baseRentBillingApi';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type Agreement, type TermKey } from './agreements';
vi.mock('./baseRentBillingApi', () => ({ billBaseRent: vi.fn(), loadBaseCharges: vi.fn(), reissueBaseRent: vi.fn(), voidBaseCharge: vi.fn() }));
const agreement: Agreement = {
    id: 7, reference: 'CUSTOMER-A', row_version: 2, status: AgreementStatus.Active, basis: RentalBasis.Monthly, driver_mode: DriverMode.SelfDrive,
    party: { id: 2, name: 'Customer A' }, currency: { id: 1, name: 'Rupee', code: 'LKR' }, agreed_on: '2026-01-01', executing_on: null,
    starts_on: '2026-01-31', ends_on: null, notes: null,
    terms: { ...Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>, base_rate: '3100.000000' },
};

const charge = { id: 12, row_version: 1, voided_at: null, void_reason: null, from: '2026-01-31', until: '2026-02-27', amount: '3100.000000', currency: 'LKR', invoices: [{ id: 20, number: 'INV-20', status: 'cancelled' }] };
const chargePage = (data: typeof charge[]) => ({ data, current_page: 1, last_page: 1, from: data.length ? 1 : null, to: data.length ? data.length : null, per_page: 15, total: data.length });
beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(loadBaseCharges).mockResolvedValue(chargePage([]));
    vi.mocked(billBaseRent).mockResolvedValue({ id: 21, invoice_number: 'INV-21', grand_total: '3100.000000' });
});
async function setup() {
    render(<MemoryRouter><BaseRentBillingPanel kind={AgreementKind.Customer} agreement={agreement} /></MemoryRouter>);
    fireEvent.click(screen.getByText('Bill base rent'));
    await waitFor(() => expect(screen.queryByText('Loading recorded base charges…')).not.toBeInTheDocument());
}
function documentFields() {
    fireEvent.change(screen.getByLabelText('Invoice date'), { target: { value: '2026-02-27' } });
    fireEvent.change(screen.getByLabelText('Exchange rate to base currency'), { target: { value: '1' } });
}
it('requires explicit policy acceptance and sends dates with verified document inputs', async () => {
    await setup();
    fireEvent.change(screen.getByLabelText('Charge through'), { target: { value: '2026-02-27' } });
    documentFields();
    expect(screen.getByRole('button', { name: 'Create customer invoice draft' })).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    expect(await screen.findByRole('link', { name: 'INV-21' })).toHaveAttribute('href', '/invoices/21');
    expect(billBaseRent).toHaveBeenCalledWith(AgreementKind.Customer, agreement, { from: '2026-01-31', until: '2026-02-27' }, { invoice_date: '2026-02-27', due_date: null, exchange_rate: '1' });
});
it('uses Owner Payable Voucher terminology for owner-side billing', async () => {
    render(<MemoryRouter><BaseRentBillingPanel kind={AgreementKind.Owner} agreement={agreement} /></MemoryRouter>);
    fireEvent.click(screen.getByText('Bill base rent'));
    await waitFor(() => expect(screen.queryByText('Loading recorded base charges…')).not.toBeInTheDocument());
    expect(screen.getByLabelText('Owner Payable Voucher date')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Create Owner Payable Voucher draft' })).toBeInTheDocument();
    expect(screen.getByText(/Create an Owner Payable Voucher draft from the recorded base rate/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Create customer invoice draft' })).not.toBeInTheDocument();
});
it('surfaces conflicting billing without a success message', async () => {
    vi.mocked(billBaseRent).mockRejectedValue(new ApiError('Period already charged.', 409));
    await setup(); documentFields();
    fireEvent.change(screen.getByLabelText('Charge through'), { target: { value: '2026-02-27' } });
    fireEvent.click(screen.getByRole('checkbox')); fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    expect(await screen.findByText('Period already charged.')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'INV-21' })).not.toBeInTheDocument();
});

it('shows the blocking invoice from outside the current charge history page', async () => {
    const currentPageCharge = { ...charge, id: 19, from: '2026-04-01', until: '2026-04-30', invoices: [{ id: 30, number: 'INV-30', status: 'draft' }] };
    const overlappingCharge = { ...charge, invoices: [{ ...charge.invoices[0], status: 'posted' }] };
    vi.mocked(loadBaseCharges).mockResolvedValue({ ...chargePage([currentPageCharge]), last_page: 2, total: 16 });
    vi.mocked(billBaseRent).mockRejectedValueOnce(new ApiError('The selected dates overlap recorded base rent.', 409, 'CONFLICT', 'conflict', {}, { overlapping_charges: [overlappingCharge] }));
    await setup();
    expect(screen.getByRole('link', { name: 'INV-30' })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Charge through'), { target: { value: '2026-02-27' } });
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    const matches = within(await screen.findByRole('region', { name: 'Overlapping base charges' }));
    expect(matches.getByRole('link', { name: 'INV-20' })).toHaveAttribute('href', '/invoices/20');
    expect(matches.getByText('Posted')).toBeInTheDocument();
    expect(matches.queryByRole('button', { name: 'Reissue charge' })).not.toBeInTheDocument();
    expect(matches.queryByRole('button', { name: 'Void charge' })).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Charge from'), { target: { value: '2026-02-28' } });
    expect(screen.queryByRole('region', { name: 'Overlapping base charges' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'INV-30' })).toBeInTheDocument();
});

it('can reissue the original charge directly from a released overlap', async () => {
    vi.mocked(billBaseRent).mockRejectedValueOnce(new ApiError('The selected dates overlap recorded base rent.', 409, 'CONFLICT', 'conflict', {}, { overlapping_charges: [charge] }));
    vi.mocked(reissueBaseRent).mockResolvedValue({ id: 22, invoice_number: 'INV-22', grand_total: '3100.000000' });
    await setup(); documentFields();
    fireEvent.change(screen.getByLabelText('Charge through'), { target: { value: '2026-02-27' } });
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    const matches = within(await screen.findByRole('region', { name: 'Overlapping base charges' }));
    expect(matches.getByRole('button', { name: 'Void charge' })).toBeEnabled();
    fireEvent.click(matches.getByRole('button', { name: 'Reissue charge' }));
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    expect(await screen.findByRole('link', { name: 'INV-22' })).toBeInTheDocument();
    expect(reissueBaseRent).toHaveBeenCalledWith(AgreementKind.Customer, agreement, charge, { invoice_date: '2026-02-27', due_date: null, exchange_rate: '1' });
    expect(billBaseRent).toHaveBeenCalledTimes(1);
});

it('reissues a released charge without sending replacement amounts or periods', async () => {
    vi.mocked(loadBaseCharges).mockResolvedValue(chargePage([charge]));
    vi.mocked(reissueBaseRent).mockResolvedValue({ id: 22, invoice_number: 'INV-22', grand_total: '3100.000000' });
    await setup();
    expect(screen.getByText(`${formatBusinessDate(charge.from)} – ${formatBusinessDate(charge.until)} ·`, { exact: false })).toBeInTheDocument();
    fireEvent.click(await screen.findByRole('button', { name: 'Reissue charge' })); documentFields();
    fireEvent.click(screen.getByRole('checkbox')); fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    await waitFor(() => expect(reissueBaseRent).toHaveBeenCalledWith(AgreementKind.Customer, agreement, charge, { invoice_date: '2026-02-27', due_date: null, exchange_rate: '1' }));
    expect(billBaseRent).not.toHaveBeenCalled();
});
it('voids with a reason and charge revision without requiring new invoice fields', async () => {
    vi.mocked(loadBaseCharges).mockResolvedValue(chargePage([charge]));
    vi.mocked(voidBaseCharge).mockResolvedValue({} as never);
    await setup(); fireEvent.click(await screen.findByRole('button', { name: 'Void charge' }));
    fireEvent.change(screen.getByLabelText('Void reason'), { target: { value: 'Correct period' } });
    fireEvent.click(screen.getByRole('checkbox'));
    const buttons = screen.getAllByRole('button', { name: 'Void charge' }); fireEvent.click(buttons[0]);
    await waitFor(() => expect(voidBaseCharge).toHaveBeenCalledWith(AgreementKind.Customer, agreement, charge, 'Correct period'));
    expect(billBaseRent).not.toHaveBeenCalled();
});
it('does not offer reissue or void for a live invoice', async () => {
    vi.mocked(loadBaseCharges).mockResolvedValue(chargePage([{ ...charge, invoices: [{ id: 20, number: 'INV-20', status: 'draft' }] }]));
    await setup(); await screen.findByRole('link', { name: 'INV-20' });
    expect(screen.queryByRole('button', { name: 'Reissue charge' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Void charge' })).not.toBeInTheDocument();
});

it('maps billing validation errors back to document fields', async () => {
    vi.mocked(billBaseRent).mockRejectedValue(new ApiError('Please correct the highlighted fields.', 422, null, null, {
        invoice_date: ['Choose a valid invoice date.'],
        exchange_rate: ['Enter a positive exchange rate.'],
    }));
    await setup();
    fireEvent.change(screen.getByLabelText('Charge through'), { target: { value: '2026-02-27' } });
    documentFields();
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: 'Create customer invoice draft' }));
    expect(await screen.findByText('Choose a valid invoice date.')).toBeInTheDocument();
    expect(screen.getByText('Enter a positive exchange rate.')).toBeInTheDocument();
});

it('does not present a false empty charge history when the list request fails', async () => {
    vi.mocked(loadBaseCharges).mockRejectedValue(new ApiError('Recorded charges could not be loaded.', 500));
    render(<MemoryRouter><BaseRentBillingPanel kind={AgreementKind.Customer} agreement={agreement} /></MemoryRouter>);
    fireEvent.click(screen.getByText('Bill base rent'));
    expect(await screen.findByText('Recorded charges could not be loaded.')).toBeInTheDocument();
    expect(screen.queryByText('No base-rent charges have been recorded.')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Create customer invoice draft' })).toBeDisabled();
});
