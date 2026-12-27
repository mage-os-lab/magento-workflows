/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { pathsIn, references } from '../src/flow/references';
import { similarValues, unknownText, unknownValues } from '../src/flow/unknown';
import type { Variable } from '../src/flow/variables';
import type { WorkflowMeta } from '../src/types';

describe('values in a text', () => {
  it.each([
    ['Hi {{ trigger.name }}, {{trigger.email|default:"you"}}', ['trigger.name', 'trigger.email']],
    ['{{ trigger.total | money: trigger.currency }}', ['trigger.total', 'trigger.currency']],
    ['{% if steps.s1.count > 0 and trigger.vip %}{{ "trigger.x" }}{% elsif item.sku == "a.b" %}{% endif %}', ['steps.s1.count', 'trigger.vip', 'item.sku']],
    ['Total {{ order.total | round }} for {{name}} {{ forloop.index }} {% if x.y %}{% endif %}', ['order.total', 'name']],
    ['{{var order.increment_id}} {{trans "Hello %name" name=$x}} item.sku', []],
  ])('%s', (text, paths) => {
    expect(pathsIn(text)).toEqual(paths);
  });

  it('reads a plain loop item only as a value and respects local names', () => {
    expect(references({ config: { comment: 'item' } })).toEqual([]);
    expect(pathsIn('{{ item }} {% if item %}{{ item | default: "item" }}{% endif %}')).toEqual(['item', 'item', 'item']);
    expect(pathsIn('{% for item in trigger.tags %}{{ item }}{% endfor %}{{ item }}')).toEqual(['trigger.tags', 'item']);
    expect(unknownValues(['item', 'order'], [], [])).toEqual(['order']);
  });

  it('leaves out what a {% for %} defines itself, but only inside of it', () => {
    expect(pathsIn('{% for item in trigger.items limit: 5 %}{{ item.sku }} {{ trigger.name }}{% endfor %}')).toEqual(['trigger.items', 'trigger.name']);
    expect(pathsIn('{% for item in trigger.items %}{% for x in item.parts %}{{ x.y }}{{ item.sku }}{% endfor %}{% endfor %}{{ item.sku }}')).toEqual(['trigger.items', 'item.sku']);
    expect(pathsIn('{%- for loop in steps.s1.items -%}{{- loop.name -}}{%- endfor -%}')).toEqual(['steps.s1.items']);
  });
});

describe('values a step uses', () => {
  it('finds them in settings, conditions, paths and loops', () => {
    const conditions = JSON.stringify({ type: 'All', conditions: [{ type: 'CompareValue', attribute: 'steps.s1.count', operator: '==', value: '{{ trigger.qty }}' }] });
    expect(references({ config: { list: 'trigger.items', body: '{"a": "{{ trigger.id }}"}', raw: '{ {{ trigger.raw }} }', rows: [{ v: '{{ item.x }}' }] } })).toEqual(['trigger.items', 'trigger.id', 'trigger.raw', 'item.x']);
    expect(references({ cases: [{ key: 'a', conditions_serialized: conditions }] })).toEqual(['steps.s1.count', 'trigger.qty']);
    expect(references({ list: 'steps.s1.items' })).toEqual(['steps.s1.items']);
  });
});

describe('values the start doesn’t have', () => {
  const value = (path: string, label: string, more: Partial<Variable> = {}): Variable => ({ path, label, group: '', common: true, type: 'text', sample: null, ...more });
  const variables = [
    value('trigger.recipient_name', 'Recipient name'),
    value('trigger.recipient_email', 'Recipient email'),
    value('trigger.emailed_at', 'Emailed on'),
    value('trigger.balance', 'Balance'),
    value('trigger.redemption.amount', 'Redeemed'),
    value('trigger.items', 'Items', { type: 'list' }),
  ];

  it('are found, but not what is only a part or deeper down', () => {
    const paths = ['trigger.customer_email', 'trigger.balance', 'trigger.items.size', 'trigger.redemption', 'trigger.balance.x', 'trigger.a.b.c.d', 'steps.s1.x', 'order.total', 'secrets.crm', 'secrets.erp.token'];
    expect(unknownValues(paths, variables, ['erp.token'])).toEqual(['trigger.customer_email', 'trigger.balance.x', 'order.total', 'secrets.crm']);
    // What a workflow gets that collects events, or runs for related records
    const added = ['trigger.count', 'trigger.origin.event'];
    const workflow = (more: Partial<WorkflowMeta>): WorkflowMeta => more as WorkflowMeta;
    expect([null, workflow({ aggregation: { mode: 'count' } }), workflow({ fanOutRelation: 'order.shipments' })].map((w) => unknownValues(added, variables, [], w))).toEqual([added, ['trigger.origin.event'], ['trigger.count']]);
  });

  it('come with a similar one', () => {
    expect(similarValues('trigger.customer_email', variables).map((v) => v.label)).toEqual(['Recipient email', 'Emailed on']);
    expect(similarValues('trigger.customer_firstname', [value('trigger.customer_id', 'Customer ID'), ...variables])[0].label).toBe('Recipient name');
    expect(unknownText('trigger.customer_email', variables)).toBe('“Customer email” isn’t known with this start and may stay empty. Try “Recipient email”.');
    expect(unknownText('secrets.crm', variables)).toBe('The password or key “crm” isn’t stored in this shop.');
    expect(unknownText('trigger.shipping_method', variables)).toBe('“Shipping method” isn’t known with this start and may stay empty. Pick another value.');
  });
});
