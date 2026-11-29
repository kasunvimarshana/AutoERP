/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { formatMoney } from '@/shared/utils/formatMoney';
import type { CurrencyLike } from '@/shared/utils/currency';

export function MoneyDisplay({
    value,
    currency,
    decimalPlaces,
}: {
    value?: string | number | null;
    currency?: string | CurrencyLike;
    decimalPlaces?: number;
}) {
    return <span className="tabular-nums">{formatMoney(value, currency, decimalPlaces)}</span>;
}
