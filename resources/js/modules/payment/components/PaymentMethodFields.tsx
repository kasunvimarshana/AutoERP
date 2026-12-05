/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { CARD_BRANDS } from '../paymentCardBrands';

interface PaymentMethodFieldsProps {
    kind: string;
    metadata: Record<string, string>;
    disabled?: boolean;
    hideReferenceFields?: boolean;
    showCardBrand?: boolean;
    onChange: (field: string, value: string) => void;
}

export function PaymentMethodFields({ kind, metadata, disabled = false, hideReferenceFields = false, showCardBrand = false, onChange }: PaymentMethodFieldsProps) {
    if (!['cheque', 'bank_transfer', 'card', 'wallet'].includes(kind)) return null;

    return (
        <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {kind === 'cheque' && <>
                <Input label="Payee name" placeholder="Defaults to party name" value={metadata.payee_name ?? ''} disabled={disabled} onChange={(event) => onChange('payee_name', event.target.value)} />
                <Input label="Cheque number" value={metadata.cheque_number ?? ''} disabled={disabled} onChange={(event) => onChange('cheque_number', event.target.value)} />
                <Input label="Cheque date" type="date" value={metadata.cheque_date ?? ''} disabled={disabled} onChange={(event) => onChange('cheque_date', event.target.value)} />
                <Input label="External bank" value={metadata.bank_account ?? ''} disabled={disabled} onChange={(event) => onChange('bank_account', event.target.value)} />
                <Input label="External bank branch" value={metadata.bank_branch ?? ''} disabled={disabled} onChange={(event) => onChange('bank_branch', event.target.value)} />
            </>}
            {kind === 'bank_transfer' && <>
                {!hideReferenceFields && <Input label="Transfer reference" value={metadata.transfer_reference ?? ''} disabled={disabled} onChange={(event) => onChange('transfer_reference', event.target.value)} />}
                <Input label="Transfer date" type="date" value={metadata.transfer_date ?? ''} disabled={disabled} onChange={(event) => onChange('transfer_date', event.target.value)} />
                <Input label="External bank" value={metadata.bank_account ?? ''} disabled={disabled} onChange={(event) => onChange('bank_account', event.target.value)} />
                <Input label="External bank branch" value={metadata.bank_branch ?? ''} disabled={disabled} onChange={(event) => onChange('bank_branch', event.target.value)} />
            </>}
            {kind === 'card' && <>
                {showCardBrand && <Select label="Card brand" value={metadata.card_brand ?? ''} options={CARD_BRANDS.map(({ value, label }) => ({ value, label }))}
                    placeholder="Optional" disabled={disabled} onChange={(event) => onChange('card_brand', event.target.value)} />}
                <Input label="Terminal or acquirer" value={metadata.terminal ?? ''} disabled={disabled} onChange={(event) => onChange('terminal', event.target.value)} />
                <Input label="Authorization code" value={metadata.authorization_code ?? ''} disabled={disabled} onChange={(event) => onChange('authorization_code', event.target.value)} />
                {!hideReferenceFields && <Input label="Card reference" value={metadata.card_reference ?? ''} disabled={disabled} onChange={(event) => onChange('card_reference', event.target.value)} />}
            </>}
            {kind === 'wallet' && <>
                <Input label="Wallet reference" value={metadata.wallet_reference ?? ''} disabled={disabled} onChange={(event) => onChange('wallet_reference', event.target.value)} />
                <Input label="Provider" value={metadata.provider ?? ''} disabled={disabled} onChange={(event) => onChange('provider', event.target.value)} />
            </>}
        </div>
    );
}
