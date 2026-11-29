/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { describe, expect, it, vi } from 'vitest';
import { previewCheque } from './chequePrintApi';

const apiClientMocks = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
}));

vi.mock('@/shared/api/apiClient', () => ({ apiClient: apiClientMocks }));

describe('chequePrintApi', () => {
    it('previewCheque preserves payment id and assigns line_id without id collision', async () => {
        apiClientMocks.get.mockResolvedValueOnce({
            data: {
                data: {
                    payment: {
                        id: 88,
                        payment_number: 'PAY-8888',
                        document_status: 'approved',
                        payment_type: 'supplier_payment',
                    },
                    line: {
                        id: 302,
                        payee_name: 'Ceylon Auto Supplies',
                        amount: '15000.000000',
                        formatted_amount: '**15,000.00**',
                        amount_in_words: 'Fifteen Thousand Only',
                    },
                    template: {
                        id: 1,
                        template_name: 'Standard CTS-2010',
                    },
                },
            },
        });

        const preview = await previewCheque(88, 302, 1);

        expect(preview.payment.id).toBe(88);
        expect(preview.payment.line_id).toBe(302);
        expect(preview.payment.payee_name).toBe('Ceylon Auto Supplies');
        expect(preview.payment.payment_number).toBe('PAY-8888');
    });
});
