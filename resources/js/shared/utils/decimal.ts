/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

const SCALE = 6;
const FACTOR = 10n ** BigInt(SCALE);
const decimalPattern = /^-?\d+(\.\d*)?$/;

function scaled(value: string | number | null | undefined): bigint {
    const input = String(value ?? '0').trim();
    if (!decimalPattern.test(input)) return 0n;

    const negative = input.startsWith('-');
    const [whole, fraction = ''] = (negative ? input.slice(1) : input).split('.');
    const amount = (BigInt(whole) * FACTOR) + BigInt(fraction.padEnd(SCALE, '0').slice(0, SCALE));
    return negative ? -amount : amount;
}

function decimal(value: bigint): string {
    const negative = value < 0n;
    const amount = negative ? -value : value;
    const whole = amount / FACTOR;
    const fraction = String(amount % FACTOR).padStart(SCALE, '0');
    return `${negative ? '-' : ''}${whole}.${fraction}`;
}

export function addDecimal(left: string, right: string): string {
    return decimal(scaled(left) + scaled(right));
}

export function subtractDecimal(left: string, right: string): string {
    return decimal(scaled(left) - scaled(right));
}

export function multiplyDecimal(left: string, right: string): string {
    return decimal((scaled(left) * scaled(right)) / FACTOR);
}

export function percentageOfDecimal(value: string, rate: string): string {
    return decimal((scaled(value) * scaled(rate)) / (FACTOR * 100n));
}

export function sumDecimals(values: string[]): string {
    return decimal(values.reduce((total, value) => total + scaled(value), 0n));
}

export function nonNegativeDecimal(value: string): string {
    return scaled(value) < 0n ? '0.000000' : decimal(scaled(value));
}

export function isDecimalString(value: string): boolean {
    const input = value.trim();
    return input === '' || decimalPattern.test(input);
}

export function normalizeDecimalInput(value: string): string {
    return value.replace(/[^\d.-]/g, '');
}

export function finalizeDecimalInput(value: string): string {
    return value.endsWith('.') ? value.slice(0, -1) : value;
}

export function formatDecimalInputDisplay(
    value: string | number | undefined,
    decimalPlaces = 2,
): string {
    const raw = String(value ?? '').trim();
    if (raw === '') return '';
    const match = raw.match(/^(-?\d+)(?:\.(\d+))?$/);
    if (!match) return raw;

    if (decimalPlaces === 0) {
        return match[1];
    }

    const fraction = (match[2] ?? '').slice(0, decimalPlaces).padEnd(decimalPlaces, '0');
    return `${match[1]}.${fraction}`;
}

/**
 * Exact string-based decimal rounding without binary floating-point conversion.
 */
export function roundDecimal(
    value: string | number | null | undefined,
    scale = 2,
    mode: 'half_up' | 'half_even' | 'truncate' = 'half_up',
): string {
    const raw = String(value ?? '0').trim();
    if (!decimalPattern.test(raw)) return scale === 0 ? '0' : `0.${'0'.repeat(scale)}`;

    const negative = raw.startsWith('-');
    const [whole, fractionRaw = ''] = (negative ? raw.slice(1) : raw).split('.');
    let wholeStr = whole.replace(/^0+(?=\d)/, '') || '0';

    if (scale === 0) {
        if (fractionRaw.length > 0 && mode !== 'truncate') {
            const nextDigit = Number(fractionRaw[0]);
            let increment = false;
            if (mode === 'half_up') {
                increment = nextDigit >= 5;
            } else if (mode === 'half_even') {
                const remainder = fractionRaw.slice(1);
                const hasRemainder = remainder.replace(/0/g, '') !== '';
                if (nextDigit > 5 || (nextDigit === 5 && hasRemainder)) {
                    increment = true;
                } else if (nextDigit === 5) {
                    const lastDigit = Number(wholeStr[wholeStr.length - 1] ?? '0');
                    increment = lastDigit % 2 !== 0;
                }
            }
            if (increment) {
                wholeStr = incrementDigits(wholeStr);
            }
        }
        return `${negative && wholeStr !== '0' ? '-' : ''}${wholeStr}`;
    }

    if (fractionRaw.length <= scale) {
        return `${negative && (wholeStr !== '0' || fractionRaw.replace(/0/g, '') !== '') ? '-' : ''}${wholeStr}.${fractionRaw.padEnd(scale, '0')}`;
    }

    const targetFraction = fractionRaw.slice(0, scale);
    if (mode === 'truncate') {
        return `${negative && (wholeStr !== '0' || targetFraction.replace(/0/g, '') !== '') ? '-' : ''}${wholeStr}.${targetFraction}`;
    }

    const nextDigit = Number(fractionRaw[scale]);
    const remainder = fractionRaw.slice(scale + 1);
    const hasRemainder = remainder.replace(/0/g, '') !== '';

    let increment = false;
    if (mode === 'half_up') {
        increment = nextDigit >= 5;
    } else if (mode === 'half_even') {
        if (nextDigit > 5 || (nextDigit === 5 && hasRemainder)) {
            increment = true;
        } else if (nextDigit === 5) {
            const lastDigit = Number(targetFraction[targetFraction.length - 1] ?? '0');
            increment = lastDigit % 2 !== 0;
        }
    }

    if (increment) {
        const incremented = incrementDigits(targetFraction);
        if (incremented.length > scale) {
            wholeStr = incrementDigits(wholeStr);
            return `${negative && wholeStr !== '0' ? '-' : ''}${wholeStr}.${'0'.repeat(scale)}`;
        }
        return `${negative && (wholeStr !== '0' || incremented.replace(/0/g, '') !== '') ? '-' : ''}${wholeStr}.${incremented.padStart(scale, '0')}`;
    }

    return `${negative && (wholeStr !== '0' || targetFraction.replace(/0/g, '') !== '') ? '-' : ''}${wholeStr}.${targetFraction}`;
}

function incrementDigits(str: string): string {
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

export function compareDecimalStrings(left: string, right: string): -1 | 0 | 1 {
    const difference = scaled(left) - scaled(right);
    if (difference < 0n) return -1;
    if (difference > 0n) return 1;
    return 0;
}

export function isPositiveDecimal(value: string): boolean {
    return isDecimalString(value) && value.trim() !== '' && compareDecimalStrings(value, '0') > 0;
}

export function isNonNegativeDecimal(value: string): boolean {
    return isDecimalString(value) && (value.trim() === '' || compareDecimalStrings(value, '0') >= 0);
}
