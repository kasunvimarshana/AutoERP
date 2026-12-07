/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { endpoints } from '@/shared/api/endpoints';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import PayrollAdjustmentPage from './PayrollAdjustmentPage';

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), patch: vi.fn() }));
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));
vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ roles: [], permissionsLoaded: true, permissions: ['payroll.adjustments.manage'] }),
}));
vi.mock('./components/PayrollEmployeeSelect', () => ({
    PayrollEmployeeSelect: ({ onChange }: { onChange: (employee: EmployeeIdentity) => void }) =>
        <button type="button" onClick={() => onChange({ id: 11, employee_number: 'EMP-11', display_name: 'Sample person' })}>Choose employee</button>,
}));

it('creates a manual adjustment and cancels it using the displayed version', async () => {
    const existing = {
        id: 9, row_version: 1, status: 'pending', adjustment_type: 'reimbursement', amount: '125.50',
        employee: { id: 11, employee_number: 'EMP-11', display_name: 'Sample person' }, reason: 'Approved reimbursement',
    };
    api.get.mockResolvedValueOnce({ data: { data: [], last_page: 1 } });
    api.get.mockResolvedValue({ data: { data: [existing], last_page: 1 } });
    api.post.mockResolvedValue({ data: { data: existing } });
    api.patch.mockResolvedValue({ data: { data: { ...existing, status: 'cancelled' } } });
    render(<PayrollAdjustmentPage />);

    fireEvent.click(screen.getByRole('button', { name: 'New adjustment' }));
    const form = screen.getByRole('dialog', { name: 'New payroll adjustment' });
    fireEvent.click(within(form).getByRole('button', { name: 'Choose employee' }));
    fireEvent.change(within(form).getByRole('combobox', { name: 'Type' }), { target: { value: 'reimbursement' } });
    fireEvent.change(within(form).getByRole('spinbutton', { name: 'Amount' }), { target: { value: '125.50' } });
    fireEvent.change(within(form).getByRole('textbox', { name: 'Reason' }), { target: { value: 'Approved reimbursement' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Save adjustment' }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith(endpoints.payrollAdjustments, {
        employee_id: 11, adjustment_type: 'reimbursement', amount: '125.50', effective_pay_period_id: null, reason: 'Approved reimbursement',
    }));

    const result = await screen.findByRole('list', { name: 'Adjustments' });
    fireEvent.click(within(result).getByRole('button', { name: 'Cancel' }));
    const confirmation = screen.getByRole('dialog', { name: 'Cancel payroll adjustment' });
    fireEvent.click(within(confirmation).getByRole('button', { name: 'Cancel adjustment' }));
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith(`${endpoints.payrollAdjustments}/9/cancel`, { expected_version: 1 }));
});
