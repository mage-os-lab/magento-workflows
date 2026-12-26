/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { fromTemplate } from '../src/flow/files';
import { answerError, questionsOf } from '../src/flow/template';
import type { ConfigField, TemplateSetup } from '../src/types';
import { action, makeConfig } from './support';

const question: ConfigField = { name: 'group', label: 'VIP group', type: 'select', required: true, options_search: { source: 'customer_groups' } };
const config = makeConfig({
  actionsMeta: [action({ code: 'customer.assign_group', configForm: [{ name: 'group_id', label: 'New group', type: 'select', options: [{ value: '1', label: 'General' }] }] })],
});
const template = (value: string): TemplateSetup => ({
  code: 'vip',
  version: '1.0.0',
  title: 'VIP',
  description: '',
  questions: [question],
  workflow: { definition: { schema: 5, entry: 's1', steps: { s1: { type: 'action', action: 'customer.assign_group', config: { group_id: value }, next: null } } } },
});

describe('questions of a template', () => {
  it('offers what the step offers that gets the answer', () => {
    expect(questionsOf(template('%param.group%'), config)[0]).toMatchObject({ options: [{ value: '1', label: 'General' }], options_search: undefined });
  });

  it('keeps the search when no step takes the answer as it is', () => {
    expect(questionsOf(template('2'), config)).toEqual([question]);
  });

  it('wants an answer to required questions only', () => {
    expect(answerError(question, ' ', config)).toBe('Please fill this in.');
    expect(answerError(question, '1', config)).toBeNull();
    expect(answerError({ ...question, required: false }, '', config)).toBeNull();
  });

  it('wants numbers the template can use', () => {
    const days: ConfigField = { name: 'days', label: 'Days', type: 'number', min: 1, max: 30, required: true };
    expect(answerError(days, '0', config)).toBe('Enter a number of 1 or more.');
    expect(answerError(days, '31', config)).toBe('Enter a number of 30 or less.');
    expect(answerError(days, '7', config)).toBeNull();
  });

  it('needs a key even when this person may not choose one', () => {
    const key: ConfigField = { name: 'key', label: 'Key', type: 'secret', required: true };
    const without = { ...config, grants: { ...config.grants, secrets: false } };
    expect(answerError(key, '', config)).toBe('Please fill this in.');
    expect(answerError(key, '', without)).toBe('Please ask somebody with this permission to use the template.');
    expect(answerError({ ...key, required: false }, '', without)).toBeNull();
  });

  it('wants addresses that can be right', () => {
    const wrong = (type: ConfigField['type'], answer: string): string | null => answerError({ name: 'to', label: 'To', type, required: true }, answer, config);
    expect(wrong('email', 'jane@example.com, bob@example.com')).toBeNull();
    expect(wrong('email', 'jane@example.com, bob')).toBe('This isn’t an email address.');
    expect(wrong('url', 'https://example.com/hook?a=1')).toBeNull();
    expect(wrong('url', 'example.com/hook')).toBe('Enter a whole address, such as https://example.com/orders.');
  });

  it('leaves a field empty when there is no key yet', () => {
    const setting = (answer: string): unknown =>
      (fromTemplate(template('Bearer {{ secrets.%param.key% }}'), { key: answer }, config)?.graph.nodes[0].data.step.config as Record<string, unknown>).group_id;
    expect(setting('erp')).toBe('Bearer {{ secrets.erp }}');
    expect(setting('')).toBe('Bearer ');
  });
});
