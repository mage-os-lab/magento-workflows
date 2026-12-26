/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { durationUnits, composeDuration, humanizeDuration, isTooLong, roughDuration, splitDuration, timeSpan } from '../src/duration';

describe('splitDuration / composeDuration round-trip', () => {
  it('splits the three offered units', () => {
    expect(splitDuration('PT30M')).toEqual({ amount: 30, unit: 'minutes' });
    expect(splitDuration('PT2H')).toEqual({ amount: 2, unit: 'hours' });
    expect(splitDuration('P3D')).toEqual({ amount: 3, unit: 'days' });
    expect(splitDuration('P14D')).toEqual({ amount: 14, unit: 'days' });
  });

  it('composes back to the exact same string (composite -> ISO -> composite)', () => {
    for (const iso of ['PT1M', 'PT45M', 'PT1H', 'PT36H', 'P1D', 'P7D']) {
      const parts = splitDuration(iso);
      expect(parts).not.toBeNull();
      expect(composeDuration(parts!.amount, parts!.unit)).toBe(iso);
    }
  });

  it('offers minutes/hours/days, in the install form order', () => {
    expect(durationUnits().map((u) => u.value)).toEqual(['minutes', 'hours', 'days']);
  });
});

describe('older notations', () => {
  it.each([
    ['P2W', 14, 'days'],
    ['P1W2D', 9, 'days'],
    ['P1DT12H', 36, 'hours'],
    ['PT1H30M', 90, 'minutes'],
  ])('%s', (iso, amount, unit) => {
    expect(splitDuration(iso)).toEqual({ amount, unit });
  });

  it.each([undefined, null, 90, '', 'P', 'PT', 'P1DT', 'P1M', 'PT5S', '3 days'])('has no number and unit for %s', (value) => {
    expect(splitDuration(value)).toBeNull();
  });

  it('knows when they are too long', () => {
    expect(['P2W', 'P1M', 'P1Y', 'P13DT23H'].map((iso) => isTooLong(iso, 13))).toEqual([true, true, true, true]);
    expect(['P1W', 'P1M', 'P12DT23H'].map((iso) => isTooLong(iso, 30))).toEqual([false, false, false]);
  });
});

describe('composeDuration', () => {
  it('returns null for a half-typed or non-positive amount (never blanks a value)', () => {
    expect(composeDuration('', 'hours')).toBeNull();
    expect(composeDuration('-', 'hours')).toBeNull();
    expect(composeDuration('1.5', 'hours')).toBeNull();
    expect(composeDuration('0', 'hours')).toBeNull();
    expect(composeDuration('-2', 'days')).toBeNull();
  });

  it('returns null for a unit the composite does not offer', () => {
    expect(composeDuration(2, 'weeks')).toBeNull();
    expect(composeDuration(2, '')).toBeNull();
    expect(composeDuration(2, undefined)).toBeNull();
  });

  it('accepts a numeric amount and trims a padded one', () => {
    expect(composeDuration(2, 'hours')).toBe('PT2H');
    expect(composeDuration(' 15 ', 'minutes')).toBe('PT15M');
  });
});

describe('one and many', () => {
  it('has words for both', () => {
    expect(['second', 'minutes', 'hour', 'DAYS', 'week', 'month', 'years'].map((unit) => timeSpan(1, unit))).toEqual(['1 second', '1 minute', '1 hour', '1 day', '1 week', '1 month', '1 year']);
    expect(['second', 'minutes', 'hour', 'DAYS', 'week', 'month', 'years'].map((unit) => timeSpan(3, unit))).toEqual(['3 seconds', '3 minutes', '3 hours', '3 days', '3 weeks', '3 months', '3 years']);
    expect(humanizeDuration('P1DT12H')).toBe('1 day 12 hours');
    expect(humanizeDuration('P2W')).toBe('2 weeks');
    expect(humanizeDuration('P1M')).toBe('1 month');
    expect(humanizeDuration('PT1M')).toBe('1 minute');
    expect(humanizeDuration('')).toBe('a while');
  });

  it('names the units to fit the number', () => {
    expect(durationUnits('1').map((u) => u.label)).toEqual(['minute', 'hour', 'day']);
    expect(durationUnits('2').map((u) => u.label)).toEqual(['minutes', 'hours', 'days']);
  });
});

describe('how long a step took', () => {
  it.each([
    [null, ''],
    [0, ''],
    [1000, '1 second'],
    [125000, '2 minutes'],
    [86400000, '1 day'],
  ])('%s ms', (ms, text) => {
    expect(roughDuration(ms)).toBe(text);
  });
});
