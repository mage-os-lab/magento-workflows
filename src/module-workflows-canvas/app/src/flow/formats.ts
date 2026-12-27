/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { ShopFormat } from '../types';
import { variableLabel, type Variable } from './variables';

/**
 * How a value appears in a text. Stored are the engine's filters
 * ({{ trigger.created_at | date: "long" }}), shown are words and an example.
 */
export interface Format {
  /** Filters without the leading "|", '' = as it is. */
  filter: string;
  label: string;
  example?: string;
  /** For the value in the text, where a long label is in the way. */
  short?: string;
}

/** A column of a list shown as a table. */
export interface Column {
  name: string;
  heading: string;
}

export interface Chip {
  path: string;
  format: string;
  /** Text for an empty value. */
  fallback: string;
}

type Kind = 'text' | 'number' | 'money' | 'date' | 'time' | 'list' | 'picture';

const MONEY = /(^|_)(total|subtotal|price|amount|discount|tax|shipping|paid|due|invoiced|refunded|cost|fee|balance|revenue|after_refunds|orders_total|value)(_|$)/;
const NOT_MONEY = /(^|_)(qty|count|percent|weight|id|ids|rate|code|method|description|number|name|label|class|status|type|information)(_|$)/;

let shop: ShopFormat = { locale: 'en-US', timezone: 'UTC', currency: 'USD' };

/** Same approach as the labels of variables: needed deep inside texts. */
export function setShopFormat(format: ShopFormat | undefined): void {
  shop = format ?? shop;
}

/** For fields nobody described: "grand_total" is an amount, "total_qty" isn't. */
export function soundsLikeMoney(name: string): boolean {
  return MONEY.test(name) && !NOT_MONEY.test(name);
}

export function kindOf(variable: Pick<Variable, 'path' | 'type' | 'sample' | 'kind'>): Kind {
  if (variable.type === 'list') {
    return 'list';
  }
  if (variable.kind !== undefined) {
    // The server knows the record; choices, countries and yes or no are words by then
    return (['number', 'money', 'date', 'time', 'picture'] as const).find((kind) => kind === variable.kind) ?? 'text';
  }
  const name = variable.path.split('.').pop() ?? '';
  const sample = variable.sample ?? '';
  if (/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d/.test(sample) || (sample === '' && /_at$/.test(name))) {
    return 'time';
  }
  if (/^\d{4}-\d\d-\d\d$/.test(sample) || (sample === '' && /(^|_)(dob|date)$/.test(name))) {
    return 'date';
  }
  const isNumber = sample === '' || /^-?\d+(\.\d+)?$/.test(sample);
  return isNumber && soundsLikeMoney(name) ? 'money' : 'text';
}

/**
 * What a value can look like. The first one needs no filter.
 *
 * @param forPeople in a text people read, prices and dates need no filter either
 */
export function formatsOf(variable: Variable, all: readonly Variable[], forPeople = true): Format[] {
  const sample = variable.raw ?? variable.sample ?? '';
  const asItIs: Format = { filter: '', label: t('As it is'), example: forPeople ? (variable.sample ?? '') : sample };
  const date = (style: string, label: string): Format => ({ filter: `date: "${style}"`, label, example: dateExample(sample, style) });
  switch (kindOf(variable)) {
    case 'money': {
      const currency = currencyOf(variable.path, all);
      const numbers: Format[] = [
        { filter: 'round: 2', label: t('Number with 2 decimals'), example: sample && Number(sample).toFixed(2) },
        { filter: 'round', label: t('Whole number'), example: sample && Number(sample).toFixed(0) },
      ];
      if (forPeople) {
        return [{ ...asItIs, label: t('Price') }, ...numbers];
      }
      return [
        asItIs,
        { filter: currency ? `money: ${currency.path}` : 'money', label: t('Price'), example: moneyExample(sample, currency?.sample ?? null) },
        ...numbers,
      ];
    }
    case 'time':
      return forPeople
        ? [{ ...asItIs, label: t('Date and time') }, date('medium', t('Date')), date('long', t('Long date')), date('time', t('Time'))]
        : [asItIs, date('medium', t('Date')), date('long', t('Long date')), date('date and time', t('Date and time')), date('time', t('Time'))];
    case 'date':
      return forPeople ? [{ ...asItIs, label: t('Date') }, date('long', t('Long date'))] : [asItIs, date('medium', t('Date')), date('long', t('Long date'))];
    case 'number':
      return [asItIs, { filter: 'round', label: t('Whole number'), example: sample && Number(sample).toFixed(0) }];
    case 'list':
      if (variable.kind === 'record') {
        const filters = [['table', t('Table')], ['lines', t('One per line')]];
        return filters.map(([filter, label]) => ({ filter: `${filter}: "${variable.usual_columns ?? ''}"`, label, example: variable.sample ?? '' }));
      }
      return [
        ...(variable.usual_line ? [{ filter: `lines: "${variable.usual_line}"`, label: t('One per line'), example: variable.sample ?? '' }] : []),
        ...(variable.usual_columns ? [{ filter: `table: "${variable.usual_columns}"`, label: t('Table'), example: headingsOf(variable.usual_columns) }] : []),
        ...textColumns(variable).slice(0, 1).map((name) => ({ filter: `map: "${name}" | join: ", "`, label: withCommas(variable, name) })),
        { filter: 'size', label: t('Only how many there are'), short: t('how many') },
      ];
    case 'picture':
      return [{ filter: '', label: forPeople ? t('Picture') : t('As it is'), example: '' }];
    default:
      if (variable.kind === 'link' || /^https?:/.test(sample)) {
        const usual = variable.format ?? buttonFormat(t('Open'));
        const text = linkText(usual) ?? t('Open');
        const looks: Format[] = [
          { filter: buttonFormat(text), label: t('Button') },
          { filter: linkFormat(text), label: t('Link in the text') },
        ];
        // An unsubscribe link is no button unless somebody wants it
        const sorted = kindOfLink(usual) === 'link' ? looks.reverse() : looks;
        return forPeople ? [...sorted, { ...asItIs, label: t('Web address') }] : [asItIs, sorted[0]];
      }
      return [
        asItIs,
        { filter: 'capitalize', label: t('First letter large'), example: sample && sample.charAt(0).toUpperCase() + sample.slice(1).toLowerCase() },
        { filter: 'upcase', label: t('Capital letters'), example: sample.toUpperCase() },
        { filter: 'downcase', label: t('Small letters'), example: sample.toLowerCase() },
      ];
  }
}

/**
 * What people expect in an email: a price, a date, a line per product, a button instead of a web address.
 *
 * @param isLong a subject has no place for a link
 */
export function usualFormat(variable: Variable, all: readonly Variable[], isLong = true): string {
  const { filter } = formatsOf(variable, all)[0];
  return !isLong && linkText(filter) !== null ? '' : filter;
}

/** "Date" for {{ trigger.created_at | date: "medium" }}; filters nobody offers stay as they are. */
export function formatLabel(format: string, variable: Variable | undefined, all: readonly Variable[]): string {
  if (format === '') {
    return '';
  }
  const text = linkText(format);
  if (text !== null) {
    return `${kindOfLink(format) === 'button' ? t('Button') : t('Link')} “${text}”`;
  }
  const known = variable && formatsOf(variable, all).find((f) => isSameFormat(f.filter, format));
  if (known) {
    // Every price reads like a price, that's not worth a word
    return known.filter === '' ? '' : (known.short ?? known.label);
  }
  // Columns, fields and dates of your own
  const joined = /^map: *["'](\w+)["'] *\| *join: *["'], *["']$/.exec(format)?.[1];
  return /^table\b/.test(format) ? t('Table') : /^lines\b/.test(format) ? t('One per line') : joined && variable ? withCommas(variable, joined) : /^date\b/.test(format) ? t('Other date format') : t('own format');
}

/** The columns of a table, or null when it isn't one. */
export function columnsOf(format: string): Column[] | null {
  const text = /^table: *(?:"([^"]*)"|'([^']*)')$/.exec(format);
  return (
    text &&
    (text[1] ?? text[2])
      .split(',')
      .map((column) => [column.split(':')[0].trim(), column.split(':').slice(1).join(':').trim()])
      .filter(([name]) => name !== '')
      .map(([name, heading]) => ({ name, heading }))
  );
}

export function tableOf(columns: Column[]): string {
  return `table: "${columns.map(({ name, heading }) => (heading === '' ? name : `${name}: ${heading}`)).join(', ')}"`;
}

/** What a column is called, as a heading: without the characters that separate columns. */
export function headingOf(text: string): string {
  return text.replace(/[\s,:"'{}|]+/g, ' ').trim();
}

const buttonFormat = (text: string): string => linkFormat(text, 'button');

/** A button, or words in a line that can be clicked */
export const linkFormat = (text: string, kind: 'button' | 'link' = 'link'): string => `${kind}: "${text.replace(/["{}|]/g, '')}"`;

export const kindOfLink = (format: string): 'button' | 'link' => (format.startsWith('link') ? 'link' : 'button');

/** What the button or link says, null = it's neither */
export function linkText(format: string): string | null {
  return /^(?:button|link)\s*:\s*(?:"([^"]*)"|'([^']*)')$/.exec(format)?.slice(1).find((text) => text !== undefined) ?? null;
}

/** @param forPeople then a price needs no filter, so one with "money" is the same */
export function isSameFormat(a: string, b: string, forPeople = true): boolean {
  // "money" was the price before prices needed no filter, "number: 2" and others are what older templates used
  const plain = (text: string): string =>
    text
      .replace(/'/g, '"')
      .replace(/\s*([|:,])\s*/g, '$1')
      .trim()
      .replace(/^number(:2)?$/, 'round:2')
      .replace(/^(upper|lower|count|pluck)(?=$|:)/, (name) => ({ upper: 'upcase', lower: 'downcase', count: 'size', pluck: 'map' })[name] ?? name);
  const needsNoFilter = (text: string): boolean => /^(money\b.*|date:"date and time"|)$/.test(plain(text));
  const isBoth = (kind: RegExp): boolean => kind.test(a) && kind.test(b);
  return plain(a) === plain(b) || isBoth(/^money\b/) || isBoth(/^button\b/) || isBoth(/^link\b/) || (forPeople && needsNoFilter(a) && needsNoFilter(b));
}

/** "Name, SKU, Quantity" for "name: Name, sku: SKU, qty: Quantity" */
function headingsOf(columns: string): string {
  return columns.split(',').map((column) => column.slice(column.indexOf(':') + 1).trim()).join(', ');
}

export function parseChip(raw: string): Chip | null {
  const inner = /^\{\{\s*([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_-]+)*)\s*((?:\|[^}]*)?)\}\}$/.exec(raw.trim());
  if (!inner) {
    return null;
  }
  const filters = (inner[2].match(/\|(?:"[^"]*"|'[^']*'|[^|"'])*/g) ?? []).map((f) => f.slice(1).trim());
  const last = /^default\s*:\s*(?:"([^"]*)"|'([^']*)')$/.exec(filters[filters.length - 1] ?? '');
  return { path: inner[1], format: (last ? filters.slice(0, -1) : filters).join(' | '), fallback: last ? (last[1] ?? last[2] ?? '') : '' };
}

export function writeChip({ path, format, fallback }: Chip): string {
  // A text in quotes can't contain the same quotes, and braces would end the value
  const clean = fallback.replace(/[{}|]/g, '');
  const quote = clean.includes('"') ? "'" : '"';
  const text = quote === "'" ? clean.replace(/'/g, '’') : clean;
  return `{{ ${[path, format, text === '' ? '' : `default: ${quote}${text}${quote}`].filter(Boolean).join(' | ')} }}`;
}

function currencyOf(path: string, all: readonly Variable[]): Variable | undefined {
  const name = path.split('.').pop() ?? '';
  // Results of other steps know their own currency
  const root = path.startsWith('steps.') ? path.slice(0, path.lastIndexOf('.')) : 'trigger';
  const candidates = name.startsWith('base_')
    ? ['base_currency_code']
    : ['order_currency_code', 'quote_currency_code', 'store_currency_code', 'currency'];
  return candidates.map((code) => all.find((v) => v.path === `${root}.${code}`)).find(Boolean);
}

/** The columns someone would want to read out: names first, numbers never. */
function textColumns(variable: Variable): string[] {
  const columns = variable.columns ?? Object.keys(variable.column_labels ?? {});
  const wanted = ['name', 'title', 'increment_id', 'sku', 'email', 'customer_email', 'identifier', 'code'].filter((c) => columns.includes(c));
  return wanted.length > 0 ? wanted : columns.slice(0, 1);
}

export function columnLabel(variable: Variable, name: string): string {
  return variable.column_labels?.[name] ?? variableLabel(name);
}

const withCommas = (variable: Variable, name: string): string => `${columnLabel(variable, name)}, ${t('separated by commas')}`;

export function moneyExample(sample: string, currency: string | null): string {
  if (sample === '') {
    return '';
  }
  try {
    return new Intl.NumberFormat(shop.locale, { style: 'currency', currency: currency || shop.currency }).format(Number(sample));
  } catch {
    return Number(sample).toFixed(2);
  }
}

export function dateExample(sample: string, style: string): string {
  const isDay = /^\d{4}-\d\d-\d\d$/.test(sample);
  const date = new Date(isDay ? `${sample}T00:00:00Z` : `${sample.replace(' ', 'T')}${/(Z|[+-]\d\d:?\d\d)$/.test(sample) ? '' : 'Z'}`);
  if (sample === '' || Number.isNaN(date.getTime())) {
    return '';
  }
  const options: Intl.DateTimeFormatOptions = {
    timeZone: isDay ? 'UTC' : shop.timezone,
    ...(style === 'time' ? { timeStyle: 'short' } : { dateStyle: style === 'long' ? 'long' : 'medium' }),
    ...(style === 'date and time' ? { timeStyle: 'short' } : {}),
  };
  try {
    return new Intl.DateTimeFormat(shop.locale, options).format(date);
  } catch {
    return '';
  }
}
