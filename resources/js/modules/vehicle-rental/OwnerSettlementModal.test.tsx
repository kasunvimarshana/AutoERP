/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import * as agreementApi from './agreementApi';
import { previewRentalOwnerBill, type RentalOwnerBillPreview } from './rentalBillingApi';

vi.mock('./agreementApi', () => ({
    generateOwnerSettlementBill: vi.fn(),
}));
vi.mock('./rentalBillingApi', () => ({ previewRentalOwnerBill: vi.fn() }));

function billReview(unappliedDeductions = '0.000000'): RentalOwnerBillPreview {
    return {
        bill_number: 'PROFORMA-AG-OWN',
        preview_token: 'a'.repeat(64),
        direction: 'inbound',
        document_date: '2026-09-30',
        supplier: null,
        agreement: { id: 4, reference: 'AG-OWN-004', version: 2 },
        period: { from: '2026-09-01', until: '2026-09-30' },
        wht_rate: '0.000000',
        lines: [{ line_number: 1, description: 'Owner lease rent', quantity: '1', unit_price: '5000', discount_amount: '0', line_total: '5000' }],
        review_lines: [{
            key: 'b'.repeat(64), label: 'Owner lease rent', formula: null,
            generated_amount: '5000', amount: '5000', reason: null, can_exclude: true, can_override: true, deduction: false,
        }],
        adjustments: [],
        financial_breakdown: {
            gross_payable: '5000', base_payable: '5000', usage_payable: '0', adjustment_additions: '0', wht_amount: '0',
            maintenance_deductions: '0', adjustment_deductions: '0', unapplied_deductions: unappliedDeductions, total_deductions: '0', net_payable: '5000',
        },
        notes: '',
    };
}

describe('OwnerSettlementModal', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(previewRentalOwnerBill).mockResolvedValue(billReview());
    });

    it('reviews itemized charges and uses the review token when creating a draft', async () => {
        const viGenerate = vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({
            id: 88,
            invoice_number: 'BILL-2026-0088',
        });

        const onClose = vi.fn();
        const onBillGenerated = vi.fn();

        render(
            <OwnerSettlementModal
                open={true}
                onClose={onClose}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
                defaultWhtRate="10"
                onBillGenerated={onBillGenerated}
            />,
        );

        expect(screen.getByText(/Generate Inbound AP Supplier Bill · AG-OWN-004/i)).toBeInTheDocument();
        expect(screen.getByDisplayValue('10')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        expect(await screen.findByText('Owner lease rent')).toBeInTheDocument();
        expect(viGenerate).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: /Create owner bill draft/i }));

        await waitFor(() => {
            expect(viGenerate).toHaveBeenCalledWith(
                expect.objectContaining({
                    owner_agreement_id: 4,
                    start_date: '2026-09-01',
                    end_date: '2026-09-30',
                    wht_rate: '10',
                    expected_version: 2,
                    preview_token: 'a'.repeat(64),
                }),
            );
            expect(onBillGenerated).toHaveBeenCalledWith({
                id: 88,
                invoice_number: 'BILL-2026-0088',
            });
            expect(screen.getByText(/Supplier Purchase Invoice Created/i)).toBeInTheDocument();
            expect(screen.getByText(/BILL-2026-0088/i)).toBeInTheDocument();
        });
    });

    it('requires a fresh review after a withholding rate edit', async () => {
        const viGenerate = vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({
            id: 89,
            invoice_number: 'BILL-2026-0089',
        });

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={5}
                ownerAgreementReference="AG-OWN-005"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        await screen.findByRole('button', { name: /Create owner bill draft/i });
        fireEvent.change(screen.getByLabelText(/WHT Rate/i), { target: { value: '5.25' } });
        expect(screen.getByText('Net payable from last review')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        await waitFor(() => {
            expect(viGenerate).toHaveBeenCalledWith(
                expect.objectContaining({
                    owner_agreement_id: 5,
                    wht_rate: '5.25',
                }),
            );
        });
    });

    it('prevents draft creation when a confirmed deduction would be partly applied', async () => {
        vi.mocked(previewRentalOwnerBill).mockResolvedValue(billReview('250.00'));
        render(<OwnerSettlementModal open onClose={vi.fn()} ownerAgreementId={4} />);
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        expect(await screen.findByRole('alert')).toHaveTextContent('Confirmed deductions exceed');
        expect(screen.getByRole('button', { name: /Create owner bill draft/i })).toBeDisabled();
        expect(agreementApi.generateOwnerSettlementBill).not.toHaveBeenCalled();
    });

    it('reviews a replacement charge and keeps its reason when the withholding rate changes', async () => {
        const original = billReview();
        const updated = {
            ...original,
            preview_token: 'c'.repeat(64),
            review_lines: [{ ...original.review_lines[0], amount: '4500.000000', reason: 'Agreed rent correction' }],
        };
        vi.mocked(previewRentalOwnerBill).mockResolvedValueOnce(original).mockResolvedValueOnce(updated);
        vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({ id: 90, invoice_number: 'BILL-2026-0090' });
        render(<OwnerSettlementModal open onClose={vi.fn()} ownerAgreementId={4} />);

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.change(await screen.findByLabelText('Amount for Owner lease rent'), { target: { value: '4500' } });
        fireEvent.change(screen.getByLabelText('Reason for changing Owner lease rent'), { target: { value: 'Agreed rent correction' } });
        fireEvent.change(screen.getByLabelText(/WHT Rate/i), { target: { value: '5' } });
        expect(screen.getByLabelText('Reason for changing Owner lease rent')).toHaveValue('Agreed rent correction');
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        expect(agreementApi.generateOwnerSettlementBill).toHaveBeenCalledWith(expect.objectContaining({
            preview_token: 'c'.repeat(64),
            wht_rate: '5',
            line_choices: [{ key: 'b'.repeat(64), amount: '4500', reason: 'Agreed rent correction' }],
        }));
    });
});
