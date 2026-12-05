/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import type { RentalBillingMoneyMetric, RentalBillingSummarySide } from './rentalBillingApi';

export function RentalBillingSummaryMoney({ summary, metric }: {
    summary?: RentalBillingSummarySide;
    metric: RentalBillingMoneyMetric;
}) {
    if (!summary || summary.by_currency?.length === 0) return <>—</>;
    if (!summary.by_currency) return <MoneyDisplay value={summary[metric]} preservePrecision />;

    return (
        <div className="space-y-1">
            {summary.by_currency.map(row => (
                <div key={row.currency_code ?? 'unknown'} className="flex flex-wrap items-baseline gap-x-2">
                    <span className="text-xs font-medium text-slate-600">{row.currency_code ?? 'Currency unavailable'}</span>
                    <MoneyDisplay value={row[metric]} currency={row.currency_code ?? ''} decimalPlaces={row.decimal_places ?? undefined} preservePrecision />
                </div>
            ))}
        </div>
    );
}
