/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { listUsablePaymentMethods } from '@/modules/payment/paymentApi';
import { PaymentLineTable, type PaymentLineDraft } from '@/modules/payment/components/PaymentLineTable';
import { linePayload, lineIsValid } from '@/modules/payment/paymentLineInput';
import { useApi } from '@/shared/hooks/useApi';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { compareDecimalStrings, isPositiveDecimal, sumDecimals } from '@/shared/utils/decimal';
import { AgreementStatus, type Agreement } from './agreements';
import { getDepositSummary, receiveDeposit, type DepositReceiptInput } from './depositApi';
const DIRECTION = 'inbound';
const FIRST_LINE = 1;
const METHOD_PAGE_SIZE = 100;
const emptyLine = (key: number): PaymentLineDraft => ({ key, paymentMethodId: '', amount: '', reference: '', metadata: {} });
export function DepositPanel({ agreement, canCreate }: { agreement: Agreement; canCreate: boolean }) {
    const [error, setError] = useState<ApiError | null>(null);
    const [revision, setRevision] = useState(0);
    const [busy, setBusy] = useState(false);
    const [date, setDate] = useState(businessDateInputValue);
    const [rate, setRate] = useState('1.00');
    const [referenceNumber, setReferenceNumber] = useState('');
    const [notes, setNotes] = useState('');
    const [lines, setLines] = useState<PaymentLineDraft[]>([emptyLine(FIRST_LINE)]);
    const nextLine = useRef(FIRST_LINE + 1);
    const inFlight = useRef(false);
    const requests = useRef(new Map<string, string>());
    const methods = useApi(signal => listUsablePaymentMethods({ direction: DIRECTION, per_page: METHOD_PAGE_SIZE }, signal), [], canCreate);
    const summaryRequest = useApi(signal => getDepositSummary(agreement.id, signal), [agreement.id, revision]);
    const summary = summaryRequest.data;
    const rows = methods.data?.data ?? [];
    const total = sumDecimals(lines.map(line => line.amount || '0'));
    const valid = summary !== null && summary.remaining_to_receive !== null && isPositiveDecimal(total) && isPositiveDecimal(rate)
        && compareDecimalStrings(total, summary.remaining_to_receive) <= 0 && lines.length > 0
        && lines.every(line => lineIsValid(line, rows.find(method => String(method.id) === line.paymentMethodId), '', DIRECTION));
    async function receive() {
        if (!valid || inFlight.current) return;
        inFlight.current = true; setBusy(true); setError(null);
        try {
            const input: DepositReceiptInput = {
                expected_version: agreement.row_version,
                payment_date: date,
                exchange_rate: rate,
                reference_number: referenceNumber.trim() || undefined,
                notes: notes.trim() || undefined,
                lines: lines.map(line => linePayload(line, rows.find(method => String(method.id) === line.paymentMethodId)!, DIRECTION)),
            };
            const signature = JSON.stringify(input);
            const key = requests.current.get(signature) ?? crypto.randomUUID();
            requests.current.set(signature, key);
            await receiveDeposit(agreement.id, input, key);
            requests.current.delete(signature);
            setReferenceNumber('');
            setNotes('');
            setLines([emptyLine(nextLine.current++)]);
            setRevision(value => value + 1);
        } catch (failure) { setError(toApiError(failure)); }
        finally { inFlight.current = false; setBusy(false); }
    }
    return <section className="space-y-3 border-t pt-4" aria-label="Security deposit">
        <h3 className="font-semibold text-slate-900">Security deposit · {agreement.currency.code}</h3>
        <p className="text-sm text-slate-600">Receive the agreed deposit, then open its payment to approve, post, apply to an invoice or refund. Draft receipts reserve collection capacity; they are not posted cash.</p>
        <ErrorAlert error={error ?? summaryRequest.error ?? methods.error} inline />
        <Button variant="secondary" disabled={busy || summaryRequest.loading} onClick={() => { setError(null); summaryRequest.reload(); }}>Refresh deposits</Button>
        {summaryRequest.loading ? <LoadingState label="Loading deposit summary…" /> : summary && <>
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-4">
                <p className="text-sm text-slate-700">
                    Agreed {summary.requirement === null ? 'Not specified' : <MoneyDisplay value={summary.requirement} currency={agreement.currency.code} />}
                    {summary.posted_receipts != null && <> · Collected <MoneyDisplay value={summary.posted_receipts} currency={agreement.currency.code} /></>}
                    {summary.pending_receipts != null && <> · Unposted reservations <MoneyDisplay value={summary.pending_receipts} currency={agreement.currency.code} /></>}
                    {summary.unapplied_receipts != null && <> · Unapplied <MoneyDisplay value={summary.unapplied_receipts} currency={agreement.currency.code} /></>}
                    {' · Remaining collection capacity '}{summary.remaining_to_receive === null ? 'Not specified' : <MoneyDisplay value={summary.remaining_to_receive} currency={agreement.currency.code} />}
                </p>
            </div>
            {canCreate && agreement.status === AgreementStatus.Active && isPositiveDecimal(summary.remaining_to_receive ?? '0') && <fieldset disabled={busy} className="space-y-3">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Input label="Deposit receipt date" type="date" max={businessDateInputValue()} value={date} onChange={event => setDate(event.target.value)} required error={error?.fields.payment_date?.[0]} />
                    <Input label="Deposit exchange rate" inputMode="decimal" value={rate} onChange={event => setRate(event.target.value)} required error={error?.fields.exchange_rate?.[0]} />
                </div>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Input label="Reference / Cheque # (optional)" value={referenceNumber} onChange={event => setReferenceNumber(event.target.value)} error={error?.fields.reference_number?.[0]} />
                    <Input label="Receipt notes / reason (optional)" value={notes} onChange={event => setNotes(event.target.value)} error={error?.fields.notes?.[0]} hint="Required when posting backdated cash receipts" />
                </div>
                <PaymentLineTable lines={lines} methods={rows} methodsLoading={methods.loading} total={total}
                    onLineChange={(key, patch) => setLines(current => current.map(line => line.key === key ? { ...line, ...patch } : line))}
                    onMetadataChange={(key, field, value) => setLines(current => current.map(line => line.key === key ? { ...line, metadata: { ...line.metadata, [field]: value } } : line))}
                    onAddLine={() => setLines(current => [...current, emptyLine(nextLine.current++)])}
                    onRemoveLine={key => setLines(current => current.filter(line => line.key !== key))} />
                <Button onClick={receive} disabled={!valid} loading={busy}>Create deposit receipt</Button>
            </fieldset>}
            {summary.payments.length === 0 ? <p className="text-sm text-slate-500">No deposit receipts have been recorded.</p> : <ul className="space-y-2">{summary.payments.map(payment => <li key={payment.id} className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm text-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <Link to={`/payments/${payment.id}`} className="font-semibold text-blue-600 hover:text-blue-800 hover:underline">{payment.payment_number}</Link>
                    <StatusBadge status={payment.document_status} />
                    <StatusBadge status={payment.posting_status} />
                </div>
                <div className="mt-2 text-xs text-slate-600">
                    Received <MoneyDisplay value={payment.total_amount} currency={agreement.currency.code} /> · Applied <MoneyDisplay value={payment.allocated_amount} currency={agreement.currency.code} /> · Refunded <MoneyDisplay value={payment.refunded_amount} currency={agreement.currency.code} /> · Unapplied <MoneyDisplay value={payment.unapplied_amount} currency={agreement.currency.code} />
                </div>
            </li>)}</ul>}
        </>}
    </section>;
}
