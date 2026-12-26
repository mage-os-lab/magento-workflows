/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { knownNodeMetas, loadNodeMeta, resetConditionMetaCache } from '../src/conditionsClient';
import type { NodeMeta } from '../src/conditionTree';
import { makeConfig } from './support';

/** The conditionMeta endpoint answers {success, root, node}. */

const NODE: NodeMeta = {
  type: 'MageOS\\Workflows\\Model\\Rule\\Condition\\Order\\Combine',
  kind: 'combine',
  label: 'Conditions Combination',
  new_children: [
    {
      label: 'Order Attribute',
      options: [
        {
          value: 'MageOS\\Workflows\\Model\\Rule\\Condition\\Order\\Attribute|grand_total',
          label: 'Grand Total',
        },
      ],
    },
  ],
  aggregators: [
    { value: 'all', label: 'ALL' },
    { value: 'any', label: 'ANY' },
  ],
};

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status });
}

const ROOT = { success: true, root: NODE.type, node: NODE };

/** Every request gets the next answer, the last one again and again. */
function shop(...answers: Array<Response | Error>): ReturnType<typeof vi.fn> {
  const fetch = vi.fn(async () => {
    const answer = answers.length > 1 ? (answers.shift() as Response | Error) : answers[0];
    if (answer instanceof Error) {
      throw answer;
    }
    return answer.clone();
  });
  vi.stubGlobal('fetch', fetch);
  return fetch;
}

beforeEach(() => resetConditionMetaCache());
afterEach(() => vi.unstubAllGlobals());

describe('what the shop knows about conditions', () => {
  it('asks for the group everything starts with by the record alone', async () => {
    const fetch = shop(jsonResponse(ROOT));
    expect((await loadNodeMeta(makeConfig(), 'sales_order', ''))?.kind).toBe('combine');
    expect(fetch.mock.calls[0][0]).toBe('/conditionMeta?entity_type=sales_order');
  });

  it('asks for it once, by either of its names', async () => {
    const fetch = shop(jsonResponse(ROOT));
    await loadNodeMeta(makeConfig(), 'sales_order', NODE.type);
    await loadNodeMeta(makeConfig(), 'sales_order', '');
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(knownNodeMetas('sales_order')[NODE.type]).toEqual(NODE);
  });

  it('asks once for conditions of the same kind', async () => {
    const fetch = shop(jsonResponse(ROOT));
    await Promise.all([loadNodeMeta(makeConfig(), 'sales_order', NODE.type), loadNodeMeta(makeConfig(), 'sales_order', NODE.type)]);
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it('asks for every kind of record', async () => {
    const fetch = shop(jsonResponse(ROOT));
    await loadNodeMeta(makeConfig(), 'sales_order', '');
    await loadNodeMeta(makeConfig(), 'customer', '');
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(knownNodeMetas('quote')).toEqual({});
  });

  it('keeps a “no”', async () => {
    const fetch = shop(jsonResponse({ success: false, error: 'Unknown condition type.' }, 400));
    expect(await loadNodeMeta(makeConfig(), 'sales_order', '')).toBeNull();
    expect(await loadNodeMeta(makeConfig(), 'sales_order', '')).toBeNull();
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it.each([
    ['an error of the shop', jsonResponse({ success: false, error: 'boom' }, 500)],
    ['a lost connection', new TypeError('Failed to fetch')],
    ['the sign-in page', new Response('<html>login</html>')],
  ])('fails after %s, and asks again the next time', async (_, answer) => {
    shop(answer, jsonResponse(ROOT));
    await expect(loadNodeMeta(makeConfig(), 'sales_order', '')).rejects.toThrow();
    expect(knownNodeMetas('sales_order')).toEqual({});
    expect(await loadNodeMeta(makeConfig(), 'sales_order', '')).toEqual(NODE);
  });
});

describe('asks only for what the shop has', () => {
  const ORDER = 'MageOS\\WorkflowsSales\\Order\\';
  const shop: Record<string, Partial<NodeMeta>> = {
    '': { type: `${ORDER}Combine`, kind: 'combine', new_children: [{ label: '', options: [{ value: `${ORDER}Attribute|status`, label: 'Status' }, { value: `${ORDER}Items`, label: 'Items' }, { value: `${ORDER}Related`, label: 'Related' }] }] },
    [`${ORDER}Attribute`]: { kind: 'leaf' },
    [`${ORDER}Items`]: { kind: 'combine', new_children: [{ label: '', options: [{ value: `${ORDER}Item|sku`, label: 'SKU' }] }] },
    [`${ORDER}Related`]: { kind: 'related', relations: [{ value: 'customer', label: 'Customer', new_children: [{ label: '', options: [{ value: 'Customer\\Attribute|email', label: 'Email' }] }] }] },
    'Customer\\Attribute': { kind: 'leaf' },
  };
  const asked: string[] = [];
  const answer = async (url: string): Promise<Response> => {
    const params = new URL(url, 'https://shop.test').searchParams;
    const type = params.get('node_type') ?? '';
    asked.push(type);
    const node = shop[type];
    return node ? jsonResponse({ success: true, root: `${ORDER}Combine`, node: { type, label: '', ...node } }) : jsonResponse({ success: false }, 400);
  };
  const has = async (type: string, entity = 'sales_order', config = makeConfig()): Promise<boolean> => (await loadNodeMeta(config, entity, type)) !== null;
  beforeEach(() => {
    asked.length = 0;
    vi.stubGlobal('fetch', answer);
  });

  it('knows from the menus which conditions there are', async () => {
    expect(await has(`${ORDER}Attribute`)).toBe(true);
    expect(await has(`${ORDER}Items`)).toBe(true);
    expect(await has(`${ORDER}Item`)).toBe(false); // offered, but this shop has nothing about it
    expect(asked).toEqual(['', `${ORDER}Attribute`, `${ORDER}Items`, `${ORDER}Item`]);
  });

  it('finds conditions of a related record', async () => {
    expect(await has('Customer\\Attribute')).toBe(true);
    expect(asked).toEqual(['', `${ORDER}Items`, `${ORDER}Related`, 'Customer\\Attribute']);
  });

  it('sends nothing about a condition of a switched-off extension', async () => {
    expect(await has('MageOS\\WorkflowsLoyalty\\Points')).toBe(false);
    expect(asked).not.toContain('MageOS\\WorkflowsLoyalty\\Points');
  });

  it('sends nothing about records and searches of a switched-off extension', async () => {
    const config = makeConfig({ actions: { 'data.find_orders': { label: 'Find Orders', group: 'Data' } } });
    expect(await has('', 'gift_card', config)).toBe(false);
    expect(await has('', 'data.find_gift_cards', config)).toBe(false);
    expect(asked).toEqual([]);
    expect(await has('', 'data.find_orders', config)).toBe(true);
  });
});
