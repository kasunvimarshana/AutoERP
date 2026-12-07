/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { formatMoney } from '@/shared/utils/formatMoney';
import { resolveCurrencyDecimalPlaces, type CurrencyLike } from '@/shared/utils/currency';

export function MoneyDisplay({
    value,
    currency,
    decimalPlaces,
    preservePrecision = false,
}: {
    value?: string | number | null;
    currency?: string | CurrencyLike;
    decimalPlaces?: number;
    preservePrecision?: boolean;
}) {
    const fraction = String(value ?? '').split('.')[1]?.replace(/0+$/, '') ?? '';
    const places = preservePrecision
        ? Math.max(decimalPlaces ?? resolveCurrencyDecimalPlaces(currency), fraction.length)
        : decimalPlaces;
    return <span className="tabular-nums">{formatMoney(value, currency, places)}</span>;
}
