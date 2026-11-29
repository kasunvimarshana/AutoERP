/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { describe, expect, it } from 'vitest';
import { formatMoney } from './formatMoney';

describe('formatMoney', () => {
    it('formats standard 2-decimal currencies (LKR, USD) correctly', () => {
        expect(formatMoney('3100.000000', 'LKR')).toContain('3,100.00');
        expect(formatMoney('1234.56', 'USD')).toContain('1,234.56');
        expect(formatMoney(0, 'USD')).toContain('0.00');
        expect(formatMoney('0.000000', 'LKR')).toContain('0.00');
    });

    it('formats zero-decimal currencies (JPY, KRW, VND) without a decimal point', () => {
        const jpyFormatted = formatMoney('100.000000', 'JPY');
        expect(jpyFormatted).toContain('100');
        expect(jpyFormatted).not.toContain('.00');
        expect(jpyFormatted).not.toMatch(/\.$/);

        const krwFormatted = formatMoney('50000', 'KRW');
        expect(krwFormatted).toContain('50,000');
        expect(krwFormatted).not.toContain('.');
    });

    it('rounds zero-decimal currencies using half-up arithmetic', () => {
        expect(formatMoney('499.50', 'JPY')).toContain('500');
        expect(formatMoney('499.49', 'JPY')).toContain('499');
    });

    it('formats 3-decimal currencies (KWD, BHD, OMR) with 3 fractional digits', () => {
        const kwdFormatted = formatMoney('1.5', 'KWD');
        expect(kwdFormatted).toContain('1.500');

        const bhdFormatted = formatMoney('12.3456', 'BHD');
        expect(bhdFormatted).toContain('12.346');
    });

    it('applies half-up rounding accurately without binary floating point drift', () => {
        expect(formatMoney('1.235', 'USD')).toContain('1.24');
        expect(formatMoney('1.234', 'USD')).toContain('1.23');
        expect(formatMoney('9.999', 'USD')).toContain('10.00');
        expect(formatMoney('99.995', 'USD')).toContain('100.00');
    });

    it('handles negative monetary amounts correctly', () => {
        const negativeUsd = formatMoney('-1234.56', 'USD');
        expect(negativeUsd).toContain('-');
        expect(negativeUsd).toContain('1,234.56');

        const negativeJpy = formatMoney('-500', 'JPY');
        expect(negativeJpy).toContain('-');
        expect(negativeJpy).toContain('500');
        expect(negativeJpy).not.toContain('.');
    });

    it('respects explicit decimalPlaces override parameter', () => {
        expect(formatMoney('10.5', 'USD', 4)).toContain('10.5000');
        expect(formatMoney('10.555', 'USD', 0)).toContain('11');
    });

    it('supports CurrencyLike objects with custom decimal_places', () => {
        const customCurrency = { id: 99, code: 'CUS', decimal_places: 4, symbol: 'C$' };
        expect(formatMoney('25.12345', customCurrency)).toContain('25.1235');
    });
});
