/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { EMPTY_CATALOG, eventValues, setVariableLabels, variableLabel, variablesFor, type Variable } from '../src/flow/variables';
import type { Graph, MountConfig } from '../src/types';

const value = (path: string, group: string, more: Partial<Variable> = {}): Variable => ({ path, label: path, group, common: true, type: 'text', sample: null, ...more });
const config = { secrets: ['crm_token'], actionsMeta: [] } as unknown as MountConfig;
const graph = { nodes: [], edges: [] } as unknown as Graph;

describe('values a step can use', () => {
  it('starts with what is closest', () => {
    const catalog = { ...EMPTY_CATALOG, variables: [value('trigger.coupon_code', 'Cart')] };
    const known = [value('steps.c.coupon_code', ''), value('item.sku', 'Current item')];
    const all = variablesFor(catalog, graph, 'x', config, () => 'Create a coupon', known);

    expect(all.map((v) => v.path)).toEqual(['item.sku', 'steps.c.coupon_code', 'trigger.coupon_code', 'secrets.crm_token']);
    expect(all[1].group).toBe('Create a coupon');
  });

  it('says which step a value comes from when there are several of its name', () => {
    const note = (path: string, group: string): Variable => ({ ...value(path, group), label: 'Note' });
    setVariableLabels([note('steps.a.note', 'Ask the boss'), note('steps.b.note', 'Ask a colleague'), { ...value('steps.c.code', 'Create a coupon'), label: 'Coupon code' }]);
    expect(['steps.a.note', 'steps.b.note', 'steps.c.code'].map(variableLabel)).toEqual(['Note (Ask the boss)', 'Note (Ask a colleague)', 'Coupon code']);
    setVariableLabels([note('steps.a.note', 'Ask for approval'), note('steps.b.note', 'Ask for approval')]);
    expect(['steps.a.note', 'steps.b.note'].map(variableLabel)).toEqual(['Note (Ask for approval 1)', 'Note (Ask for approval 2)']);
    setVariableLabels([note('steps.a.note', 'Review'), note('trigger.note', ''), note('steps.b.note', 'Review'), note('steps.a.note', 'Review')]);
    expect(['trigger.note', 'steps.a.note', 'steps.b.note'].map(variableLabel)).toEqual(['Note', 'Note (Review 1)', 'Note (Review 2)']);
    setVariableLabels([]);
  });

  it('offers what an email was sent with last', () => {
    const known = [value('steps.m.subject', ''), value('steps.c.coupon_code', '')];
    const steps = { nodes: [['m', 'notify.email'], ['c', 'coupon.create']].map(([id, action]) => ({ id, data: { step: { type: 'action', action } } })), edges: [] } as unknown as Graph;
    const all = variablesFor({ ...EMPTY_CATALOG, variables: [value('trigger.email', 'Order')] }, steps, 'x', { ...config, secrets: [], emailActions: { 'notify.email': true } } as unknown as MountConfig, (id) => id, known);

    expect(all.map((v) => v.path)).toEqual(['steps.c.coupon_code', 'trigger.email', 'steps.m.subject']);
  });

  it('says when a step only repeats what the record has', () => {
    const catalog = { ...EMPTY_CATALOG, variables: [value('trigger.status', 'Order'), value('trigger.email', 'Order')] };
    const known = [value('steps.h.status', ''), value('steps.h.note', ''), value('steps.g.status', '')];
    const steps = { nodes: [['h', 'order.hold'], ['g', 'data.get_order']].map(([id, action]) => ({ id, data: { step: { type: 'action', action } } })), edges: [] } as unknown as Graph;
    const actionsMeta = [{ code: 'order.hold', applicableEntities: ['sales_order'] }, { code: 'data.get_order', applicableEntities: [] }];
    const all = variablesFor(catalog, steps, 'x', { ...config, secrets: [], actionsMeta } as unknown as MountConfig, () => '', known);

    expect(all.filter((v) => v.isTwice).map((v) => v.path)).toEqual(['steps.h.status']);
  });

  it('marks stored keys, so an email never offers them', () => {
    const all = variablesFor({ ...EMPTY_CATALOG, variables: [value('trigger.name', 'Order')] }, graph, null, config, () => '');

    expect(all.map((v) => v.secret ?? false)).toEqual([false, true]);
  });

  it('gives conditions and tests the plain value of an event', () => {
    const own = value('trigger.to_status', 'Order Status Changed', { sample: 'Processing', raw: 'processing' });

    expect(eventValues([own, value('trigger.grand_total', 'Order')])).toEqual([{ ...own, sample: 'processing' }]);
  });
});
