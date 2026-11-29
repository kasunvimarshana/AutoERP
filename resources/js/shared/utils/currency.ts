/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

export interface CurrencyLike {
    id: number | string;
    code?: string | null;
    name?: string | null;
    symbol?: string | null;
    decimal_places?: number | null;
    is_active?: boolean;
    is_default?: boolean;
}

const FALLBACK_DEFAULT_CURRENCY_CODES = ['LKR', 'USD'] as const;

/**
 * Standard ISO 4217 minor currency units (decimal places) for canonical currencies.
 */
export const ISO_4217_CURRENCY_DECIMAL_PLACES: Readonly<Record<string, number>> = {
    // 0 Decimals (Zero-minor-unit currencies)
    BIF: 0,
    CLP: 0,
    DJF: 0,
    GNF: 0,
    ISK: 0,
    JPY: 0,
    KMF: 0,
    KRW: 0,
    PYG: 0,
    RWF: 0,
    UGX: 0,
    VND: 0,
    VUV: 0,
    XAF: 0,
    XOF: 0,
    XPF: 0,

    // 3 Decimals (Three-minor-unit currencies)
    BHD: 3,
    IQD: 3,
    JOD: 3,
    KWD: 3,
    LYD: 3,
    OMR: 3,
    TND: 3,

    // 4 Decimals
    CLF: 4,
    UYW: 4,
};

/**
 * Resolves the appropriate decimal places for a currency.
 *
 * Precedence:
 * 1. Explicit `decimal_places` property on CurrencyLike object (if non-null/defined)
 * 2. ISO 4217 standard minor units if currency code is recognized
 * 3. Configured fallback (default: 2)
 */
export function resolveCurrencyDecimalPlaces(
    currency?: string | CurrencyLike | null,
    configuredFallback = 2,
): number {
    if (!currency) {
        return configuredFallback;
    }

    if (typeof currency === 'object') {
        if (
            typeof currency.decimal_places === 'number'
            && Number.isInteger(currency.decimal_places)
            && currency.decimal_places >= 0
        ) {
            return currency.decimal_places;
        }

        if (currency.code) {
            return resolveCurrencyDecimalPlaces(currency.code, configuredFallback);
        }

        return configuredFallback;
    }

    const code = currency.trim().toUpperCase();
    if (code in ISO_4217_CURRENCY_DECIMAL_PLACES) {
        return ISO_4217_CURRENCY_DECIMAL_PLACES[code]!;
    }

    return configuredFallback;
}

/**
 * Resolves the default currency from a collection of currencies.
 *
 * Precedence:
 * 1. Active currency explicitly marked `is_default === true`
 * 2. Active currency matching configured bootstrap defaults ('LKR', 'USD')
 * 3. First active currency in the collection
 * 4. First available currency in the collection (if no active currencies exist)
 */
export function findDefaultCurrency<T extends CurrencyLike>(
    currencies: T[] | null | undefined,
): T | null {
    if (!currencies || currencies.length === 0) {
        return null;
    }

    const activeCurrencies = currencies.filter((currency) => currency.is_active !== false);
    const candidatePool = activeCurrencies.length > 0 ? activeCurrencies : currencies;

    // 1. Explicitly marked default
    const explicitDefault = candidatePool.find((currency) => currency.is_default === true);
    if (explicitDefault) {
        return explicitDefault;
    }

    // 2. Known configured default codes
    for (const code of FALLBACK_DEFAULT_CURRENCY_CODES) {
        const matchingCode = candidatePool.find(
            (currency) => currency.code?.toUpperCase() === code,
        );
        if (matchingCode) {
            return matchingCode;
        }
    }

    // 3. Fallback to first candidate
    return candidatePool[0] ?? null;
}

export function resolveDefaultCurrencyId(
    currencies: CurrencyLike[] | null | undefined,
): string {
    const defaultCurrency = findDefaultCurrency(currencies);
    return defaultCurrency ? String(defaultCurrency.id) : '';
}
