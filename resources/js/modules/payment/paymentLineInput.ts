/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { PaymentLine, PaymentLinePayload, PaymentMethod } from './paymentApi';
import type { PaymentLineDraft } from './components/PaymentLineTable';
import { CARD_BRANDS } from './paymentCardBrands';
import { compareDecimalStrings, isPositiveDecimal } from '@/shared/utils/decimal';
const PAYMENT_DIRECTION_OUTBOUND = 'outbound';

export function paymentMethodKind(method?: { method_type?: string | null } | null): string {
    const type = method?.method_type ?? '';
    if (['bank_transfer', 'direct_debit'].includes(type)) return 'bank_transfer';
    if (['digital_wallet', 'mobile_wallet'].includes(type)) return 'wallet';
    return type || 'other';
}

export function paymentLineDraft(line: PaymentLine, key: number): PaymentLineDraft {
    const kind = paymentMethodKind(line.payment_method);
    const number = line.instrument_number ?? '';
    const date = line.instrument_date ?? '';
    const bank = line.external_bank_name ?? '';
    const bankFields = { bank_account: bank, bank_branch: line.external_bank_branch ?? '' };
    let metadata: Record<string, string>;
    switch (kind) {
        case 'cheque':
            metadata = { ...bankFields, cheque_number: number, cheque_date: date, payee_name: line.payee_name ?? '' };
            break;
        case 'bank_transfer':
            metadata = { ...bankFields, transfer_reference: number, transfer_date: date };
            break;
        case 'card':
            metadata = { terminal: bank, card_reference: number, card_brand: line.card_brand ?? '' };
            break;
        case 'wallet':
            metadata = { provider: bank, wallet_reference: number };
            break;
        default:
            metadata = {};
    }

    return {
        key,
        paymentMethodId: String(line.payment_method?.id ?? line.payment_method_id ?? ''),
        amount: line.amount,
        reference: line.reference_number ?? '',
        cashReceivedAmount: line.cash_received_amount ?? undefined,
        notes: line.notes ?? undefined,
        metadata,
    };
}

export function linePayload(line: PaymentLineDraft, method: PaymentMethod, direction: string): PaymentLinePayload {
    const kind = paymentMethodKind(method);
    const payload: PaymentLinePayload = {
        payment_method_id: method.id,
        amount: line.amount,
        cash_received_amount: kind === 'cash' ? line.cashReceivedAmount || undefined : undefined,
        card_brand: kind === 'card' && CARD_BRANDS.some((brand) => brand.value === line.metadata.card_brand)
            ? line.metadata.card_brand as PaymentLinePayload['card_brand'] : undefined,
        reference_number: line.reference.trim() || undefined,
        notes: line.notes,
        instrument_direction: direction === PAYMENT_DIRECTION_OUTBOUND ? 'issued' : 'received',
    };

    if (kind === 'cheque') {
        payload.instrument_number = line.metadata.cheque_number?.trim() || undefined;
        payload.instrument_date = line.metadata.cheque_date || undefined;
        payload.external_bank_name = line.metadata.bank_account?.trim() || undefined;
        payload.external_bank_branch = line.metadata.bank_branch?.trim() || undefined;
        payload.payee_name = line.metadata.payee_name?.trim() || undefined;
    }
    if (kind === 'bank_transfer') {
        payload.instrument_number = line.metadata.transfer_reference?.trim() || line.reference.trim() || undefined;
        payload.instrument_date = line.metadata.transfer_date || undefined;
        payload.external_bank_name = line.metadata.bank_account?.trim() || undefined;
        payload.external_bank_branch = line.metadata.bank_branch?.trim() || undefined;
    }
    if (kind === 'card') {
        payload.instrument_number = line.metadata.card_reference?.trim() || line.metadata.authorization_code?.trim() || line.reference.trim() || undefined;
        payload.external_bank_name = line.metadata.terminal?.trim() || undefined;
    }
    if (kind === 'wallet') {
        payload.instrument_number = line.metadata.wallet_reference?.trim() || undefined;
        payload.external_bank_name = line.metadata.provider?.trim() || undefined;
    }

    return payload;
}

export function lineIsValid(line: PaymentLineDraft, method: PaymentMethod | undefined, headerReference: string, direction: string): boolean {
    if (!method || !isPositiveDecimal(line.amount)) return false;

    const payload = linePayload(line, method, direction);
    if (payload.cash_received_amount && compareDecimalStrings(payload.cash_received_amount, line.amount) < 0) return false;
    const hasReference = Boolean(payload.reference_number || headerReference.trim());
    const hasInstrumentDetails = Boolean(
        payload.instrument_number
        || payload.instrument_date
        || payload.external_bank_name
        || payload.external_bank_branch,
    );

    return (!method.requires_reference || hasReference)
        && (!method.requires_instrument_details || hasInstrumentDetails);
}
