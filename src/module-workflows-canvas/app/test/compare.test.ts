/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { changeRows, compare, difference, isSameWorkflow } from '../src/flow/compare';
import { definitionOf, docFrom, type Doc } from '../src/flow/doc';
import { START } from '../src/flow/flow';
import type { Definition, StepNode, WorkflowMeta } from '../src/types';
import { makeConfig } from './support';

const config = makeConfig({ actions: { a: { label: 'A', group: 'G' } } });
const doc = (steps: Record<string, StepNode>, more: Partial<WorkflowMeta> = {}): Doc =>
  docFrom(config, { ...(config.workflow as WorkflowMeta), definition: { schema: 1, entry: Object.keys(steps)[0], steps } as Definition, ...more });
const act = (config_: Record<string, unknown>, next: string | null = null): StepNode => ({ type: 'action', action: 'a', config: config_, next });

describe('comparing two workflows', () => {
  it('marks only the words that changed', () => {
    expect(difference('Order Total is more than $1,000.00 and Country is Germany', 'Order Total is more than $1,500.00 and Country is Germany')).toEqual({ start: 'Order Total is more than ', from: '$1,000.00 ', to: '$1,500.00 ', end: 'and Country is Germany' });
    expect(difference('Hello', 'Good morning')).toEqual({ start: '', from: 'Hello', to: 'Good morning', end: '' });
    expect(difference('a b', 'a b c')).toEqual({ start: '', from: 'a b', to: 'a b c', end: '' });
    expect(difference('is new or old', 'is new or used or old')).toMatchObject({ from: '', to: 'used or ' });
  });

  it('sees another number in the start', () => {
    const cart = { event: 'cart.abandoned', entity: 'quote', label: 'Cart Abandoned', group: 'Cart', fields: [{ name: 'hours', label: 'Hours', type: 'integer', placeholder: '4' }], summary: 'Cart left for {hours} hours' };
    const at = (hours?: number): Doc => ({ ...doc({ s1: act({}) }, { triggerRef: 'cart.abandoned' }), startConfig: hours === undefined ? {} : { hours } });
    expect(changeRows(at(), at(3), { ...config, triggers: [cart] })).toEqual([{ id: START, kind: 'changed', title: 'Start', details: [{ label: 'Hours', from: '4', to: '3' }] }]);
    expect(isSameWorkflow(at(3), at(5))).toBe(false);
    expect(definitionOf(at(3)).trigger_config).toEqual({ hours: 3 });
    expect('trigger_config' in definitionOf(at())).toBe(false);
  });

  it('finds new, changed and removed steps', () => {
    const from = doc({ mail: act({ to: 'x' }, 'note'), note: act({ text: 'a' }) });
    const to = doc({ mail: act({ to: 'y' }, 'wait'), wait: { type: 'delay', config: { duration: 'P2D' }, next: null } });
    expect(compare(from, to)).toEqual({ added: ['wait'], changed: ['mail'], removed: ['note'] });
  });

  it('ignores order of settings, empty settings, number types and moved lines', () => {
    const from = doc({ one: act({ a: 5, b: 'x', c: '' }, 'two'), two: act({}) });
    const to = doc({ one: act({ b: 'x', a: '5' }), two: act({}, 'one') });
    expect(compare(from, to)).toEqual({ added: [], changed: [], removed: [] });
  });

  it('counts the trigger and its conditions as the start', () => {
    const steps = { one: act({}) };
    expect(compare(doc(steps), doc(steps, { triggerRef: 'other' })).changed).toEqual([START]);
    expect(compare(doc(steps, { conditionsSerialized: '{"a":1,"b":2}' }), doc(steps, { conditionsSerialized: '{"b":2,"a":1}' })).changed).toEqual([]);
    expect(compare(doc(steps), doc(steps, { conditionsSerialized: '{"a":1}' })).changed).toEqual([START]);
  });
});
