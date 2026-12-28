/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { afterEach, describe, expect, it } from 'vitest';
import { setNumberStyle } from '../src/numbers';
import { criteriaOf, initialRule, presets, problem, segmentProblem, shownRules, type Rule } from '../src/flow/segmentRules';
import { makeConfig } from './support';

const complete = (rule: Rule): boolean => problem(rule) === null;

afterEach(() => setNumberStyle(undefined, undefined));

describe('customer segment criteria', () => {
  it('reads amounts the way the person writes them, also when a saved segment is copied', () => {
    const sent = (value: string): string => JSON.parse(criteriaOf({ websiteId: 1, name: '', match: 'all', rules: [{ field: 'spent', operator: 'gte', value }] }, false)).rules[0].value;
    expect(['1,500', '1,500.50', '1.5'].map(sent)).toEqual(['1500', '1500.50', '1.5']);
    setNumberStyle({ locale: 'de-DE', decimal: ',', group: '.' }, undefined);
    expect(['1.500', '1.500,50', '350,5'].map(sent)).toEqual(['1500', '1500.50', '350.5']);
    const [copied] = shownRules([{ field: 'spent', operator: 'gte', value: '350.125' }]);
    expect([copied.value, sent(copied.value)]).toEqual(['350,125', '350.125']);
    expect(complete({ ...initialRule('spent'), value: '12 pieces' })).toBe(false);
  });

  it('flags a missing or out-of-scope segment when the website changes', () => {
    const config = makeConfig({ segments: { options: [{ value: 'sg1', label: 'Main store', websiteId: 1 }], update: () => {}, retry: () => {} } });
    expect(segmentProblem('sg1', config)).toBeNull();
    expect(segmentProblem('sg2', config)).toContain('unavailable');
    expect(segmentProblem('sg1', { ...config, workflow: { ...config.workflow!, websiteIds: [2] } })).toContain('websites');
  });

  it('lets a merchant preview any of the examples immediately', () => {
    for (const { field } of presets()) expect(complete(initialRule(field))).toBe(true);
  });

  it('previews normalized shop currency amounts without sending the segment name', () => {
    const rules = [{ ...initialRule('spent'), value: '811,1250' }];
    const segment = { websiteId: 3, name: ' Important buyers ', match: 'all' as const, rules };
    expect(complete(rules[0])).toBe(true);
    expect(JSON.parse(criteriaOf(segment, false))).toEqual({
      websiteId: 3, match: 'all', rules: [{ field: 'spent', operator: 'gte', value: '811.1250' }],
    });
    expect(JSON.parse(criteriaOf(segment, true)).name).toBe('Important buyers');
  });

  it('waits for complete rules and keeps zero-order accounts distinct from inactive buyers', () => {
    expect(complete(initialRule('country'))).toBe(false);
    expect(complete({ ...initialRule('orders'), value: '0' })).toBe(true);
    expect(complete({ ...initialRule('orders'), value: '2.5' })).toBe(false);
    expect(complete({ ...initialRule('last_order'), value: '0' })).toBe(false);
    expect(complete({ ...initialRule('last_order'), operator: 'never', value: '' })).toBe(true);
  });
});
