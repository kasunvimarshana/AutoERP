/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { resolveCurrencyDecimalPlaces, type CurrencyLike } from './currency';

/**
 * Formats a monetary amount according to the currency's decimal precision and conventions.
 *
 * @param value Raw monetary decimal string or number
 * @param currency Currency code string (e.g. 'LKR', 'USD', 'JPY') or CurrencyLike object
 * @param decimalPlaces Optional explicit decimal places override
 */
export function formatMoney(
    value?: string | number | null,
    currency: string | CurrencyLike = 'LKR',
    decimalPlaces?: number,
): string {
    const currencyCode = typeof currency === 'object' ? (currency.code ?? 'LKR') : currency;
    const places = decimalPlaces !== undefined
        ? Math.max(0, decimalPlaces)
        : resolveCurrencyDecimalPlaces(currency);

    const decimal = normalizeDecimalWithPlaces(value, places);
    const symbol = currencyCode === '' ? '' : currencySymbol(currencyCode);
    const fractionPart = places > 0 ? `.${decimal.fraction}` : '';

    return `${symbol}${symbol.length > 1 ? ' ' : ''}${decimal.sign}${groupInteger(decimal.integer)}${fractionPart}`;
}

/**
 * Exact decimal normalization with half-up rounding.
 */
function normalizeDecimalWithPlaces(
    value: string | number | null | undefined,
    places: number,
): { sign: string; integer: string; fraction: string } {
    const raw = String(value ?? '0').trim();
    const match = raw.match(/^(-)?(\d+)(?:\.(\d+))?$/);
    if (!match) {
        return {
            sign: '',
            integer: '0',
            fraction: places > 0 ? '0'.repeat(places) : '',
        };
    }

    const sign = match[1] ? '-' : '';
    let wholeStr = match[2].replace(/^0+(?=\d)/, '') || '0';
    const fractionRaw = match[3] ?? '';

    if (places === 0) {
        if (fractionRaw.length > 0) {
            const firstDigit = Number(fractionRaw[0]);
            if (firstDigit >= 5) {
                wholeStr = incrementIntegerString(wholeStr);
            }
        }
        return {
            sign: wholeStr === '0' ? '' : sign,
            integer: wholeStr,
            fraction: '',
        };
    }

    if (fractionRaw.length <= places) {
        return {
            sign: wholeStr === '0' && fractionRaw.replace(/0/g, '') === '' ? '' : sign,
            integer: wholeStr,
            fraction: fractionRaw.padEnd(places, '0'),
        };
    }

    // Fraction has more digits than target places: apply half-up rounding
    const targetFraction = fractionRaw.slice(0, places);
    const nextDigit = Number(fractionRaw[places]);

    if (nextDigit >= 5) {
        const incrementedFraction = incrementIntegerString(targetFraction);
        if (incrementedFraction.length > places) {
            // Rollover: e.g. 99 + 1 = 100 with places = 2 -> integer increments by 1
            wholeStr = incrementIntegerString(wholeStr);
            return {
                sign: wholeStr === '0' ? '' : sign,
                integer: wholeStr,
                fraction: '0'.repeat(places),
            };
        }
        return {
            sign: wholeStr === '0' && incrementedFraction.replace(/0/g, '') === '' ? '' : sign,
            integer: wholeStr,
            fraction: incrementedFraction.padStart(places, '0'),
        };
    }

    return {
        sign: wholeStr === '0' && targetFraction.replace(/0/g, '') === '' ? '' : sign,
        integer: wholeStr,
        fraction: targetFraction,
    };
}

function incrementIntegerString(str: string): string {
    const digits = str.split('').map(Number);
    let carry = 1;
    for (let i = digits.length - 1; i >= 0 && carry > 0; i--) {
        const sum = digits[i] + carry;
        digits[i] = sum % 10;
        carry = Math.floor(sum / 10);
    }
    if (carry > 0) {
        digits.unshift(carry);
    }
    return digits.join('');
}

function groupInteger(value: string): string {
    return value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function currencySymbol(currency: string): string {
    try {
        const parts = new Intl.NumberFormat(undefined, { style: 'currency', currency }).formatToParts(0);
        return parts.find((part) => part.type === 'currency')?.value ?? `${currency} `;
    } catch {
        return `${currency} `;
    }
}
