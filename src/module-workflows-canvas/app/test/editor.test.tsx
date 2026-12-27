/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 *
 * @vitest-environment jsdom
 */

import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { action, makeConfig } from './support';
import type { Definition, MountConfig, StepNode } from '../src/types';
import { Api, type SaveAnswer, type SavedState } from '../src/flow/api';
import { addConditionLabels, resetConditionLabels } from '../src/conditionLabels';
import { describeConditions, describeStep, describeTrigger, withOwnName } from '../src/flow/describe';
import { docFrom, definitionOf, type Doc } from '../src/flow/doc';
import { addressesOf, addressPoints } from '../src/flow/addresses';
import { toFile } from '../src/flow/files';
import { insertStep, keepingLoops, misplacedInLoops, moveSteps, START, START_POINT } from '../src/flow/flow';
import { addServerFindings, findIssues, withTitles } from '../src/flow/issues';
import { overlayOfRun, overlayOfTest } from '../src/flow/overlays';
import { loopsAt, withLikelyList } from '../src/flow/variables';
import { useDocHistory, type DocHistory } from '../src/flow/useDocHistory';
import { useSaving, type Conflict, type Saving } from '../src/flow/useSaving';
import { Contain } from '../src/components/Contain';
import { filterGroups } from '../src/components/Menu';
import { stepChoices, stepFor } from '../src/components/Steps';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const comment = action({
  configForm: [
    { name: 'comment', label: 'Comment', type: 'textarea', required: true },
    { name: 'store', label: 'Store', type: 'text', required: true, depends: { scope: ['store'] } },
    { name: 'reason', label: 'Reason', type: 'text', required: true, depends: { scope: 'store' } },
    { name: 'scope', label: 'Scope', type: 'select', default: 'all', options: [{ value: 'all', label: 'All' }] },
  ],
});
const config = makeConfig({
  knownSchemaVersion: 5,
  actions: { 'order.add_comment': { label: 'Add Order Comment', group: 'Sales' } },
  actionsMeta: [comment, action({ code: 'product.set_status', label: 'Set Status', group: 'Catalog', applicableEntities: ['catalog_product'] })],
  triggers: [
    { event: 'sales.order.created', entity: 'sales_order', label: 'Order Created', group: 'Sales' },
    { event: 'gone', entity: 'sales_order', label: 'Gone', group: 'Sales', available: false },
  ],
});

function docOf(steps: Record<string, StepNode>, entry: string | null = 's1', shop = config): Doc {
  const definition: Definition = { schema: 5, entry, steps };
  return docFrom(shop, { ...(config.workflow as NonNullable<MountConfig['workflow']>), definition });
}

describe('what is still missing', () => {
  it('points to a stale field only when the wait follows published changes', () => {
    const issues = (follow: boolean) => findIssues(docOf({
      s1: { type: 'action', action: 'data.find_orders', next: 's2' },
      s2: { type: 'delay', config: { duration: 'P1D', follow_changes: follow }, next: 's3' },
      s3: { type: 'action', action: 'order.add_comment', config: { comment: '{{ steps.s1.count }}' }, next: null },
    }), config).filter((issue) => issue.text.includes('after the wait and use'));
    expect(issues(false)).toEqual([]);
    expect(issues(true)).toMatchObject([{ step: 's3', field: 'comment', blocking: true }]);
  });

  it('names the empty required fields, but not hidden ones', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: {}, next: null } });
    expect(findIssues(doc, config).map((i) => i.text)).toEqual(['Fill in: Comment']);
  });

  it('asks for a confirmation, and for fields that a default shows', () => {
    const remove = action({
      configForm: [
        { name: 'mode', label: 'Mode', type: 'select', default: 'set', options: [{ value: 'set', label: 'Set' }] },
        { name: 'text', label: 'Text', type: 'text', required: true, depends: { mode: ['set'] } },
        { name: 'confirm', label: 'Yes, delete it', type: 'boolean', required: true },
      ],
    });
    const texts = (settings: Record<string, unknown>): string[] =>
      findIssues(docOf({ s1: { type: 'action', action: 'order.add_comment', config: settings, next: null } }), { ...config, actionsMeta: [remove] }).map((i) => i.text);
    expect(texts({})).toEqual(['Fill in: Text', 'Turn on: Yes, delete it']);
    expect(texts({ text: 'a', confirm: '1' })).toEqual([]);
  });

  it('notices conditions that can never apply and values that do not exist yet', () => {
    const check = (attribute: string, operator: string, value = ''): Record<string, StepNode> => ({
      s1: { type: 'branch', conditions_serialized: JSON.stringify({ type: 'All', conditions: [{ type: 'CompareValue', attribute, operator, value }] }), on_true: 's2', on_false: null },
      s2: { type: 'stop' },
    });
    const texts = (steps: Record<string, StepNode>): string[] => findIssues(docOf(steps), config).map((i) => i.text);
    expect(texts(check('', '=='))).toEqual(['A condition has no value yet.']);
    expect(texts(check('trigger.order.grand_total', '>='))).toEqual(['A condition has no value yet.']);
    expect(texts(check('trigger.order.grand_total', '>=', '100'))).toEqual([]);
    expect(texts(check('trigger.order.coupon_code', 'empty'))).toEqual([]);
    expect(texts(check('steps.s9.count', '==', '0'))).toEqual(['“Count” comes from a step that doesn’t run before this one.']);
    expect(texts(check('item.sku', '==', 'A'))).toEqual(['Uses “Current item”, but isn’t inside a loop.']);
  });

  it('points out a check that leads nowhere, once the check is ready', () => {
    const step: StepNode = { type: 'branch', conditions_serialized: JSON.stringify({ type: 'All', conditions: [{ attribute: 'status', operator: '==', value: 'new' }] }), on_true: null, on_false: null };
    const texts = (doc: Doc): string[] => findIssues(doc, config).map((i) => i.text);
    expect(texts(docOf({ s1: step }))).toEqual(['Nothing happens after this check yet. Add a step below one of its paths.']);
    expect(texts(docOf({ s1: { ...step, on_false: 's2' }, s2: { type: 'stop' } }))).toEqual([]);
  });

  it('forgets what the server said about a step that changed since then', () => {
    const steps: Record<string, StepNode> = { s1: { type: 'stop' }, s2: { type: 'stop' } };
    const checked = docOf(steps);
    const doc = { ...checked, graph: { ...checked.graph, nodes: checked.graph.nodes.map((n) => (n.id === 's1' ? { ...n, data: { ...n.data, step: { ...n.data.step } } } : n)) } };
    const messages = ['s1', 's2'].map((step_key) => ({ severity: 'error' as const, code: 'x', message: `About ${step_key}`, step_key, edge: null }));
    expect(addServerFindings([], messages, doc, undefined, checked).map((i) => i.step)).toEqual(['s2']);
  });

  it('picks the list for a new loop', () => {
    const find = action({ code: 'data.find_orders', itemFields: { entity_id: 'ID' } });
    const shop = { ...config, actionsMeta: [comment, find] };
    const list = { path: 'trigger.items', label: 'Order items', group: 'Order', common: true, type: 'list' as const, sample: null };
    const loop: StepNode = { type: 'foreach', list: '', body: null, next: null };
    const pick = (steps: Record<string, StepNode>, lists: Array<typeof list>): string | undefined =>
      withLikelyList(docOf(steps).graph, 'loop', shop, lists).nodes.find((n) => n.id === 'loop')?.data.step.list;
    expect(pick({ s1: { type: 'action', action: 'data.find_orders', config: {}, next: 'loop' }, loop }, [list])).toBe('steps.s1.items');
    expect(pick({ s1: { type: 'action', action: 'order.add_comment', config: {}, next: 'loop' }, loop }, [list])).toBe('trigger.items');
    expect(pick({ s1: { type: 'action', action: 'order.add_comment', config: {}, next: 'loop' }, loop }, [list, { ...list, path: 'trigger.x' }])).toBe('');
  });

  it('puts conditions into words', () => {
    const options = [{ value: 'complete', label: 'Complete' }, { value: 'pending', label: 'Pending' }];
    const meta = { type: 'Attribute', kind: 'leaf' as const, label: 'Order' };
    addConditionLabels('', { ...meta, attributes: { status: { label: 'Order Status', input_type: 'select', value_element: 'select', operators: [], value_options: options }, guest: { label: 'Customer Is Guest', input_type: 'boolean', value_element: 'select', operators: [] } } });
    addConditionLabels('', { type: 'Related', kind: 'related', label: '', relations: [{ value: 'order.orders_by_email', label: 'other orders with the same email' }] });
    const words = (conditions: unknown[], scope = ''): string | null => describeConditions(JSON.stringify({ aggregator: 'all', value: '1', conditions }), scope);
    const status = { type: 'Attribute', attribute: 'status', operator: '()', value: ['complete', 'pending'] };
    const others = { type: 'Related', relation: 'order.orders_by_email', conditions: [status] };
    expect(words([status, { attribute: 'trigger.order.coupon_code', operator: '!empty', value: '' }])).toBe('Order Status is one of Complete, Pending and Coupon code is not empty');
    expect(words([{ type: 'Attribute', attribute: 'created_at', operator: '<=', value: '-72 hours' }])).toBe('Created at is more than 72 hours ago');
    expect(words([{ type: 'Attribute', attribute: 'created_at', operator: '>=', value: '-1 days' }])).toBe('Created at is less than 1 day ago');
    expect(words([{ type: 'Attribute', attribute: 'created_at', operator: '==', value: '-7 days' }])).toBe('Created at is 7 days ago');
    expect(words([{ type: 'Attribute', attribute: 'created_at', operator: '<', value: '2026-01-31' }])).toBe('Created at is before Jan 31, 2026');
    expect(words([{ type: 'Attribute', attribute: 'special_to_date', operator: '<=', value: '+1 week' }])).toBe('Special to date is less than 1 week from now');
    expect(words([{ type: 'Attribute', attribute: 'guest', operator: '==', value: '1' }])).toBe('Customer Is Guest is Yes');
    expect(words([{ type: 'Attribute', attribute: 'grand_total', operator: '>', value: '5' }], 'data.find_orders')).toBe('Grand total is more than 5');
    addConditionLabels('', { ...meta, attributes: { tags: { label: 'Tags', input_type: 'tags', value_element: 'text', operators: [{ value: '()', label: 'contains any of' }] } } });
    expect(words([{ type: 'Attribute', attribute: 'tags', operator: '()', value: 'VIP,Gift wrap' }])).toBe('Tags contains any of VIP, Gift wrap');
    expect(words([{ ...others, value: '0' }])).toBe('Other orders with the same email: none');
    expect(words([{ ...others, value: '1' }])).toBe('Other orders with the same email: Order Status is one of Complete, Pending');
    resetConditionLabels();
  });

  it('shows as many conditions on a card as can be read, and says how many more there are', () => {
    const rule = (attribute: string, value: string) => ({ type: 'Attribute', attribute, operator: '>', value });
    const short = [rule('grand_total', '300'), rule('total_qty', '2')];
    const long = [...short, rule('some_rather_long_name_of_a_value', '1'), rule('weight', '5'), rule('another_rather_long_name_of_a_value', '1')];
    const check = (conditions: unknown[]) =>
      describeStep({ type: 'branch', conditions_serialized: JSON.stringify({ aggregator: 'any', value: '1', conditions }), on_true: null, on_false: null }, config);
    expect(check(short).text).toBe('Grand total is more than 300\nor Total qty is more than 2');
    expect(check(short).more).toBeUndefined();
    // Always three, and one more if there's room
    expect(check(long).text.split('\n')).toHaveLength(4);
    expect(check(long).more).toBe('+1 more');
    expect(check([...short, rule('weight', '5'), rule('qty', '1')]).more).toBeUndefined();
    expect(check(long).full).toContain('Weight is more than 5');
    const abandoned = { event: 'cart.abandoned', entity: 'quote', label: 'Cart Abandoned', group: 'Cart', available: true, description: 'A while', note: { text: 'After 4 hours.' } };
    expect(describeTrigger({ triggerType: 'event', triggerRef: 'cart.abandoned', entityType: 'quote', conditions: null }, { ...config, triggers: [abandoned] }).text).toBe('After 4 hours.');
    const start = describeTrigger({ triggerType: 'manual', triggerRef: '', entityType: 'sales_order', conditions: JSON.stringify({ aggregator: 'all', value: '1', conditions: long }) }, config);
    expect(start.text).toMatch(/^Only if Grand total is more than 300\nand Total qty is more than 2\nand Some/);
    expect(start.more).toBe('+1 more');
    const date = (value: string): string | null => describeConditions(JSON.stringify({ type: 'Attribute', attribute: 'created_at', operator: '<=', value }));
    expect(['yesterday', '1 day ago', '-3 days'].map(date)).toEqual(['Created at is on or before yesterday', 'Created at is more than 1 day ago', 'Created at is more than 3 days ago']);
  });

  it('says what a step does, also when somebody gave it a name', () => {
    const stock = action({ code: 'product.set_stock', label: 'Set Product Stock', configForm: [{ name: 'sku', label: 'SKU', type: 'text' }, { name: 'qty', label: 'Quantity', type: 'number' }, { name: 'reason', label: 'Reason', type: 'text' }] });
    const card = (step: StepNode, name?: string) => {
      const { kind, title, text } = withOwnName(describeStep(step, { ...config, actionsMeta: [stock] }), name);
      return [kind, title, text];
    };
    const set = { type: 'action' as const, action: 'product.set_stock', config: { sku: '24-MB01', qty: '7' }, next: null };
    expect(card(set, 'Refill')).toEqual(['Set Product Stock', 'Refill', 'SKU: 24-MB01 · Quantity: 7']);
    expect(card({ ...set, config: { reason: 'Back in stock' } })[2]).toBe('Back in stock');
    expect(card({ type: 'delay', config: { duration: 'PT1H' }, next: null }, 'Wait for the warehouse')).toEqual(['Wait', 'Wait for the warehouse', '1 hour']);
    expect(card({ type: 'delay', config: { duration: 'PT1H' }, next: null })).toEqual(['Wait', 'Wait 1 hour', '']);
  });

  it('says on the card after how long it starts, also next to a condition', () => {
    const hours = { name: 'hours', label: 'Hours since the last change of the cart', type: 'integer', min: 1, max: 720, placeholder: '4' };
    const abandoned = { event: 'cart.abandoned', entity: 'quote', label: 'Cart Abandoned', group: 'Cart', fields: [hours], summary: 'Cart left for {hours} hours', summaryOne: 'Cart left for 1 hour' };
    const imported = { event: 'product.updated', entity: 'catalog_product', label: 'Product Updated', group: 'Catalog', note: { text: 'Products from an import don’t start it.' } };
    const shop = { ...config, triggers: [abandoned, imported] };
    const conditions = JSON.stringify({ aggregator: 'all', value: '1', conditions: [{ type: 'Attribute', attribute: 'price', operator: '==', value: '0' }] });
    const card = (triggerRef: string, own: object, only: string | null = null): Array<string | undefined> => {
      const { text, more } = describeTrigger({ triggerType: 'event', triggerRef, entityType: 'quote', conditions: only, config: { ...own } }, shop);
      return [text, more];
    };
    expect([card('cart.abandoned', {}), card('cart.abandoned', { hours: 3 }), card('cart.abandoned', { hours: '1' })]).toEqual([['Cart left for 4 hours', undefined], ['Cart left for 3 hours', undefined], ['Cart left for 1 hour', undefined]]);
    expect(card('product.updated', {}, conditions)).toEqual(['Only if Price is 0', 'Products from an import don’t start it.']);

    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: 'x' }, next: null } });
    doc.meta = { ...doc.meta, triggerRef: 'cart.abandoned', entityType: 'sales_order' };
    const findings = (startConfig: Record<string, unknown>, placeholder?: string): Array<string | undefined> =>
      findIssues({ ...doc, startConfig }, { ...shop, triggers: [{ ...abandoned, fields: [{ ...hours, placeholder }] }] }).filter((i) => i.field === 'hours').map((i) => i.atField);
    expect([findings({}, '4'), findings({ hours: 3 }, '4'), findings({ hours: '2,5' }, '4'), findings({ hours: 900 }, '4'), findings({})]).toEqual([[], [], ['Enter a whole number from 1 to 720.'], ['Enter a whole number from 1 to 720.'], ['Please fill this in.']]);
  });

  it('notices triggers nobody sends and steps for other records', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: 'x' }, next: null } });
    doc.meta = { ...doc.meta, triggerRef: 'gone', entityType: 'catalog_product' };
    const issues = findIssues(doc, config);
    expect(issues.map((i) => i.step)).toEqual([null, 's1']);
    expect(issues.every((i) => i.blocking)).toBe(true);
    // Its extension was removed, and the shop doesn't even know the name
    doc.meta = { ...doc.meta, triggerRef: 'acme.unknown', entityType: 'sales_order' };
    expect(findIssues(doc, config).map((i) => i.text)).toEqual(['This start doesn’t work any more. The extension it belongs to is missing.']);
    const waiting = docOf({ s1: { type: 'wait', config: { event: 'gone', timeout: 'P1D' }, on_event: null, on_timeout: null }, s2: { type: 'approval', config: { title: 'x', timeout: 'P1D' } } });
    expect(findIssues(waiting, { ...config, approvalsAvailable: false }).filter((i) => i.blocking).map((i) => [i.step, i.field])).toEqual([['s1', 'event'], ['s2', undefined]]);
    const scheduled = { ...doc, meta: { ...doc.meta, triggerType: 'schedule', triggerRef: '0 9 * * *' } };
    const shop = (schedulePreview: string): MountConfig => ({ ...config, endpoints: { ...config.endpoints, schedulePreview } });
    expect([shop('/preview'), shop('')].map((c) => findIssues(scheduled, c).length)).toEqual([0, 1]);
  });

  it('asks for the record only where the workflow doesn’t bring one', () => {
    const cancel = action({ code: 'order.cancel', label: 'Cancel Order', applicableEntities: [], configForm: [{ name: 'order_id', label: 'Order', type: 'text', record: 'sales_order', without_record: 'Say which order.' }] });
    const shop = { ...config, actions: { ...config.actions, 'order.cancel': { label: 'Cancel Order', group: 'Sales' } }, actionsMeta: [...config.actionsMeta, cancel] };
    const doc = docOf({ s1: { type: 'action', action: 'order.cancel', config: {}, next: null } }, 's1', shop);
    const texts = (entityType: string, of = doc): string[] => findIssues({ ...of, meta: { ...of.meta, entityType, triggerRef: 'sales.order.created' } }, shop).filter((i) => i.field === 'order_id').map((i) => i.text);
    expect([texts('sales_order'), texts('customer')]).toEqual([[], ['Say which order.']]);
    // Items of a loop bring records of their own, which only the shop knows
    const loop = docOf({ s1: { type: 'foreach', list: 'trigger.orders', body: 's2', next: null }, s2: { type: 'action', action: 'order.cancel', config: {}, next: null } }, 's1', shop);
    expect(texts('customer', loop)).toEqual([]);
  });

  it('says when nobody is asked again before the time is up', () => {
    const ask = (remind_every: string): unknown[] =>
      findIssues(docOf({ s1: { type: 'approval', config: { title: 'OK?', timeout: 'P2D', remind_every } } }), { ...config, approvalsAvailable: true }).map((i) => [i.field, i.blocking]);
    expect([ask('PT47H'), ask('PT48H'), ask('P2D')]).toEqual([[], [['remind_every', false]], [['remind_every', false]]]);
  });

  it('finds results that are used before they exist, and items outside a loop', () => {
    const doc = docOf({
      s1: { type: 'action', action: 'order.add_comment', config: { comment: '{{ steps.s2.id }}' }, next: 's2' },
      s2: { type: 'action', action: 'order.add_comment', config: { comment: '{{ item.sku }}' }, next: null },
    });
    expect(findIssues(doc, config)).toHaveLength(2);
  });

  it('doesn’t mind a text that names its own items', () => {
    const texts = (text: string): string[] => findIssues(docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: text }, next: null } }), config).map((i) => i.text);
    expect(texts('item')).toEqual([]);
    expect(texts('{% for item in trigger.items %}{{ item }}{% endfor %}')).toEqual([]);
    expect(texts('{{ item }}')).toEqual(['Uses “Current item”, but isn’t inside a loop.']);
    expect(texts('{{ loop.parent }}')).toEqual(['“Outer item” is only available in the second loop.']);
    expect(texts('{% for item in trigger.items %}{{ item.sku }}{% endfor %}')).toEqual([]);
    expect(texts('{% for item in trigger.items %}{% endfor %}{{ item.sku }}')).toEqual(['Uses “Current item”, but isn’t inside a loop.']);
  });

  it('points out values the start doesn’t have, without hiding what the server found', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: '{{ trigger.nope }}' }, next: null } });
    doc.conditions = '{"type":"CompareValue","attribute":"trigger.nope","operator":"==","value":"1"}';
    const own = findIssues(doc, config, undefined, { 'trigger.nope': 'Not known' });
    expect(own).toEqual([{ step: null, field: 'conditions', text: 'Not known', blocking: false }, { step: 's1', field: 'comment', text: 'Not known', blocking: false }]);
    const found = (severity: string, step_key: string) => ({ severity, code: 'X', message: severity, step_key, edge: null });
    expect(addServerFindings(own, [found('warning', 's1'), found('error', 's1')], doc).map((i) => i.text)).toEqual(['Not known', 'Not known', 'error']);
  });

  it('leads to the page where the AI is set up', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: 'x' }, next: null } });
    const message = { severity: 'error', code: 'AI_NOT_SET_UP', message: 'No AI', step_key: 's1', edge: null };
    expect(addServerFindings([], [message], doc, undefined, doc, { AI_NOT_SET_UP: '/settings' })).toEqual([{ step: 's1', text: 'No AI', blocking: true, link: '/settings', below: false }]);
  });

  it('adds what only the server knows, once per step', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: {}, next: null } });
    const own = findIssues(doc, config);
    const message = (step_key: string | null) => ({ severity: 'error', code: 'X', message: 'From the server', step_key, edge: null });
    expect(addServerFindings(own, [message('s1'), message(null), message('deleted')], doc).map((i) => i.text)).toEqual([
      'Fill in: Comment',
      'From the server',
      'From the server',
    ]);
  });
});

describe('overlayOfTest', () => {
  const graph = docOf({
    s1: { type: 'foreach', list: 'trigger.items', body: 's2', next: 's3' },
    s2: { type: 'stop' },
    s3: { type: 'stop' },
  }).graph;
  const step = (step_key: string, edge_taken: string | null) => ({ step_key, type: '', status: 'would_run', would: '', edge_taken, notes: [], config: {}, checks: [] });
  const taken = (loopEdge: string | null): string[] =>
    [...overlayOfTest({ messages: [], matched: true, entity: null, steps: [step('s1', loopEdge), step('s2', null)], truncated: false } as never, graph).taken].sort();

  it('shows whether a loop went on afterwards', () => {
    expect(taken('next')).toEqual(expect.arrayContaining(['s1|body', 's1|next']));
    expect(taken(null)).not.toContain('s1|next');
  });
});

describe('withTitles', () => {
  const titleOf = (key: string): string | null => ({ s1: 'Send Email', s2: 'My loop' })[key] ?? null;

  it('names steps the way people know them', () => {
    expect(withTitles('Step "s1": the maximum is a number from 1 to 100.', titleOf)).toBe('The maximum is a number from 1 to 100.');
    expect(withTitles('Schritt „s1“: die Liste kommt aus Schritt „s2“.', titleOf)).toBe('Die Liste kommt aus Schritt “My loop”.');
    expect(withTitles('Step "s1" is not reachable from the entry step.', titleOf)).toBe('Step “Send Email” is not reachable from the entry step.');
    expect(withTitles('Unknown field "sku": check it.', titleOf)).toBe('Unknown field "sku": check it.');
  });
});

describe('loops', () => {
  const loop = docOf({
    s1: { type: 'foreach', list: 'trigger.items', body: 's2', next: 's3' },
    s2: { type: 'action', action: 'order.add_comment', config: {}, next: null },
    s3: { type: 'delay', config: { duration: 'P1D' }, next: null },
  }).graph;

  it('knows which places are inside', () => {
    expect(loopsAt(loop, { source: 's1', handle: 'body' })).toEqual(['s1']);
    expect(loopsAt(loop, { source: 's2', handle: 'next' })).toEqual(['s1']);
    expect(loopsAt(loop, { source: 's1', handle: 'next' })).toEqual([]);
    expect(loopsAt(loop, START_POINT)).toEqual([]);
  });

  it('allows one inner loop and blocks a third level even after pasting', () => {
    const each = { type: 'foreach' as const, list: 'item.lines', body: null, next: null };
    const inner = insertStep(loop, each, { source: 's1', handle: 'body' }, config);
    expect(misplacedInLoops(inner.graph)).toEqual([]);
    const third = insertStep(inner.graph, each, { source: inner.id, handle: 'body' }, config);
    expect(misplacedInLoops(third.graph)).toEqual([third.id]);
    expect(keepingLoops(inner.graph, third.graph)).toBeNull();
    expect(withLikelyList(inner.graph, inner.id, config, []).nodes.find((n) => n.id === inner.id)?.data.step.list).toBe('item.lines');
  });

  it('refuses to move a waiting step inside, or to share a step with the outside', () => {
    expect(misplacedInLoops(loop)).toEqual([]);
    expect(keepingLoops(loop, moveSteps(loop, ['s3'], { source: 's2', handle: 'next' }))).toBeNull();
    const added = insertStep(loop, { type: 'delay', config: {}, next: null }, { source: 's2', handle: 'next' }, config);
    expect(misplacedInLoops(added.graph)).toEqual([added.id]);
  });
});

describe('menu of steps', () => {
  it('offers what fits the record and explains what is not possible here', () => {
    const groups = stepChoices(config, ['sales_order'], (key) => (key === 'delay' ? 'No' : undefined));
    const items = groups.flatMap((g) => g.items);
    expect(items.map((i) => i.key)).toContain('action:order.add_comment');
    expect(items.map((i) => i.key)).not.toContain('action:product.set_status');
    expect(items.find((i) => i.key === 'delay')?.blocked).toBe('No');
  });

  it('never puts what deletes something on top', () => {
    const remove = action({ code: 'order.delete', label: 'Delete', configForm: [{ name: 'confirm', label: 'Yes', type: 'boolean' }] });
    const groups = stepChoices({ ...config, actionsMeta: [remove, comment] }, ['sales_order']);
    expect(groups[1].items.map((i) => i.label)).toEqual(['Add Order Comment', 'Delete']);
    expect(filterGroups(groups, 'order')[0].items.map((i) => i.label)).toEqual(['Add Order Comment', 'Delete']);
  });

  it('fills in defaults', () => {
    expect(stepFor('action:order.add_comment', config).config).toEqual({ scope: 'all' });
  });
});

describe('searching in menus', () => {
  it('finds a word in a name before the same word in what else people call it', () => {
    const groups = [{ label: 'Decide', items: [{ key: 'a', label: 'Ask for approval', words: 'release, sign off' }] }, { label: 'Orders', items: [{ key: 'b', label: 'Release Order from Hold' }] }];
    expect(filterGroups(groups, 'release').flatMap((g) => g.items.map((i) => i.label))).toEqual(['Release Order from Hold', 'Ask for approval']);
  });

  it('finds words by their start, and nothing in the middle of another word', () => {
    const items = [
      { key: 'a', label: 'Create Shipping Label', words: 'postage, print' },
      { key: 'b', label: 'Tell Another System (Webhook)', words: 'http' },
      { key: 'c', label: 'Add Order Tags' },
      { key: 'd', label: 'Product Updated', words: 'product saved, changed' },
    ];
    const find = (typed: string): string[] => filterGroups([{ label: '', items }], typed).flatMap((g) => g.items.map((i) => i.key));
    expect(['tag', 'webhook', 'product saved', 'saved prod', 'label', 'abel'].map(find)).toEqual([['c'], ['b'], ['d'], ['d'], ['a'], []]);
  });

  it('puts the closest name first', () => {
    const groups = [
      { label: 'Orders', items: [{ key: 'a', label: 'Send Order Email' }, { key: 'b', label: 'Hold Order', hint: 'Sends no email' }] },
      { label: 'Messages', items: [{ key: 'c', label: 'Send Email' }] },
    ];
    expect(filterGroups(groups, 'email').flatMap((g) => g.items.map((i) => i.key))).toEqual(['c', 'a', 'b']);
    expect(filterGroups(groups, 'order send').flatMap((g) => g.items.map((i) => i.key))).toEqual(['a', 'b']);
    expect(filterGroups(groups, ' ')).toEqual(groups);
    expect(filterGroups(groups, 'messages').flatMap((g) => g.items.map((i) => i.key))).toEqual(['c']);
    const fields = [{ label: 'Order', items: [{ key: 'trigger.base_grand_total', label: 'Base grand total' }, { key: 'trigger.grand_total', label: 'Order total' }] }];
    expect(filterGroups(fields, 'grand total')[0].items[0].label).toBe('Order total');
    const names = (...labels: string[]): typeof groups => [{ label: 'Order', items: labels.map((label) => ({ key: label, label })) }];
    expect(filterGroups(names('Number of items', 'Order number'), 'number')[0].items[0].label).toBe('Order number');
    expect(filterGroups(names('PayPal Checkout', 'Check / Money order'), 'check')[0].items[0].label).toBe('Check / Money order');
    expect(filterGroups(names('Grand Total', 'Total Paid', 'Total'), 'total')[0].items.map((i) => i.label)).toEqual(['Total', 'Grand Total', 'Total Paid']);
  });

  it('finds a field by what can be chosen there, but not by a part of it', () => {
    const fields = [{ label: 'Order', items: [{ key: 'country', label: 'Shipping Country', choices: ['Germany', 'Suriname'] }, { key: 'name', label: 'Customer name' }] }];
    const found = (query: string): string[] => filterGroups(fields, query).flatMap((g) => g.items.map((i) => i.key));
    expect([found('germ'), found('germany'), found('name')]).toEqual([['country'], ['country'], ['name']]);
  });
});

describe('files', () => {
  it('have the format of the workflow list, with names, notes and conditions', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: 'Hi' }, next: null } });
    doc.labels = { s1: { title: 'Say hi', note: 'Ask Jane' } };
    doc.conditions = '{"type":"X"}';
    const workflow = { ...(config.workflow as NonNullable<MountConfig['workflow']>), fanOutRelation: 'customer.orders', fanOutCap: '50', aggregation: { window: 'PT1H' } };
    expect(JSON.parse(toFile(doc, workflow))).toEqual({
      format: 'mageos-workflow-export/1', name: 'W', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created',
      conditions_serialized: '{"type":"X"}', definition: definitionOf(doc), loop_guard_depth: 1, fan_out: { relation: 'customer.orders', cap: 50 }, aggregation: { window: 'PT1H' },
    });
  });

  it('say which addresses are in them', () => {
    const doc = docOf({ s1: { type: 'action', action: 'order.add_comment', config: { comment: 'Write to tom@toms-shop.example or see https://toms-shop.example/help.', reason: '{{ trigger.customer_email }}' }, next: null } });
    expect(addressesOf(doc)).toEqual(['tom@toms-shop.example', 'https://toms-shop.example/help']);
    expect(addressPoints(doc, () => 'Say hi', 'Send it to tom@toms-shop.example')).toEqual(['Step “Say hi”: is https://toms-shop.example/help right for this shop?']);
  });
});

describe('what happened, on the canvas', () => {
  it('shows a failed item over the ones that worked', () => {
    const row = { started_at: null, finished_at: null, error_summary: null, edge_taken: null };
    const note = (next: string | null): StepNode => ({ type: 'action', action: 'order.add_comment', config: {}, next });
    const { graph } = docOf({ loop: { type: 'foreach', list: 'trigger.items', body: 's1', next: 's2' }, s1: note(null), s2: note('s3'), s3: note(null) }, 'loop');
    const overlay = overlayOfRun({ status: 'failed', waiting_for: null, conditions: [], steps: [
      { ...row, step_key: 'loop', status: 'complete' },
      { ...row, step_key: 's1', status: 'complete' },
      { ...row, step_key: 's1', status: 'failed', error_summary: 'No stock' },
      { ...row, step_key: 's1', status: 'complete' },
      { ...row, step_key: 's2', status: 'failed', error_summary: 'Gone' },
    ] }, graph);
    expect(overlay.marks.s1).toEqual({ mark: 'failed', text: 'Failed for 1 of 3 items: No stock' });
    expect(overlay.marks.s2.text).toBe('Failed: Gone');
    expect([...overlay.taken]).toEqual(['loop|body', 'loop|next', '__trigger__|next']);
  });

  it('marks the start when its conditions did not fit', () => {
    const check = { path: '0', label: 'Total', operator: 'is', expected: '5', actual: '4', matched: false };
    const { graph } = docOf({}, null);
    expect(overlayOfRun({ status: 'skipped', waiting_for: null, conditions: [check], steps: [] }, graph).marks[START]?.mark).toBe('skipped');
    expect(overlayOfRun({ status: 'waiting', waiting_for: null, conditions: [{ ...check, matched: true }], steps: [] }, graph).marks[START]?.mark).toBe('done');
    expect(overlayOfTest({ messages: [], matched: false, conditions: [check], entity: null, steps: [], truncated: false }, graph).marks[START]?.mark).toBe('skipped');
  });

  it('marks nothing when the conditions of the start did not match', () => {
    const overlay = overlayOfTest({ messages: [], matched: false, entity: null, steps: [], truncated: false }, docOf({}, null).graph);
    expect([overlay.marks, overlay.taken.size]).toEqual([{}, 0]);
  });
});

/** Render a hook and always hand out its latest value. */
function render<T>(hook: () => T): { current: T; unmount: () => void } {
  const result = {} as { current: T; unmount: () => void };
  const root = createRoot(document.createElement('div'));
  const Probe = (): null => {
    result.current = hook();
    return null;
  };
  act(() => root.render(<Probe />));
  result.unmount = () => act(() => root.unmount());
  return result;
}

describe('undo', () => {
  beforeEach(() => void vi.useFakeTimers());
  afterEach(() => void vi.useRealTimers());

  const rename = (h: { current: DocHistory }, name: string): void =>
    act(() => h.current.change((d) => ({ ...d, meta: { ...d.meta, name } }), 'name'));

  it('takes back typing in one go, but not across a pause', () => {
    const h = render(() => useDocHistory(() => docOf({}, null)));
    rename(h, 'a');
    rename(h, 'ab');
    vi.advanceTimersByTime(2000);
    rename(h, 'abc');
    act(() => h.current.undo());
    expect(h.current.doc.meta.name).toBe('ab');
    act(() => h.current.undo());
    expect(h.current.doc.meta.name).toBe('W');
    expect(h.current.canUndo).toBe(false);
    act(() => h.current.redo());
    expect(h.current.doc.meta.name).toBe('ab');
  });
});

describe('saving', () => {
  beforeEach(() => void vi.useFakeTimers());
  afterEach(() => void vi.useRealTimers());

  const state = (version: number): SavedState => ({ id: 7, name: 'W', status: 0, version, hasDraft: true, updatedAt: `t${version}`, updatedBy: 'jane' });
  /** @param theirs the name somebody else gave the workflow */
  const setup = (answers: Array<Partial<SaveAnswer> | Error>, initial: SavedState | null = state(0), theirs = 'W') => {
    const calls: Array<{ doc: Doc; saved: SavedState | null }> = [];
    const named = (name: string): Doc => ({ ...docOf({}, null), meta: { ...docOf({}, null).meta, name } });
    const api = {
      save: (doc: Doc, saved: SavedState | null) => {
        calls.push({ doc, saved });
        const answer = answers.shift() ?? {};
        return answer instanceof Error ? Promise.reject(answer) : Promise.resolve({ ok: true, messages: [], workflow: state(calls.length), ...answer });
      },
      current: () => Promise.resolve({ doc: named(theirs), state: state(50) }),
    } as unknown as Api;
    const h = render<{ history: DocHistory; saving: Saving }>(() => {
      const history = useDocHistory(() => docOf({}, null));
      return { history, saving: useSaving(api, history.doc, { state: initial }, true) };
    });
    const rename = (name: string): void => act(() => h.current.history.change((d) => ({ ...d, meta: { ...d.meta, name } })));
    const wait = (ms: number): Promise<void> => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));
    return { h, calls, rename, wait };
  };
  const conflict = { ok: false, status: 409, conflict: { updatedAt: 'x', updatedBy: 'joe' } };

  it('leaves an untouched workflow alone', async () => {
    const { calls, wait } = setup([]);
    await wait(5000);
    expect(calls).toHaveLength(0);
  });

  it('saves once after a burst of changes and sends what it knows', async () => {
    const { h, calls, rename, wait } = setup([]);
    rename('a');
    rename('ab');
    expect(h.current.saving.phase).toBe('dirty');
    await wait(1300);
    expect(calls.map((c) => [c.doc.meta.name, c.saved?.updatedAt])).toEqual([['ab', 't0']]);
    expect(h.current.saving.phase).toBe('saved');
    rename('abc');
    await wait(1300);
    expect(calls[1].saved?.updatedAt).toBe('t1');
  });

  it('saves a new workflow without being asked, as soon as it has a step', async () => {
    const { calls, h, rename, wait } = setup([], null);
    rename('Only looking');
    await wait(1300);
    expect(calls).toHaveLength(0);
    act(() => h.current.history.change((d) => ({ ...d, graph: docOf({ s1: { type: 'stop' } }).graph })));
    await wait(1300);
    expect(calls).toHaveLength(1);
    // And once it's there, also when the step is gone again
    rename('b');
    await wait(1300);
    expect(calls).toHaveLength(2);
    expect(h.current.saving.latest()?.id).toBe(7);
  });

  it('tries again after a failure', async () => {
    const { h, calls, rename, wait } = setup([new Error('offline')]);
    rename('a');
    await wait(1300);
    expect(h.current.saving.phase).toBe('failed');
    await wait(8100);
    expect(calls).toHaveLength(2);
    expect(h.current.saving.phase).toBe('saved');
  });

  it('waits longer after every failure', async () => {
    const { calls, rename, wait } = setup([new Error(), { ok: false, status: 503 }, new Error()]);
    rename('a');
    await wait(1300);
    await wait(8100);
    expect(calls).toHaveLength(2);
    await wait(8100);
    expect(calls).toHaveLength(2);
    await wait(8100);
    expect(calls).toHaveLength(3);
  });

  it('doesn’t send again what was refused, until it changes', async () => {
    const { h, calls, rename, wait } = setup([{ ok: false, status: 400, error: 'Step "s1" uses a stored key.' }]);
    rename('a');
    await wait(60000);
    expect(calls).toHaveLength(1);
    expect([h.current.saving.phase, h.current.saving.refusal]).toEqual(['refused', { status: 400, text: 'Step "s1" uses a stored key.', step: null }]);
    rename('ab');
    await wait(1300);
    expect([calls.length, h.current.saving.phase, h.current.saving.refusal]).toEqual([2, 'saved', null]);
  });

  it('stops when the session has ended', async () => {
    const { h, calls, rename, wait } = setup([{ ok: false, status: 401 }]);
    rename('a');
    await wait(1300);
    rename('ab');
    await wait(60000);
    expect([calls.length, h.current.saving.phase]).toEqual([1, 'signedOut']);
  });

  it('stops when someone else changed the workflow, until the merchant decides', async () => {
    const { h, calls, rename, wait } = setup([conflict], state(0), 'Joe’s');
    rename('a');
    await wait(1300);
    expect(h.current.saving.phase).toBe('conflict');
    const { updatedBy, base, theirs, state: now } = h.current.saving.conflict as Conflict;
    expect([updatedBy, base.meta.name, theirs.meta.name, now.updatedAt]).toEqual(['joe', 'W', 'Joe’s', 't50']);
    rename('ab');
    await wait(5000);
    expect(calls).toHaveLength(1);
    // Keep mine: from now on it is a change of the other version
    act(() => h.current.saving.adopt(theirs, now));
    await wait(1300);
    expect([calls[1].doc.meta.name, calls[1].saved?.updatedAt, h.current.saving.phase]).toEqual(['ab', 't50', 'saved']);
  });

  it('goes on when the other one changed nothing', async () => {
    const { h, calls, rename, wait } = setup([conflict]);
    rename('a');
    await wait(1300);
    expect([calls.length, calls[1].saved?.updatedAt, h.current.saving.phase]).toEqual([2, 't50', 'saved']);
  });

  it('recognizes an own save whose answer got lost', async () => {
    const { h, calls, rename, wait } = setup([new Error('timeout'), conflict], state(0), 'a');
    rename('a');
    await wait(1300);
    rename('ab');
    await wait(1300);
    expect([calls.length, calls[2]?.doc.meta.name, h.current.saving.phase]).toEqual([3, 'ab', 'saved']);
  });

  it('never runs two saves at once', async () => {
    const { h, calls, rename } = setup([]);
    rename('a');
    await act(async () => void (await Promise.all([h.current.saving.flush(), h.current.saving.flush()])));
    expect(calls).toHaveLength(1);
  });
});

describe('an error in a form', () => {
  it('stays inside its panel, and the next panel works again', () => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const Broken = (): JSX.Element => {
      throw new Error('broken');
    };
    const el = document.createElement('div');
    const root = createRoot(el);
    const show = (key: string, child: JSX.Element): void => act(() => root.render(<><b>canvas</b><Contain key={key} fallback="sorry">{child}</Contain></>));
    show('a', <Broken />);
    expect(el.textContent).toBe('canvassorry');
    show('b', <i>form</i>);
    expect(el.textContent).toBe('canvasform');
    vi.restoreAllMocks();
  });
});
