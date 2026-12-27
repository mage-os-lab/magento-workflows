/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from './i18n';
import type { ShopFormat } from './types';

/**
 * Numbers as people write them and as they are stored. "1.000,50" is what a
 * German types for 1000.50, and only that is stored.
 */

export type NumberKind = 'money' | 'number';

/** How the signed-in person writes numbers. */
export interface NumberStyle {
  locale: string;
  decimal: string;
  group: string;
}

let style: NumberStyle = { locale: 'en-US', decimal: '.', group: ',' };
let currency = 'USD';
/** In some shops every store view has its own, and then an amount alone doesn't say which one it is in. */
let hasOneCurrency = true;

/** Before anything is drawn. */
export function setNumberStyle(numbers: Partial<NumberStyle> | undefined, shop: ShopFormat | undefined): void {
  const locale = numbers?.locale || document.documentElement.lang || 'en-US';
  const parts = new Intl.NumberFormat(locale, { useGrouping: true }).formatToParts(12345.5);
  const symbol = (type: string, otherwise: string): string => parts.find((p) => p.type === type)?.value ?? otherwise;
  style = { locale, decimal: numbers?.decimal || symbol('decimal', '.'), group: numbers?.group || symbol('group', ',') };
  currency = shop?.currency || 'USD';
  hasOneCurrency = shop?.oneCurrency !== false;
}

/** "1000.50" for "1,000.50", "1.000,50 €" or "1 000,50". Null when it isn't a number. */
export function storedNumber(text: string): string | null {
  const plain = [currency, signOf().sign]
    .reduce((rest, sign) => rest.replace(sign, ''), text)
    .replace(/[\s\u00a0\u202f'’]/g, '')
    .replace(/^−/, '-');
  if (!/^-?[\d.,]*\d[\d.,]*$/.test(plain)) {
    return null;
  }
  const last = Math.max(plain.lastIndexOf('.'), plain.lastIndexOf(','));
  const separator = plain[last];
  const count = plain.split(separator).length - 1;
  const hasBoth = plain.includes('.') && plain.includes(',');
  // "1,000" is a thousand where the comma groups, and "1,5" is one and a half everywhere
  const groups = !hasBoth && last >= 0 && (count > 1 || (separator !== style.decimal && /^-?[1-9]\d{0,2}[.,]\d{3}$/.test(plain)));
  const [whole, rest] = last < 0 || groups ? [plain, ''] : [plain.slice(0, last), plain.slice(last + 1)];
  if (!/^-?(\d*|\d{1,3}([.,]\d{3})+)$/.test(whole) || (hasBoth && whole.includes(separator))) {
    return null;
  }
  const digits = whole.replace(/[.,]/g, '').replace(/^(-?)0+(?=\d)/, '$1');
  return `${/\d$/.test(digits) ? digits : `${digits}0`}${rest === '' ? '' : `.${rest}`}`;
}

/** What the engine can calculate with */
export const isNumber = (stored: string): boolean => /^-?\d+(\.\d+)?$/.test(stored.trim());

/** What a field shows once it was left: "1,000.50" */
export function shownNumber(stored: string, kind: NumberKind): string {
  return isNumber(stored) ? format(Number(stored), kind, {}) : stored;
}

/** The same with the currency, for sentences: "$1,000.50", or without it when the shop has several. */
export function numberInWords(stored: string, kind: NumberKind): string {
  return isNumber(stored) ? format(Number(stored), kind, kind === 'money' && hasOneCurrency ? { style: 'currency', currency } : {}) : stored;
}

/** What to say about a text that isn't one. */
export function notANumber(text: string): string {
  return t('“%1” isn’t a number. Write it like %2.').replace('%1', text.trim()).replace('%2', shownNumber('1000.5', 'money'));
}

/** What stands in front of or behind an amount. Nothing when it could be another currency. */
export const currencySign = (): { sign: string; isBehind: boolean } | null => (hasOneCurrency ? signOf() : null);

function signOf(): { sign: string; isBehind: boolean } {
  const parts = new Intl.NumberFormat(style.locale, { style: 'currency', currency }).formatToParts(1);
  const at = parts.findIndex((p) => p.type === 'currency');
  return { sign: parts[at].value, isBehind: at > parts.findIndex((p) => p.type === 'integer') };
}

function format(value: number, kind: NumberKind, options: Intl.NumberFormatOptions): string {
  const decimals = kind === 'number' ? 0 : new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().minimumFractionDigits;
  return new Intl.NumberFormat(style.locale, { ...options, minimumFractionDigits: decimals, maximumFractionDigits: 4 }).format(value);
}
