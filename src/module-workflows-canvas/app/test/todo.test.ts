/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { compare, detailsOf } from '../src/flow/compare';
import { docFrom, type Doc } from '../src/flow/doc';
import { NOWHERE, type Issue } from '../src/flow/issues';
import { START } from '../src/flow/flow';
import { addPoints } from '../src/flow/todo';
import type { MountConfig, StepNode } from '../src/types';
import { action, makeConfig } from './support';

const config = makeConfig({
  actions: { coupon: { label: 'Create Coupon', group: 'Marketing' }, mail: { label: 'Send Email', group: 'Notify' } },
  actionsMeta: [
    action({ code: 'coupon', label: 'Create Coupon', configForm: [{ name: 'rule', label: 'Price rule', type: 'text', required: true }] }),
    action({ code: 'mail', label: 'Send Email', configForm: [{ name: 'subject', label: 'Subject', type: 'text' }, { name: 'copy', label: 'Send me a copy', type: 'boolean' }] }),
  ],
});
const docOf = (rule: string, mail: Record<string, unknown> = {}): Doc =>
  docFrom(config, {
    ...(config.workflow as NonNullable<MountConfig['workflow']>),
    definition: { schema: 3, entry: 's1', steps: { s1: { type: 'action', action: 'coupon', config: { rule }, next: 's2' }, s2: { type: 'action', action: 'mail', config: mail, next: null } as StepNode } },
  });
const titleOf = (id: string): string => (id === 's1' ? 'Create Coupon' : 'Send Email');

describe('open points of the AI', () => {
  const rule = 'Choose "Price rule": nothing is clearly called "Gold".';
  const missing: Issue = { step: 's1', field: 'rule', text: 'Choose: Price rule', atField: 'Please choose.', blocking: true };

  it('says more about a missing field, until it is filled in', () => {
    expect(addPoints([missing], [rule], docOf(''), config, titleOf)).toEqual([{ step: 's1', field: 'rule', text: rule, blocking: true }]);
    expect(addPoints([], [rule], docOf('7'), config, titleOf)).toEqual([]);
  });

  it('belongs to the step it starts with', () => {
    const text = `Step "${titleOf('s2')}": is anna@example.com right for this shop?`;
    expect(addPoints([], [text], docOf('7'), config, titleOf)).toEqual([{ step: 's2', text: 'Is anna@example.com right for this shop?', blocking: false, todo: text }]);
  });

  it('finds the step by the words, or is about the whole workflow', () => {
    const at = (text: string): string | null | undefined => addPoints([], [text], docOf('7'), config, titleOf)[0]?.step;
    expect(at('Check the subject.')).toBe('s2');
    expect(at('Send Email needs a password or key under Subject. Only you can choose it.')).toBe('s2');
    expect(at('Decide how long the coupon is valid.')).toBe('s1');
    expect(at('Decide whether a coupon or an email is better.')).toBe(NOWHERE);
    expect(at('Ask your team first.')).toBe(NOWHERE);
  });
});

describe('what a suggestion changes', () => {
  it('names the settings, old and new', () => {
    const [from, to] = [docOf('7', { subject: 'Hello' }), docOf('7', { subject: 'Reminder: {{ trigger.name }}', copy: '1' })];
    expect(compare(from, to).changed).toEqual(['s2']);
    expect(detailsOf(from, to, 's2', config)).toEqual([
      { label: 'Subject', from: 'Hello', to: 'Reminder: [Name]' },
      { label: 'Send me a copy', from: 'No', to: 'Yes' },
    ]);
  });

  it('describes everything else in a sentence', () => {
    const from = docOf('7');
    const to = { ...from, meta: { ...from.meta, triggerType: 'manual' } };
    expect(detailsOf(from, to, START, config)[0]).toMatchObject({ label: '', to: expect.stringContaining('When you start it yourself') });
  });
});
