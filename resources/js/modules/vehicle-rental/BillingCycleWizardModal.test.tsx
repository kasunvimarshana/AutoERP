/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { BillingCycleWizardModal } from './BillingCycleWizardModal';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type Agreement, type TermKey } from './agreements';
import * as agreementApi from './agreementApi';

vi.mock('./agreementApi', () => ({
    createBillingCycle: vi.fn(),
    getBillingCycle: vi.fn(),
    getEligibleCycleCharts: vi.fn(),
    attachCycleCharts: vi.fn(),
    addCycleItem: vi.fn(),
    removeCycleItem: vi.fn(),
    previewCycleFinal: vi.fn(),
    finalizeBillingCycle: vi.fn(),
}));

const mockAgreement: Agreement = {
    id: 10,
    reference: 'AG-CUST-2026-001',
    row_version: 1,
    status: AgreementStatus.Active,
    basis: RentalBasis.Monthly,
    driver_mode: DriverMode.WithDriver,
    party: { id: 1, name: 'Apex Commercial' },
    currency: { id: 1, name: 'US Dollar', code: 'USD' },
    agreed_on: '2026-09-01',
    executing_on: null,
    starts_on: '2026-09-01',
    ends_on: '2026-09-30',
    notes: null,
    terms: Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>,
};

const mockExistingCycle: agreementApi.BillingCycle = {
    id: 25,
    cycle_number: 'BC-202609-0001',
    customer_agreement_id: 10,
    period_from: '2026-09-01',
    period_until: '2026-09-30',
    status: 'stage1_generated',
    billing_mode: 'monthly',
    finalization_mode: 'supplementary',
    base_rent_amount: '45000.000000',
    excess_km_amount: '0.000000',
    overtime_amount: '0.000000',
    night_out_amount: '0.000000',
    tolls_amount: '0.000000',
    additions_amount: '0.000000',
    deductions_amount: '0.000000',
    net_subtotal: '45000.000000',
    tax_amount: '0.000000',
    total_billed_amount: '45000.000000',
    total_paid_amount: '0.000000',
    row_version: 1,
    initial_invoice: {
        id: 77,
        invoice_number: 'INV-2026-0077',
        grand_total: '45000.000000',
        status: 'issued',
    },
    final_invoice: null,
    supplementary_invoice: null,
    charts: [],
    items: [],
};

describe('BillingCycleWizardModal', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('renders the initial cycle creation form and calls createBillingCycle on submit', async () => {
        const viCreate = vi.mocked(agreementApi.createBillingCycle).mockResolvedValue({
            ...mockExistingCycle,
        });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={null}
            />,
        );

        expect(screen.getByText(/New Billing Cycle for AG-CUST-2026-001/i)).toBeInTheDocument();
        expect(screen.getByText(/Issue Initial Base Rent Invoice \(Stage 1\) Immediately/i)).toBeInTheDocument();

        const submitBtn = screen.getByRole('button', { name: /Initialize Billing Cycle/i });
        fireEvent.click(submitBtn);

        await waitFor(() => {
            expect(viCreate).toHaveBeenCalledWith(
                AgreementKind.Customer,
                10,
                expect.objectContaining({
                    billing_mode: 'without_running_chart',
                    finalization_mode: 'supplementary_invoice',
                    issue_initial_invoice: true,
                }),
            );
        });
    });

    it('starts a complete customer invoice with finalized chart selection and no advance draft', async () => {
        const cycle = {
            ...mockExistingCycle,
            status: 'draft',
            billing_mode: 'with_running_chart',
            finalization_mode: 'consolidated_revision',
            initial_invoice: null,
        };
        const chart: agreementApi.EligibleRunningChart = {
            id: 31, reference: 'RC-031', starts_at: '2026-09-10T08:00:00Z', ends_at: '2026-09-10T12:00:00Z',
            commercial_km: '150', normal_ot_minutes: 20, double_ot_minutes: 0, night_outs: 0,
            driver_name: 'Rental driver', driver_reference: 'DRV-01', vehicle_number: 'RV-001', vehicle_label: 'RV-001',
            is_replacement: false, is_attached: false, is_already_finalized: false, billing_blocker: null,
        };
        vi.mocked(agreementApi.createBillingCycle).mockResolvedValue(cycle);
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValue([
            chart,
            { ...chart, id: 32, reference: 'RC-032', is_already_finalized: true, billing_blocker: 'Billed in another cycle' },
            { ...chart, id: 33, reference: 'RC-033', billing_blocker: 'Usage billed separately' },
        ]);

        render(
            <BillingCycleWizardModal open onClose={vi.fn()} kind={AgreementKind.Customer} agreement={mockAgreement} startWithCompleteInvoice />,
        );
        fireEvent.click(screen.getByRole('button', { name: /Initialize Billing Cycle/i }));

        expect(await screen.findByRole('button', { name: 'Save Chart Selection (1)' })).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-031' })).toBeChecked();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-032' })).toBeDisabled();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-033' })).toBeDisabled();
        expect(screen.getByText('Usage billed separately')).toBeVisible();
        expect(agreementApi.createBillingCycle).toHaveBeenCalledWith(AgreementKind.Customer, mockAgreement.id, expect.objectContaining({
            billing_mode: 'with_running_chart',
            finalization_mode: 'consolidated_revision',
            issue_initial_invoice: false,
        }));
        expect(agreementApi.getEligibleCycleCharts).toHaveBeenCalledWith(cycle.id);
        expect(agreementApi.attachCycleCharts).not.toHaveBeenCalled();
    });

    it('recalculates excluded charges before finalizing the reviewed cycle', async () => {
        const review = {
            cycle_id: 25,
            cycle_number: 'BC-202609-0001',
            status: 'stage1_generated',
            period_from: '2026-09-01',
            period_until: '2026-09-30',
            billing_mode: 'monthly',
            finalization_mode: 'supplementary',
            base_rent_amount: '45000.000000',
            excess_km_amount: '5000.000000',
            overtime_amount: '2000.000000',
            night_out_amount: '1000.000000',
            tolls_amount: '500.000000',
            additions_amount: '8500.000000',
            deductions_amount: '0.000000',
            net_subtotal: '53500.000000',
            tax_amount: '0.000000',
            total_billed_amount: '53500.000000',
            initial_invoice: {
                id: 77,
                invoice_number: 'INV-2026-0077',
                grand_total: '45000.000000',
                paid_total: '0.000000',
                balance_due: '45000.000000',
            },
            gross_delta_amount: '8500.000000',
            charts_count: 1,
            items_count: 0,
            preview_token: 'a'.repeat(64),
            review_lines: [{
                key: 'b'.repeat(64), label: 'Excess mileage', formula: '100 km × 50/km',
                generated_amount: '5000', amount: '5000', reason: null, can_exclude: true, can_override: true, deduction: false,
            }],
        };
        vi.mocked(agreementApi.previewCycleFinal).mockResolvedValueOnce(review).mockResolvedValueOnce({
            ...review,
            preview_token: 'c'.repeat(64),
            document_preview_token: 'd'.repeat(64),
            document_preview: {
                kind: 'sales', invoice_date: '2026-09-30', due_date: null, charges: '3500',
                line_allowances: '0', included_tax: '0', subtotal_before_tax: '3500', ordinary_tax: '350',
                withholding: '0', grand_total: '3850', lines: [],
            },
            net_subtotal: '48500.000000',
            review_lines: [{ ...review.review_lines[0], amount: null, reason: 'Allowance confirmed' }],
        });
        vi.mocked(agreementApi.finalizeBillingCycle).mockResolvedValue({ ...mockExistingCycle, status: 'finalized' });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={mockExistingCycle}
            />,
        );

        expect(screen.getByText(/Billing Cycle BC-202609-0001/i)).toBeInTheDocument();
        expect(screen.getByText(/INV-2026-0077/i)).toBeInTheDocument();

        // Switch to items tab
        const itemsTab = screen.getByRole('tab', { name: /Additions & Deductions/i });
        fireEvent.click(itemsTab);
        expect(screen.getByText(/Add Line Item Adjustment/i)).toBeInTheDocument();

        // Switch to finalize tab
        const finalizeTab = screen.getByRole('tab', { name: /Finalize/i });
        fireEvent.click(finalizeTab);

        await waitFor(() => {
            expect(screen.getByText(/Final Financial Breakdown Preview/i)).toBeInTheDocument();
            expect(screen.getByText(/Delta to Settle/i)).toBeInTheDocument();
        });
        fireEvent.click(screen.getByRole('checkbox', { name: 'Include Excess mileage' }));
        fireEvent.change(screen.getByLabelText('Reason for excluding Excess mileage'), { target: { value: 'Allowance confirmed' } });
        fireEvent.click(screen.getByRole('button', { name: 'Review selected items' }));
        const choices = [{ key: 'b'.repeat(64), amount: null, reason: 'Allowance confirmed' }];
        expect(agreementApi.previewCycleFinal).toHaveBeenLastCalledWith(25, choices, expect.objectContaining({
            finalization_mode: 'supplementary', invoice_date: expect.any(String),
        }));
        expect(agreementApi.finalizeBillingCycle).not.toHaveBeenCalled();
        expect(await screen.findByRole('region', { name: 'Customer Rental Invoice preview' })).toBeInTheDocument();
        fireEvent.click(await screen.findByRole('button', { name: /Finalize Cycle & Issue Document/ }));
        expect(agreementApi.finalizeBillingCycle).toHaveBeenCalledWith(25, expect.objectContaining({
            preview_token: 'c'.repeat(64), document_preview_token: 'd'.repeat(64), line_choices: choices,
        }), 1);
    });
});
