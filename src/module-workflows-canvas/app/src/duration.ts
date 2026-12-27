/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { plural, t } from './i18n';

export type DurationUnit = 'minutes' | 'hours' | 'days';

export interface DurationParts {
  amount: number;
  unit: DurationUnit;
}

/** Stored is an ISO-8601 duration, which the server checks. */
const PATTERNS: Record<DurationUnit, string> = {
  minutes: 'PT%dM',
  hours: 'PT%dH',
  days: 'P%dD',
};

/** The labels are only known once the phrases are there. */
export function durationUnits(amount: unknown = ''): { value: DurationUnit; label: string }[] {
  const one = Number(amount) === 1;
  return [
    { value: 'minutes', label: one ? t('minute') : t('minutes') },
    { value: 'hours', label: one ? t('hour') : t('hours') },
    { value: 'days', label: one ? t('day') : t('days') },
  ];
}

/** "1 day", "3 days" */
export function timeSpan(count: number, unit: string): string {
  switch (unit.toLowerCase().replace(/s$/, '')) {
    case 'second':
      return plural(count, t('1 second'), t('%1 seconds'));
    case 'minute':
      return plural(count, t('1 minute'), t('%1 minutes'));
    case 'hour':
      return plural(count, t('1 hour'), t('%1 hours'));
    case 'day':
      return plural(count, t('1 day'), t('%1 days'));
    case 'week':
      return plural(count, t('1 week'), t('%1 weeks'));
    case 'month':
      return plural(count, t('1 month'), t('%1 months'));
    default:
      return plural(count, t('1 year'), t('%1 years'));
  }
}

/**
 * The number and the unit for the two fields, also for older notations: "P2W"
 * is 14 days and "P1DT12H" is 36 hours. What is stored only changes when
 * somebody changes it. Null for nothing, and for months, which aren't all as long.
 */
export function splitDuration(value: unknown): DurationParts | null {
  const parts = typeof value === 'string' ? /^P(?=.)(?:(\d+)W)?(?:(\d+)D)?(?:T(?=.)(?:(\d+)H)?(?:(\d+)M)?)?$/.exec(value) : null;
  if (!parts) {
    return null;
  }
  const [weeks, more, hours, minutes] = parts.slice(1).map((n) => Number(n) || 0);
  const days = weeks * 7 + more;
  if (minutes > 0) {
    return { amount: (days * 24 + hours) * 60 + minutes, unit: 'minutes' };
  }
  return hours > 0 ? { amount: days * 24 + hours, unit: 'hours' } : { amount: days, unit: 'days' };
}

/** Null for a number that isn't finished yet. Then what is stored stays. */
export function composeDuration(amount: unknown, unit: unknown): string | null {
  const raw = String(amount ?? '').trim();
  if (!/^\d+$/.test(raw)) {
    return null;
  }
  const n = Number.parseInt(raw, 10);
  if (n < 1) {
    return null;
  }
  if (typeof unit !== 'string' || !Object.prototype.hasOwnProperty.call(PATTERNS, unit)) {
    return null;
  }
  return PATTERNS[unit as DurationUnit].replace('%d', String(n));
}

const ISO_DURATION = /^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/;

/** Same Monday and non-leap year as the shop's WaitLimit. The wake-up clock is separate. */
export function declaredSeconds(iso: string, business = false): number {
  const match = ISO_DURATION.exec(iso);
  if (!match) return 0;
  const [years, months, weeks, days, hours, minutes, seconds] = match.slice(1).map((part) => Number(part) || 0);
  const end = new Date(Date.UTC(2001 + years, months, 1));
  let count = days + 7 * weeks;
  if (business && count > 0) {
    // When the calendar part ends on a weekend, the next Monday is the first working day.
    const weekday = end.getUTCDay() || 7;
    if (weekday > 5) {
      end.setUTCDate(end.getUTCDate() + 8 - weekday);
      count--;
    }
    const rest = count % 5;
    count = Math.floor(count / 5) * 7 + rest + (end.getUTCDay() + rest > 5 ? 2 : 0);
  }
  return (end.getTime() - Date.UTC(2001, 0, 1)) / 1000 + count * 86400 + hours * 3600 + minutes * 60 + seconds;
}

/** Approximate ISO-8601 duration humanizer (mirrors the server's coarse form). */
export function humanizeDuration(iso: string): string {
  const m = ISO_DURATION.exec(iso);
  if (!m) {
    return iso || t('a while');
  }
  const parts = ['year', 'month', 'week', 'day', 'hour', 'minute', 'second'].flatMap((unit, i) => (m[i + 1] ? [timeSpan(Number(m[i + 1]), unit)] : []));
  return parts.length ? parts.join(' ') : t('a moment');
}

/** Whether the first time is over before the second. False where one of them isn't known. */
export function isShorter(iso: unknown, than: unknown): boolean {
  const minutes = (value: unknown): number => {
    const parts = splitDuration(value);
    return parts ? parts.amount * { minutes: 1, hours: 60, days: 1440 }[parts.unit] : NaN;
  };
  return minutes(iso) < minutes(than);
}

/** The highest number that fits into this many days. */
export function longest(unit: DurationUnit, days: number, workingDays = false): number {
  // Working days: 5 of 7. Hours and minutes count around the clock.
  return Math.max(1, Math.floor({ minutes: days * 1440, hours: days * 24, days: workingDays ? (days * 5) / 7 : days }[unit]));
}

/** Also for months and years, which the two fields can't show. */
export function isTooLong(iso: string, days: number, workingDays = false): boolean {
  const parts = splitDuration(iso);
  if (parts) {
    return parts.amount > longest(parts.unit, days, workingDays);
  }
  const [, years = 0, months = 0, more = 0] = (/^P(?:(\d+)Y)?(?:(\d+)M)?(?:\d+W)?(?:(\d+)D)?/.exec(iso) ?? []).map((n) => Number(n) || 0);
  return years * 365 + months * 30 + more > days;
}

const SIZES: Array<[number, string]> = [[86400, 'day'], [3600, 'hour'], [60, 'minute'], [1, 'second']];

/** "12 seconds" or "2 days". Less than a second isn't worth a word, and the shop stores no fractions. */
export function roughDuration(ms: number | null): string {
  const seconds = Math.round((ms ?? 0) / 1000);
  const [size, unit] = SIZES.find(([length]) => seconds >= length) ?? [0, ''];
  return size === 0 ? '' : timeSpan(Math.round(seconds / size), unit);
}

/** The server's `config.at` grammar (Definition::assertDelayExtras). */
const TIME_OF_DAY_PATTERN = /^([01]\d|2[0-3]):[0-5]\d$/;

export function isValidTimeOfDay(value: unknown): boolean {
  return typeof value === 'string' && TIME_OF_DAY_PATTERN.test(value);
}
