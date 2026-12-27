/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { makeGraph } from './support';
import { outputSettings } from '../src/steps';
import { allVariables, EMPTY_CATALOG, eventValues, setVariableLabels, variableLabel, variablesFor, withLikelyList, type Variable } from '../src/flow/variables';
import type { Graph, MountConfig } from '../src/types';

const value = (path: string, group: string, more: Partial<Variable> = {}): Variable => ({ path, label: path, group, common: true, type: 'text', sample: null, ...more });
const config = { secrets: ['crm_token'], actionsMeta: [] } as unknown as MountConfig;
const graph = { nodes: [], edges: [] } as unknown as Graph;

describe('values a step can use', () => {
  it('sends only the report shape and offers the chosen columns even without records', () => {
    const action = 'data.sales_report';
    const spec = { measures: ['total_sales', 'orders'], aliases: { total_sales: 'after_refunds' }, groups: ['day'], datasets: ['sales'] };
    const shop = { ...config, secrets: [], actionsMeta: [{
      code: action, configForm: [{ name: 'query', analytics: spec }, { name: 'group_by', options: [{ value: 'day', label: 'Day' }] }],
      outputFields: { items: 'Report rows' }, itemFields: { after_refunds: 'Revenue after refunds', orders: 'Orders', customers: 'Customers', label: 'Group name' },
    }] } as unknown as MountConfig;
    const get = { type: 'action' as const, action, next: 'log', config: { report_mode: 'query',
      query: "FROM sales SHOW total_sales, orders WHERE status = 'GROUP BY customer' GROUP BY day SINCE 2026-03-01 ORDER BY orders", conditions: 'omit this' } };
    expect(outputSettings(get)).toEqual({ report_mode: 'query', query: 'FROM sales SHOW total_sales, orders GROUP BY day DURING today' });
    const flow = makeGraph({ schema: 5, entry: 'get', steps: { get, log: { type: 'stop' } } });
    const found = variablesFor(EMPTY_CATALOG, flow, 'log', shop, String);
    expect(found[0].columns).toEqual(['day', 'label', 'total_sales', 'orders']);
    expect(found[0].column_labels?.total_sales).toBe('Revenue after refunds');
    const custom = { ...get, config: { ...get.config,
      query: "FROM sales SHOW total_sales AS net_sales, orders AS purchases WHERE status = 'private' GROUP BY day HAVING net_sales > 19 DURING today",
    } };
    expect(outputSettings(custom)).toEqual({ report_mode: 'query',
      query: 'FROM sales SHOW total_sales AS net_sales, orders AS purchases GROUP BY day DURING today' });
    const steps = { get: custom, log: { type: 'stop' as const } };
    const modified = variablesFor(EMPTY_CATALOG, makeGraph({ schema: 5, entry: 'get', steps }), 'log', shop, String);
    expect(modified[0].columns).toEqual(['day', 'label', 'net_sales', 'purchases']);
    expect(modified[0].column_labels?.net_sales).toBe('Net sales (Revenue after refunds)');
    custom.config.query = 'FROM sales SHOW orders AS constructor DURING today';
    expect(outputSettings(custom)).toEqual({ report_mode: 'query', query: '' });
  });

  it('only offers comparison figures when enabled and keeps user data out of the variable request', () => {
    const action = 'data.sales_figures';
    const outputFields = { items: 'Items sold', comparison_items: 'Previous', revenue_change: 'Revenue change' };
    const shop = { ...config, secrets: [], actionsMeta: [{ code: action, outputFields }] } as unknown as MountConfig;
    for (const comparison of ['previous_period', 'none']) {
      const step = { type: 'action' as const, action, config: { comparison, conditions: 'omit this', from: '2026-01-01' } };
      const flow = { nodes: [{ id: 'a', data: { step } }], edges: [{ source: 'a', target: 'b' }] } as unknown as Graph;
      const values = variablesFor(EMPTY_CATALOG, flow, 'b', shop, () => 'Get Sales Figures');
      expect(values.map((v) => v.path)).toEqual(comparison === 'none' ? ['steps.a.items'] : ['steps.a.items', 'steps.a.comparison_items', 'steps.a.revenue_change']);
      expect(values[0].type).toBe('text');
      expect(outputSettings(step)).toEqual(comparison === 'none' ? {} : { comparison });
    }
    expect(outputSettings({ type: 'action', action: 'notify.email', config: { result: 'count', to: 'omit this' } })).toEqual({});
    expect(outputSettings({ type: 'action', action: 'data.find_orders', config: { result: 'count', conditions: 'omit this' } })).toEqual({ result: 'count' });
  });

  it('removes expired results from cached picks, local suggestions and automatic loop sources', () => {
    const action = 'data.find_orders';
    const shop = { ...config, secrets: [], actionsMeta: [{ code: action, outputFields: { items: 'Orders' }, itemFields: { id: 'ID' } }] } as unknown as MountConfig;
    const flow = makeGraph({ schema: 5, entry: 'old', steps: {
      old: { type: 'action', action, next: 'hold' },
      hold: { type: 'delay', config: { duration: 'P1D', follow_changes: true }, next: 'loop' },
      loop: { type: 'foreach', body: null, next: null },
    } });
    const earlier = variablesFor(EMPTY_CATALOG, flow, 'hold', shop, String);
    expect(earlier.map((v) => v.path)).toEqual(['steps.old.items']);
    expect(variablesFor(EMPTY_CATALOG, flow, 'loop', shop, String)).toEqual([]);
    expect(variablesFor(EMPTY_CATALOG, flow, 'loop', shop, String, earlier)).toEqual([]);
    expect(withLikelyList(flow, 'loop', shop, earlier)).toBe(flow);
  });

  it('only offers the count and does not suggest looping over it', () => {
    const action = 'data.find_orders';
    const actionsMeta = [{ code: action, outputFields: { items: 'Orders', count: 'Number of results' }, itemFields: { entity_id: 'ID' } }];
    const shop = { ...config, secrets: [], actionsMeta } as unknown as MountConfig;
    for (const result of ['count', 'records']) {
      const flow = {
        nodes: [
          { id: 'a', data: { step: { type: 'action', action, config: { result } } } },
          { id: 'b', data: { step: { type: 'foreach' } } },
        ],
        entry: 'a',
        edges: [{ source: 'a', sourceHandle: 'next', target: 'b' }],
      } as unknown as Graph;
      const found = variablesFor(EMPTY_CATALOG, flow, 'b', shop, () => 'Get Orders');
      expect(found.map((v) => v.path)).toEqual(result === 'count' ? ['steps.a.count'] : ['steps.a.items', 'steps.a.count']);
      const loop = withLikelyList(flow, 'b', shop, []);
      expect(loop.nodes[1].data.step.list).toBe(result === 'count' ? undefined : 'steps.a.items');
    }
  });

  it('names both levels in any node order and does not auto-select the outer list again', () => {
    const orders = value('trigger.orders', 'Event', { type: 'list', columns: ['number'] });
    const lines = value('item.lines', 'Current item', { type: 'list', columns: ['sku'] });
    const flow = {
      entry: 'outer',
      nodes: [
        { id: 'inner', data: { step: { type: 'foreach', list: 'item.lines' } } },
        { id: 'outer', data: { step: { type: 'foreach', list: 'trigger.orders' } } },
        { id: 'write', data: { step: { type: 'action' } } },
      ],
      edges: [{ source: 'outer', sourceHandle: 'body', target: 'inner' }, { source: 'inner', sourceHandle: 'body', target: 'write' }],
    } as unknown as Graph;
    expect(withLikelyList(flow, 'inner', config, [orders])).toBe(flow);
    const values = variablesFor({ ...EMPTY_CATALOG, variables: [orders, lines] }, flow, 'write', config, String);
    expect(values.slice(0, 4).map((v) => v.path)).toEqual(['item.sku', 'loop.index', 'loop.parent.number', 'loop.parent_index']);
    expect(values.filter((v) => v.path.startsWith('steps.'))).toEqual([]);
  });

  it('suggests a second loop over lines only when Get Orders includes them', () => {
    for (const result of ['records', 'with_lines']) {
      const get = { type: 'action' as const, action: 'data.find_orders', config: { result, conditions: 'private' } };
      const flow = {
        entry: 'get',
        nodes: [
          { id: 'get', data: { step: get } },
          { id: 'outer', data: { step: { type: 'foreach', list: 'steps.get.items' } } },
          { id: 'inner', data: { step: { type: 'foreach' } } },
        ],
        edges: [{ source: 'get', sourceHandle: 'next', target: 'outer' }, { source: 'outer', sourceHandle: 'body', target: 'inner' }],
      } as unknown as Graph;
      expect(outputSettings(get)).toEqual(result === 'with_lines' ? { result } : {});
      expect(withLikelyList(flow, 'inner', config, []).nodes[2].data.step.list).toBe(result === 'with_lines' ? 'item.lines' : undefined);
      if (result === 'with_lines') {
        const shop = { ...config, actionsMeta: [{ code: 'data.find_orders', itemFields: { increment_id: 'Order Number' } }] } as unknown as MountConfig;
        setVariableLabels(allVariables(EMPTY_CATALOG, flow, shop, String));
        expect(variableLabel('item.lines')).toBe('Line items');
        expect(variableLabel('loop.parent.increment_id')).toBe('Order Number');
        setVariableLabels([]);
      }
      const values = variablesFor(EMPTY_CATALOG, flow, 'inner', config, String);
      expect(values.some((v) => v.path === 'item.lines' && v.type === 'list')).toBe(result === 'with_lines');
    }
  });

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
