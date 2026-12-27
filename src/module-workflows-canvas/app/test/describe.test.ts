/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { describeStep, nameOfAction, withOwnName } from '../src/flow/describe';
import { loadOptionNames, optionName, resetOptionNames, usedOptions } from '../src/flow/optionNames';
import type { ConfigField, StepNode } from '../src/types';
import { action, makeConfig } from './support';

const { form, cases } = JSON.parse(readFileSync(resolve(__dirname, '../../../module-workflows/Test/Unit/Model/Definition/_files/step_names.json'), 'utf8')) as {
  form: ConfigField[];
  cases: Record<string, { settings: Record<string, unknown>; title: string | null }>;
};

const step = (code: string, config: Record<string, unknown>): StepNode => ({ type: 'action', action: code, config, next: null });

describe('what a step is called', () => {
  afterEach(() => {
    resetOptionNames();
    vi.unstubAllGlobals();
  });

  it.each(Object.entries(cases))('has the same rule as StepNames of the server: %s', (_, { settings, title }) => {
    expect(nameOfAction(form, settings)?.title ?? null).toBe(title);
  });

  it('says what the title leaves out, also under an own name', () => {
    const stock = action({
      code: 'product.set_stock', label: 'Set Product Stock', group: 'Catalog',
      configForm: [{ name: 'sku', label: 'SKU', type: 'text' }, { name: 'qty', label: 'Quantity', type: 'text', kind: 'number', step_title: 'Set Stock to %1' }, { name: 'source', label: 'Source', type: 'text' }],
    });
    const config = makeConfig({ actionsMeta: [stock] });
    const card = describeStep(step('product.set_stock', { sku: '24-MB01', qty: '7' }), config);

    expect([card.title, card.text]).toEqual(['Set Stock to 7', 'SKU: 24-MB01']);
    expect(withOwnName(card, 'Loop 2: stock')).toMatchObject({ title: 'Loop 2: stock', kind: 'Set Stock to 7', text: 'SKU: 24-MB01' });
    expect(describeStep(step('product.set_stock', { qty: '{{ trigger.qty }}' }), config)).toMatchObject({ title: 'Set Product Stock', text: 'Quantity: [Qty]' });
  });

  it('says how many records a step gets at most, on a line of its own', () => {
    const find = action({ code: 'data.find_products', label: 'Get Products' });
    expect(describeStep(step('data.find_products', { limit: 1000 }), makeConfig({ actionsMeta: [find] })).text).toBe('All of them\nUp to 1,000 of them');
    expect(describeStep(step('data.find_products', { result: 'count', limit: 1 }), makeConfig({ actionsMeta: [find] })).text).toBe('Count all matches');
  });

  it('distinguishes rejection and outage policies without placing the request contents on the card', () => {
    const config = makeConfig({ actionsMeta: [action({ code: 'notify.webhook', label: 'Send HTTP Request' })] });
    const card = (values: Record<string, unknown>) => describeStep(step('notify.webhook', values), config).text;
    expect(card({
      url: 'https://supplier.example/orders/728?source=shop',
      body: '{"sku":"chair"}',
      method: 'OPTIONS',
      on_client_error: 'continue',
      on_server_error: 'retry',
    })).toBe('OPTIONS supplier.example\n4xx → Continue · 5xx/429 → Retry');
    expect(card({ on_server_error: 'retry', retry_window: 'day' })).toBe('POST\n5xx/429 → Retry · Up to 24 hours');
    expect(card({ on_client_error: 'fail', on_server_error: 'continue', retry_window: 'day' })).toBe('POST\n4xx → Stop · 5xx/429 → Continue');
    expect(card({ url: 'https://{{ steps.a.host }}/stock', on_server_error: 'fail' })).toBe('POST\n5xx/429 → Stop');
    expect(card({ url: 'https://supplier.example/stock', on_server_error: 'auto' })).toBe('POST supplier.example');
  });

  it('says which periods the sales report compares without showing hidden dates', () => {
    const config = makeConfig({ actionsMeta: [action({ code: 'data.sales_figures', label: 'Get Sales Figures', configForm: [
      { name: 'period', label: 'Period', type: 'select', default: 'yesterday', options: [{ value: 'yesterday', label: 'Yesterday' }] },
      { name: 'comparison', label: 'Compare with', type: 'select', options: [{ value: 'previous_period', label: 'Previous period' }] },
    ] })] });
    const summary = (values: Record<string, unknown>) => describeStep(step('data.sales_figures', values), config).text;
    expect(summary({ comparison: 'none', comparison_from: '2021-01-01' })).toBe('Yesterday');
    expect(summary({ comparison: 'previous_period' })).toBe('Yesterday\nvs. Previous period');
    expect(summary({ period: 'custom', from: '2025-01-01', to: '2025-03-31', comparison: 'custom',
      comparison_from: '2024-01-01', comparison_to: '2024-03-31' })).toBe('2025-01-01 – 2025-03-31\nvs. 2024-01-01 – 2024-03-31');
  });

  it('shows what was chosen by its name, and asks for each name once', async () => {
    const coupon = action({ code: 'marketing.coupon', label: 'Create a Coupon Code', configForm: [{ name: 'rule', label: 'Discount', type: 'select', options_search: { source: 'coupon_rules' } }, { name: 'once_per', label: 'Only one code per person', type: 'text' }] });
    const config = makeConfig({ actionsMeta: [coupon] });
    const steps = [step('marketing.coupon', { rule: '7' }), step('marketing.coupon', { rule: '7' }), step('marketing.coupon', { rule: '{{ trigger.rule }}' })];
    const fetch = vi.fn(async () => new Response(JSON.stringify({ options: [{ value: '7', label: '15% off' }] })));
    vi.stubGlobal('fetch', fetch);

    expect(describeStep(steps[0], config).text).toBe('');
    await loadOptionNames(config, usedOptions(steps, config));
    await loadOptionNames(config, usedOptions(steps, config));

    expect(fetch).toHaveBeenCalledTimes(1);
    expect(optionName('coupon_rules', '7')).toBe('15% off');
    expect(describeStep(steps[0], config).text).toBe('15% off');
    // A value alone doesn't say what it's for
    expect(describeStep(step('marketing.coupon', { rule: '7', once_per: '{{ trigger.customer_email }}' }), config).text).toBe('15% off · Only one code per person: [Customer email]');
  });

  it('says who decides', async () => {
    const config = makeConfig({ approvalsAvailable: true });
    const ask = (settings: object): StepNode => ({ type: 'approval', config: { title: 'Release it?', timeout: 'P1D', ...settings } });
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ options: [{ value: 'dora', label: 'Dora Test (dora)' }] }))));
    await loadOptionNames(config, usedOptions([ask({ assignee_user: 'dora' })], config));

    expect([{}, { assignee_role: 'Sales' }, { assignee_user: 'dora' }].map((settings) => describeStep(ask(settings), config).text)).toEqual([
      'Release it?', 'Release it?\nWho decides: Sales', 'Release it?\nWho decides: Dora Test (dora)',
    ]);
  });

  it('knows the form of a step that somebody may only look at', () => {
    const cancel = action({ code: 'order.cancel', label: 'Cancel Order', configForm: [{ name: 'reason', label: 'Reason', type: 'text' }] });
    expect(describeStep(step('order.cancel', { reason: 'Too late' }), makeConfig({ actionsToRead: [cancel] })).text).toBe('Too late');
  });
});
