/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { beforeEach, describe, expect, it } from 'vitest';
import { kindOfDate } from '../src/components/conditions/DateValue';
import { metaOfValue } from '../src/components/conditions/valueMeta';
import { addConditionLabels, conditionValue, resetConditionLabels } from '../src/conditionLabels';
import type { NodeMeta } from '../src/conditionTree';
import type { Variable } from '../src/flow/variables';

const words = (...list: string[]): Array<{ value: string; label: string }> => list.map((value) => ({ value, label: `(${value})` }));
const any: NodeMeta = {
  type: 'CompareValue', kind: 'trigger_data', label: 'Any other value', input_type: 'string', value_element: 'text', compares_variable: true,
  operators: words('==', '>', '{}', '()'), operators_by_kind: { choice: words('==', '()'), money: words('==', '>'), list: words('{}') },
};
const select = (label: string, ...options: string[]) => ({ label, input_type: 'select', value_element: 'select', operators: [], value_options: words(...options) });
const order: NodeMeta = { type: 'Order', kind: 'leaf', label: 'Order', attributes: { status: select('Status', 'pending', 'closed'), shipping_country: select('Country', 'DE', 'AT') } };
const value = (path: string, kind: string | undefined, raw: string | null = null, more: Partial<Variable> = {}): Variable => ({ path, label: path, group: '', common: true, type: 'text', sample: null, kind, raw, ...more });
const meta = (v: Variable): [string[], string[]] => {
  const found = metaOfValue(v.path, v, any, [order]);
  return [(found?.operators ?? []).map((o) => o.value), (found?.value_options ?? []).map((o) => o.value)];
};

describe('comparing any value of the workflow', () => {
  beforeEach(resetConditionLabels);

  it('offers the comparisons that make sense, and choices instead of typing', () => {
    expect(meta(value('trigger.status', 'choice', 'closed'))).toEqual([['==', '()'], ['pending', 'closed']]);
    expect(meta(value('trigger.grand_total', 'money'))).toEqual([['==', '>'], []]);
    expect(meta(value('steps.a.found', 'yesno'))[1]).toEqual(['1', '0']);
    expect(meta(value('trigger.items', undefined, null, { type: 'list' }))[0]).toEqual(['{}']);
    // Countries are the same everywhere
    expect(meta(value('steps.a.first.country_id', 'country', 'AT'))[1]).toEqual(['DE', 'AT']);
  });

  it('takes no choices that belong to something else', () => {
    expect(meta(value('steps.a.first.status', 'choice', '1'))[1]).toEqual([]);
    expect(meta(value('trigger.status', 'choice', '1'))[1]).toEqual([]);
    expect(meta(value('trigger.note', undefined))[0]).toEqual(['==', '>', '{}', '()']);
  });

  it('shows the name of a choice on the card, not its code', () => {
    addConditionLabels('', order);
    expect(conditionValue('', 'CompareValue', 'trigger.shipping_country', 'DE')).toBe('(DE)');
    expect(conditionValue('', 'CompareValue', 'steps.a.first.status', 'closed')).toBe('closed');
  });

  it('knows how a date was written', () => {
    expect(['-30 days', '+ 1 week', '-2 hours', '2026-01-31', '', 'today', '{{ trigger.created_at }}'].map(kindOfDate)).toEqual(['-day', '+week', '-hour', 'date', '-day', 'other', 'other']);
  });
});
