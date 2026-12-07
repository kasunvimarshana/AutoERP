/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { expect, it } from 'vitest';
import { linePayload, paymentLineDraft } from './paymentLineInput';
import type { PaymentLine, PaymentMethod } from './paymentApi';

it('preserves the outgoing cheque evidence when editing a draft owner payment', () => {
    const method: PaymentMethod = {
        id: 5, code: 'CHEQUE', name: 'Cheque', method_type: 'cheque',
        direction_allowed: 'outbound', is_active: true, requires_reference: true,
        requires_instrument_details: true, row_version: 1,
    };
    const line: PaymentLine = {
        id: 7, row_version: 1, line_number: 1, amount: '128.001234', cleared_amount: '0.000000', status: 'pending',
        payment_method: method, reference_number: 'REF-7', instrument_number: 'CHQ-475',
        instrument_date: '2026-11-08', payee_name: 'Vehicle Owner', external_bank_name: 'Bank',
        external_bank_branch: 'Main branch', notes: 'Original tender note',
    };

    expect(linePayload(paymentLineDraft(line, 1), method, 'outbound')).toEqual(expect.objectContaining({
        payment_method_id: 5,
        amount: '128.001234',
        reference_number: 'REF-7',
        instrument_direction: 'issued',
        instrument_number: 'CHQ-475',
        instrument_date: '2026-11-08',
        payee_name: 'Vehicle Owner',
        external_bank_name: 'Bank',
        external_bank_branch: 'Main branch',
        notes: 'Original tender note',
    }));
});
