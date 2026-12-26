/**
 * Texts, numbers and dates in the language of the admin. Magento translates:
 * `npm run phrases` writes every text passed to t() into
 * Model/I18n/PhraseCatalog.php, and the page brings along what is different
 * from English. It only finds plain strings, so nothing is put together inside
 * the call.
 *
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

let translations: Record<string, string> = {};

/** Before anything is drawn. */
export function setTranslations(map: Record<string, string>): void {
  translations = map;
}

export function t(phrase: string): string {
  return translations[phrase] || phrase;
}

/** The phrase for one, or the one for more with the number in place of %1. */
export function plural(count: number, one: string, more: string): string {
  return count === 1 ? one : more.replace('%1', numberLabel(count));
}

/** Numbers and dates are written like on the rest of the page. */
const locale = (): string | undefined => document.documentElement.lang || undefined;

export function numberLabel(value: number): string {
  return new Intl.NumberFormat(locale()).format(value);
}

export const percentLabel = (share: number): string => new Intl.NumberFormat(locale(), { style: 'percent' }).format(share);

let timezone: string | undefined;

/** Times are those of the shop, on every page and whatever the clock of the computer says. */
export function setTimezone(name: string | undefined): void {
  timezone = name;
}

/** Dates of the server in the merchant's own way. "2026-12-25 09:00" is the time of the shop already, "2026-12-25T09:00:00Z" is UTC. */
export function dateLabel(value: string, parts: Intl.DateTimeFormatOptions): string {
  const isUniversal = /(Z|[+-]\d\d:?\d\d)$/.test(value);
  const date = new Date(isUniversal ? value : `${value.replace(' ', 'T')}${value.length > 10 ? 'Z' : ''}`);
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat(locale(), { ...parts, timeZone: isUniversal ? timezone : 'UTC' }).format(date);
}
