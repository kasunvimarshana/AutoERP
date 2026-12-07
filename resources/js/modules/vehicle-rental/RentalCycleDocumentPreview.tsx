import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { resolveCurrencyDecimalPlaces } from '@/shared/utils/currency';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { AgreementKind, type Agreement } from './agreements';
import type { BillingCycleDocumentPreview } from './agreementApi';

interface Props {
    document: BillingCycleDocumentPreview;
    agreement: Agreement;
    kind: AgreementKind;
}

export function RentalCycleDocumentPreview({ document, agreement, kind }: Props) {
    const currency = agreement.currency;
    const money = (amount: string) => {
        const precision = (amount.split('.')[1] ?? '').replace(/0+$/, '').length;
        return <MoneyDisplay value={amount} currency={currency} decimalPlaces={Math.max(precision, resolveCurrencyDecimalPlaces(currency))} />;
    };
    const owner = kind === AgreementKind.Owner;
    const credit = document.kind === 'credit';
    const heading = credit ? (owner ? 'Vehicle Owner Credit Note' : 'Customer Rental Credit Note')
        : (owner ? 'Vehicle Owner Bill' : 'Customer Rental Invoice');
    const showAllowances = isPositiveDecimal(document.line_allowances);
    const summary = [
        { label: credit ? 'Original allowances' : 'Charges at stated rates', amount: document.charges },
        { label: credit ? 'Less charges offset' : 'Less line allowances', amount: document.line_allowances, deduction: true, optional: true },
        { label: 'Less tax included in rates', amount: document.included_tax, deduction: true, optional: true },
        { label: 'Subtotal before tax', amount: document.subtotal_before_tax },
        { label: 'Tax', amount: document.ordinary_tax, optional: true },
        { label: 'Less withholding', amount: document.withholding, deduction: true, optional: true },
    ];

    return (
        <section aria-label={`${heading} preview`} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <header className={`flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 p-4 ${owner ? 'bg-purple-50' : 'bg-blue-50'}`}>
                <div>
                    <h4 className="font-semibold text-slate-900">{heading} preview</h4>
                    <p className="text-sm text-slate-700">{owner ? 'Vehicle owner' : 'Bill to customer'} · {agreement.party.name}</p>
                </div>
                <div className="text-sm text-slate-600 sm:text-right">
                    <div>{agreement.reference} · {currency.code}</div>
                    <div>Document date {document.invoice_date}{document.due_date && ` · Due ${document.due_date}`}</div>
                </div>
            </header>
            <dl className="grid gap-x-8 gap-y-2 border-b border-slate-200 px-4 py-3 text-sm sm:grid-cols-2">
                {document.period_from && document.period_until && (
                    <div><dt className="font-medium text-slate-700">Rental period</dt><dd>{document.period_from} – {document.period_until}</dd></div>
                )}
                {document.references?.filter(reference => !['Agreement Reference', 'Billing Period'].includes(reference.label)).map(reference => (
                    <div key={reference.label}><dt className="font-medium text-slate-700">{reference.label}</dt><dd>{reference.value}</dd></div>
                ))}
            </dl>
            <div className="overflow-x-auto">
                <table className="w-full table-auto text-sm">
                    <thead className="bg-slate-50 text-slate-700">
                        <tr>
                            <th scope="col" className="p-3 text-left">{credit ? 'Credit and offsets' : 'Rental charges and services'}</th>
                            <th scope="col" className="p-3 text-right">Qty</th>
                            <th scope="col" className="p-3 text-right">Rate</th>
                            {showAllowances && <th scope="col" className="p-3 text-right">{credit ? 'Offset' : 'Allowance'}</th>}
                            <th scope="col" className="p-3 text-right">Tax</th>
                            <th scope="col" className="p-3 text-right">Line total</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {document.lines.map(line => (
                            <tr key={line.line_number} className="align-top">
                                <td className="p-3">
                                    <div className="font-medium text-slate-900">{line.description}</div>
                                    {line.formula && <div className="text-xs text-slate-600">{line.formula}</div>}
                                    {line.original_amount && (
                                        <div className="text-xs text-slate-600">
                                            Calculated amount {money(line.original_amount)}{line.override_reason && ` · ${line.override_reason}`}
                                        </div>
                                    )}
                                    {line.allowances.map((allowance, index) => (
                                        <div key={index} className="text-xs text-slate-600">
                                            {credit ? 'Offset' : 'Allowance'} · {allowance.label} ({money(allowance.amount)})
                                            {allowance.reason && ` · ${allowance.reason}`}
                                        </div>
                                    ))}
                                </td>
                                <td className="whitespace-nowrap p-3 text-right tabular-nums">{line.quantity.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')} {line.unit}</td>
                                <td className="whitespace-nowrap p-3 text-right">{money(line.unit_price)}</td>
                                {showAllowances && <td className="whitespace-nowrap p-3 text-right">{money(line.discount_amount)}</td>}
                                <td className="whitespace-nowrap p-3 text-right">{money(line.ordinary_tax)}</td>
                                <td className="whitespace-nowrap p-3 text-right font-semibold">{money(line.line_total)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <dl className="space-y-2 border-t border-slate-200 bg-slate-50 p-4 text-sm sm:pl-[45%]">
                {summary.filter(row => !row.optional || isPositiveDecimal(row.amount)).map(row => (
                    <div key={row.label} className="flex justify-between gap-4">
                        <dt>{row.label}</dt>
                        <dd>{row.deduction && '−'}{money(row.amount)}</dd>
                    </div>
                ))}
                <div className="flex justify-between gap-4 border-t border-slate-300 pt-2 font-semibold text-slate-900">
                    <dt>{credit ? 'Credit note total' : owner ? 'Net bill total' : 'Invoice total'}</dt>
                    <dd>{money(document.grand_total)}</dd>
                </div>
            </dl>
        </section>
    );
}
