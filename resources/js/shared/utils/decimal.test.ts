/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { describe, expect, it } from 'vitest';
import {
    addDecimal,
    compareDecimalStrings,
    formatDecimalInputDisplay,
    isDecimalString,
    multiplyDecimal,
    roundDecimal,
    subtractDecimal,
    sumDecimals,
} from './decimal';

describe('decimal utilities', () => {
    describe('roundDecimal', () => {
        it('rounds half-up by default', () => {
            expect(roundDecimal('1.255', 2)).toBe('1.26');
            expect(roundDecimal('1.254', 2)).toBe('1.25');
            expect(roundDecimal('-1.255', 2)).toBe('-1.26');
            expect(roundDecimal('9.999', 2)).toBe('10.00');
            expect(roundDecimal('100', 2)).toBe('100.00');
        });

        it('rounds to zero decimal places', () => {
            expect(roundDecimal('123.5', 0)).toBe('124');
            expect(roundDecimal('123.49', 0)).toBe('123');
            expect(roundDecimal('-123.5', 0)).toBe('-124');
        });

        it('rounds half-even (Banker’s rounding)', () => {
            expect(roundDecimal('1.245', 2, 'half_even')).toBe('1.24');
            expect(roundDecimal('1.255', 2, 'half_even')).toBe('1.26');
            expect(roundDecimal('2.5', 0, 'half_even')).toBe('2');
            expect(roundDecimal('3.5', 0, 'half_even')).toBe('4');
        });

        it('truncates when mode is truncate', () => {
            expect(roundDecimal('1.259', 2, 'truncate')).toBe('1.25');
            expect(roundDecimal('123.99', 0, 'truncate')).toBe('123');
        });
    });

    describe('formatDecimalInputDisplay', () => {
        it('formats 2 decimals by default', () => {
            expect(formatDecimalInputDisplay('12.34')).toBe('12.34');
            expect(formatDecimalInputDisplay('12.3')).toBe('12.30');
            expect(formatDecimalInputDisplay('12')).toBe('12.00');
        });

        it('formats 0 decimals when decimalPlaces is 0', () => {
            expect(formatDecimalInputDisplay('123', 0)).toBe('123');
            expect(formatDecimalInputDisplay('123.45', 0)).toBe('123');
        });

        it('formats custom decimal places', () => {
            expect(formatDecimalInputDisplay('1.2', 3)).toBe('1.200');
        });
    });

    describe('basic arithmetic', () => {
        it('adds decimals accurately', () => {
            expect(addDecimal('0.100000', '0.200000')).toBe('0.300000');
        });

        it('subtracts decimals accurately', () => {
            expect(subtractDecimal('1.000000', '0.000001')).toBe('0.999999');
        });

        it('multiplies decimals accurately', () => {
            expect(multiplyDecimal('10.500000', '2.000000')).toBe('21.000000');
        });

        it('sums decimals accurately', () => {
            expect(sumDecimals(['1.000000', '2.500000', '3.250000'])).toBe('6.750000');
        });

        it('validates decimal strings', () => {
            expect(isDecimalString('123.45')).toBe(true);
            expect(isDecimalString('-123.45')).toBe(true);
            expect(isDecimalString('abc')).toBe(false);
        });

        it('compares decimal strings correctly', () => {
            expect(compareDecimalStrings('1.5', '1.2')).toBe(1);
            expect(compareDecimalStrings('1.2', '1.5')).toBe(-1);
            expect(compareDecimalStrings('1.500', '1.5')).toBe(0);
        });
    });
});
