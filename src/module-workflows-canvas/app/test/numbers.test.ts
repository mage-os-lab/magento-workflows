/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { afterEach, describe, expect, it } from 'vitest';
import type { ShopFormat } from '../src/types';
import { currencySign, notANumber, numberInWords, setNumberStyle, shownNumber, storedNumber } from '../src/numbers';

const shop = (currency: string): ShopFormat => ({ locale: 'en-US', timezone: 'UTC', currency });
const space = (text: string): string => text.replace(/[\u00a0\u202f]/g, ' ');

afterEach(() => setNumberStyle(undefined, undefined));

describe('numbers as people write them', () => {
  it('reads American numbers', () => {
    setNumberStyle({ locale: 'en-US', decimal: '.', group: ',' }, shop('USD'));
    const read = { '300': '300', '1,000': '1000', '1.000': '1.000', '1.000,50': '1000.50', '1,000.50': '1000.50', '1,5': '1.5', '$1,234,567': '1234567', '49.90': '49.90', '.5': '0.5', '-3': '-3', '007': '7', '300 USD': '300' };
    expect(Object.fromEntries(Object.keys(read).map((text) => [text, storedNumber(text)]))).toEqual(read);
    expect(['', '-', 'abc', '1,2,3', '1.000.50', '12 pieces', '300 EUR'].map(storedNumber)).toEqual(Array(7).fill(null));
  });

  it('reads German numbers', () => {
    setNumberStyle({ locale: 'de-DE', decimal: ',', group: '.' }, shop('EUR'));
    const read = { '1.000': '1000', '1.000,50': '1000.50', '1,5': '1.5', '1.5': '1.5', '1 000,50 €': '1000.50', '0.125': '0.125' };
    expect(Object.fromEntries(Object.keys(read).map((text) => [text, storedNumber(text)]))).toEqual(read);
    expect(shownNumber('1000.5', 'money')).toBe('1.000,50');
    expect(space(numberInWords('1000.5', 'money'))).toBe('1.000,50 €');
    expect(currencySign()).toEqual({ sign: '€', isBehind: true });
  });

  it('shows what was understood', () => {
    setNumberStyle({ locale: 'en-US' }, shop('USD'));
    expect([shownNumber('1.000', 'money'), shownNumber('1000', 'money'), shownNumber('1000', 'number'), shownNumber('0.125', 'number')]).toEqual(['1.00', '1,000.00', '1,000', '0.125']);
    expect(numberInWords('300', 'money')).toBe('$300.00');
    expect(numberInWords('{{ trigger.grand_total }}', 'money')).toBe('{{ trigger.grand_total }}');
    expect(notANumber('12 pieces')).toBe('“12 pieces” isn’t a number. Write it like 1,000.50.');
    setNumberStyle({ locale: 'en-US' }, shop('JPY'));
    expect(numberInWords('1000', 'money')).toBe('¥1,000');
    // The amount of an order in another currency is no amount in dollars
    setNumberStyle({ locale: 'en-US' }, { ...shop('USD'), oneCurrency: false });
    expect([numberInWords('1000', 'money'), currencySign(), storedNumber('$1,000')]).toEqual(['1,000.00', null, '1000']);
  });
});
