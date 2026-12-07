/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { endpoints } from '@/shared/api/endpoints';
import PayRunManagementPage from './PayRunManagementPage';

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));
vi.mock('@/modules/auth/AuthProvider', () => ({ useAuth: () => ({ roles: ['super admin'], permissionsLoaded: true, permissions: [] }) }));
vi.mock('./components/PayrollEmployeeSelect', () => ({
    PayrollEmployeeSelect: ({ onChange }: { onChange: (employee: EmployeeIdentity) => void }) =>
        <button type="button" onClick={() => onChange({ id: 15, employee_number: 'EMP-15', display_name: 'Sample employee' })}>Choose employee</button>,
}));

const period = { id: 1, name: 'December payroll', period_start: '2026-12-01', period_end: '2026-12-31' };
const olderPeriod = { id: 2, name: 'October payroll', period_start: '2025-10-01', period_end: '2025-10-31' };
const run = {
    id: 23, row_version: 7, pay_run_number: 'PR-DEC', pay_period_id: period.id, period,
    status: 'calculated', pay_run_type: 'standard', total_employees: 4, total_gross_pay: '20000.00', total_net_pay: '18000.00',
};

function loadRun(payRun = run) {
    api.get.mockImplementation(async (endpoint: string) => ({
        data: { data: endpoint === endpoints.payrollPeriods ? [period] : [payRun], last_page: 1 },
    }));
}

describe('Pay run actions', () => {
    beforeEach(() => {
        vi.resetAllMocks();
    });

    it('confirms approval and sends the displayed run version', async () => {
        loadRun();
        api.post.mockResolvedValue({ data: { data: run } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('dialog', { name: 'Approve pay run' });
        expect(within(dialog).getByText(/PR-DEC/)).toBeVisible();
        expect(api.post).not.toHaveBeenCalled();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/approve`, { expected_version: 7 }));
    });

    it('shows a payment conflict and makes the list refresh actionable', async () => {
        loadRun({ ...run, status: 'approved', row_version: 8 });
        api.post.mockRejectedValue(new Error('An adjustment on this pay run changed.'));
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Pay & GL Post' }));
        const dialog = screen.getByRole('dialog', { name: 'Post payroll payment' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Pay and post' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('An adjustment on this pay run changed.');
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/pay`, { expected_version: 8 });
        fireEvent.click(screen.getByRole('button', { name: 'Refresh list' }));
        await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    });

    it('searches historical periods and requests each page using the chosen period', async () => {
        api.get.mockImplementation(async (endpoint: string, { params }) => {
            if (endpoint === endpoints.payrollPeriods) return { data: { data: [olderPeriod], last_page: 1 } };
            const periodRun = { ...run, pay_run_number: `PR-OCT-${params.page}`, period: olderPeriod, pay_period_id: olderPeriod.id };
            const data = params.pay_period_id === olderPeriod.id ? [periodRun] : [run];
            const meta = { current_page: params.page, last_page: 2, from: params.page, to: params.page, total: 2 };
            return { data: { data, ...meta } };
        });
        render(<PayRunManagementPage />);
        expect(await screen.findByText('PR-DEC')).toBeVisible();

        const picker = screen.getByRole('combobox', { name: 'Pay period' });
        fireEvent.focus(picker);
        fireEvent.change(picker, { target: { value: 'October' } });
        await waitFor(() => expect(api.get).toHaveBeenCalledWith(endpoints.payrollPeriods,
            expect.objectContaining({ params: { search: 'October', page: 1, per_page: 20 } })));
        fireEvent.click(await screen.findByRole('option', { name: /October payroll/ }));
        expect(await screen.findByText('PR-OCT-1')).toBeVisible();
        expect(screen.queryByText('PR-DEC')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Go to page 2' }));
        expect(await screen.findByText('PR-OCT-2')).toBeVisible();
        expect(api.get).toHaveBeenCalledWith(endpoints.payrollPayRuns,
            expect.objectContaining({ params: { page: 2, pay_period_id: olderPeriod.id } }));
    });

    it('labels the new period form and restores focus after Escape', async () => {
        loadRun();
        render(<PayRunManagementPage />);
        await screen.findByText('PR-DEC');
        const open = screen.getByRole('button', { name: 'New pay period' });
        open.focus();
        fireEvent.click(open);
        const dialog = screen.getByRole('dialog', { name: 'New pay period' });
        expect(within(dialog).getByLabelText('Period name')).toBeRequired();
        expect(within(dialog).getByLabelText('Payout date')).toBeRequired();
        fireEvent.keyDown(dialog, { key: 'Escape' });
        await waitFor(() => expect(open).toHaveFocus());
        expect(dialog).not.toBeInTheDocument();
    });

    it('starts a linked draft from the reversed run version', async () => {
        loadRun({ ...run, status: 'reversed', pay_run_type: 'standard', row_version: 11 });
        api.post.mockResolvedValue({ data: { data: { ...run, id: 31, pay_run_number: 'PR-REPLACEMENT' } } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Start replacement' }));
        expect(await screen.findByText(/Replacement PR-REPLACEMENT is available/)).toBeVisible();
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/replacement`, { expected_version: 11 });
    });

    it('requires explicit adjustments and reviewed amounts for an off-cycle run', async () => {
        api.get.mockImplementation(async (endpoint: string) => {
            const data = endpoint === endpoints.payrollPeriods ? [period] : endpoint === endpoints.payrollAdjustments ? [
                { id: 27, row_version: 4, reason: 'Quarterly bonus', amount: '125.50', adjustment_type: 'bonus' },
            ] : [run];
            return { data: { data, last_page: 1 } };
        });
        api.post.mockResolvedValue({ data: { data: { ...run, id: 31, pay_run_number: 'PR-OFF-CYCLE' } } });
        render(<PayRunManagementPage />);
        fireEvent.click(screen.getByRole('button', { name: 'Start off-cycle run' }));
        const form = within(screen.getByRole('dialog', { name: 'Start off-cycle run' }));
        fireEvent.change(form.getByRole('combobox', { name: 'Run type' }), { target: { value: 'bonus' } });
        fireEvent.focus(form.getByRole('combobox', { name: 'Pay period' }));
        fireEvent.click(await form.findByRole('option', { name: /December payroll/ }));
        fireEvent.click(form.getByRole('button', { name: 'Choose employee' }));
        fireEvent.click(await form.findByRole('checkbox', { name: /Quarterly bonus/ }));
        expect(form.getByRole('button', { name: 'Create draft for approval' })).toBeDisabled();
        fireEvent.change(form.getByRole('spinbutton', { name: 'Withholding tax' }), { target: { value: '25' } });
        fireEvent.change(form.getByRole('spinbutton', { name: 'Employee contributions' }), { target: { value: '10' } });
        fireEvent.change(form.getByRole('spinbutton', { name: 'Employer contributions' }), { target: { value: '12' } });
        fireEvent.change(form.getByRole('textbox', { name: 'Assessment reference' }), { target: { value: 'Reviewed assessment record' } });
        fireEvent.click(form.getByRole('button', { name: 'Create draft for approval' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/off-cycle`, {
            pay_period_id: 1, pay_run_type: 'bonus', adjustments: [{ id: 27, expected_version: 4 }],
            withholding_tax: '25', employee_contribution: '10', employer_contribution: '12', assessment_reference: 'Reviewed assessment record',
        }));
    });
});
