/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { requestLookup } from '@/shared/api/lookupRequest';
import { lookupApi } from '@/shared/api/lookupApi';
import { VehicleFinanceEditor } from './VehicleFinanceEditor';
import { createFinanceAgreement, FinanceStatus, previewFinanceSchedule, type VehicleFinanceAgreement } from './vehicleFinanceApi';

vi.mock('@/shared/api/lookupRequest', () => ({ requestLookup: vi.fn() }));
vi.mock('@/shared/api/lookupApi', () => ({
    lookupApi: {
        suppliers: vi.fn(),
    },
}));
vi.mock('./vehicleFinanceApi', async (importOriginal) => {
    const actual = await importOriginal<typeof import('./vehicleFinanceApi')>();
    return {
        ...actual,
        createFinanceAgreement: vi.fn(),
        previewFinanceSchedule: vi.fn(),
    };
});

const mockAgreement: VehicleFinanceAgreement = {
    id: 1,
    row_version: 1,
    agreement_number: 'FIN-2026-0001',
    supplier: { id: 15, name: 'Commercial Leasing & Finance' },
    vehicle: { id: 30, label: 'WP-NC-5678 (Toyota HiAce)', make: 'Toyota', model: 'HiAce' },
    currency: { id: 1, code: 'LKR' },
    status: FinanceStatus.Draft,
    agreement_date: '2026-11-01',
    starts_at: '2026-11-01T00:00:00Z',
    matures_at: '2027-11-01T00:00:00Z',
    principal_amount: '1200000.00',
    initial_deposit_amount: '200000.00',
    residual_value: '0.00',
    interest_method: 'flat',
    annual_interest_rate: '12.00',
    installment_frequency: 'monthly',
    installment_count: 12,
    payment_term_days: 30,
    remarks: 'Fleet expansion HP lease',
    created_at: '2026-11-01 10:00:00',
    installments: [],
};

beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(lookupApi.suppliers).mockResolvedValue({
        data: [{ id: 15, name: 'Commercial Leasing & Finance' }],
    });
    vi.mocked(requestLookup).mockImplementation((url: string) => Promise.resolve(
        url.includes('/lookup/active')
            ? { data: [{ id: 30, registration_number: 'WP-NC-5678', vehicle_number: 'CAR-5678' }] }
            : { data: [{ id: 1, name: 'Sri Lankan Rupee', code: 'LKR' }] },
    ));
});

describe('VehicleFinanceEditor', () => {
    it('calculates maturity on the selected installment calendar', () => {
        render(<VehicleFinanceEditor onSaved={vi.fn()} onCancel={vi.fn()} />);

        fireEvent.change(screen.getByLabelText('Finance Start Date'), { target: { value: '2026-01-31T00:00' } });
        fireEvent.change(screen.getByLabelText('Installment Count'), { target: { value: '1' } });
        expect(screen.getByLabelText('Maturity Date')).toHaveValue('2026-02-28T00:00');

        fireEvent.change(screen.getByLabelText('Installment Frequency'), { target: { value: 'weekly' } });
        expect(screen.getByLabelText('Maturity Date')).toHaveValue('2026-02-07T00:00');

        fireEvent.change(screen.getByLabelText('Maturity Date'), { target: { value: '2026-03-15T00:00' } });
        fireEvent.change(screen.getByLabelText('Installment Count'), { target: { value: '2' } });
        expect(screen.getByLabelText('Maturity Date')).toHaveValue('2026-03-15T00:00');
        fireEvent.click(screen.getByRole('button', { name: 'Use suggested maturity' }));
        expect(screen.getByLabelText('Maturity Date')).toHaveValue('2026-02-14T00:00');
    });

    it('creates a vehicle finance agreement with controlled lookups', async () => {
        const onSaved = vi.fn();
        const onCancel = vi.fn();
        vi.mocked(createFinanceAgreement).mockResolvedValue(mockAgreement);
        const total = { principal_due: '1000000.000000', interest_due: '120000.000000', fee_due: '0.000000', tax_due: '0.000000', total_due: '1120000.000000' };
        vi.mocked(previewFinanceSchedule).mockResolvedValue({
            source: 'automatic',
            period_days: 365,
            currency_precision: 2,
            currency_code: 'LKR',
            financed_principal: total.principal_due,
            installments: [{ installment_number: 1, due_date: '2027-01-01', ...total }],
            totals: total,
        });

        render(<VehicleFinanceEditor onSaved={onSaved} onCancel={onCancel} />);

        // Supplier selection via LookupSelect
        fireEvent.change(screen.getByRole('combobox', { name: 'Financing Company / Supplier' }), { target: { value: 'Commercial' } });
        fireEvent.click(await screen.findByRole('option', { name: 'Commercial Leasing & Finance' }));

        // Vehicle selection via LookupSelect
        fireEvent.change(screen.getByRole('combobox', { name: 'Financed Vehicle' }), { target: { value: '5678' } });
        fireEvent.click(await screen.findByRole('option', { name: /WP-NC-5678/i }));

        // Currency selection via LookupSelect
        fireEvent.change(screen.getByRole('combobox', { name: 'Currency' }), { target: { value: 'LKR' } });
        fireEvent.click(await screen.findByRole('option', { name: 'LKR - Sri Lankan Rupee' }));

        // Fill explicit amounts
        fireEvent.change(screen.getByLabelText(/Principal Financed Amount/i), { target: { value: '1000000.00' } });
        fireEvent.change(screen.getByLabelText(/Annual Flat Interest Rate/i), { target: { value: '12.00' } });

        fireEvent.click(screen.getByRole('button', { name: 'Preview Schedule' }));
        expect(await screen.findByRole('region', { name: 'Schedule preview' })).toBeInTheDocument();
        expect(createFinanceAgreement).not.toHaveBeenCalled();
        fireEvent.change(screen.getByLabelText(/Annual Flat Interest Rate/i), { target: { value: '13.00' } });
        expect(screen.queryByRole('region', { name: 'Schedule preview' })).not.toBeInTheDocument();
        expect(screen.getByText(/Terms changed/)).toBeInTheDocument();

        // Submit form
        const submitBtn = screen.getByRole('button', { name: 'Generate Schedule & Create Agreement' });
        expect(submitBtn).toBeEnabled();
        fireEvent.click(submitBtn);

        await waitFor(() => {
            expect(createFinanceAgreement).toHaveBeenCalledWith(expect.objectContaining({
                supplier_id: 15,
                vehicle_id: 30,
                currency_id: 1,
                principal_amount: '1000000.00',
                annual_interest_rate: '13.00',
            }));
            expect(onSaved).toHaveBeenCalled();
        });
    });
});
