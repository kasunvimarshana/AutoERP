/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vitest';
import { endpoints } from '@/shared/api/endpoints';
import EmployeePayslipPage from './EmployeePayslipPage';

const api = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));

it('searches and paginates on the server, then loads the selected statement by keyboard', async () => {
    const original = { id: 1, employee: { display_name: 'Sample employee' }, payslip_number: 'PS-NEW', net_pay: '1210.50', status: 'draft' };
    const historical = {
        id: 2, employee: { display_name: 'Historical employee', employee_number: 'EMP-HIST' },
        pay_run: { pay_run_number: 'PR-ARCHIVE' }, payslip_number: 'PS-ARCHIVE',
        period_start: '2024-10-01T00:00:00.000000Z', period_end: '2024-10-31T00:00:00.000000Z',
        net_pay: '12345.67', payment_method: 'bank_transfer', status: 'reversed',
        items: [{ id: 1, item_name: 'Basic salary', item_type: 'earning', amount: '12345.67' }],
    };
    api.get.mockImplementation(async (endpoint: string, { params }) => {
        if (endpoint.endsWith('/2')) return { data: { data: historical } };
        const data = params.page === 2 ? [historical] : [original];
        const last = params.search ? 2 : 1;
        return { data: { data, current_page: params.page, last_page: last, total: last, from: params.page, to: params.page } };
    });

    render(<EmployeePayslipPage />);
    expect(await screen.findByRole('button', { name: /PS-NEW/ })).toBeVisible();
    expect(screen.queryByRole('article')).not.toBeInTheDocument();
    fireEvent.change(screen.getByRole('textbox', { name: 'Search payslips' }), { target: { value: 'PR-ARCHIVE' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Go to page 2' }));
    const result = await screen.findByRole('button', { name: /PS-ARCHIVE/ });
    result.focus();
    await userEvent.setup().keyboard('{Enter}');

    const statement = await screen.findByRole('article', { name: 'Payslip' });
    await waitFor(() => expect(statement).toHaveFocus());
    expect(within(statement).getByText('reversed')).toBeVisible();
    expect(within(statement).getByText('Basic salary')).toBeVisible();
    expect(within(statement).getByText('PR-ARCHIVE')).toBeVisible();
    expect(api.get).toHaveBeenCalledWith(endpoints.payrollPayslips,
        expect.objectContaining({ params: { search: 'PR-ARCHIVE', page: 2 } }));
});
