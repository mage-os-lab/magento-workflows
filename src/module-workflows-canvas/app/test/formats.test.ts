/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { beforeEach, describe, expect, it } from 'vitest';
import { columnsOf, formatLabel, formatsOf, headingOf, isSameFormat, kindOf, linkFormat, linkText, parseChip, setShopFormat, tableOf, usualFormat, writeChip } from '../src/flow/formats';
import type { Variable } from '../src/flow/variables';

const value = (path: string, sample: string | null = null, more: Partial<Variable> = {}): Variable => ({ path, label: path, group: 'Order', common: true, type: 'text', sample, ...more });
const total = value('trigger.grand_total', '1234.5000');
const created = value('trigger.created_at', '2026-12-24 23:30:00');
const items = value('trigger.items', null, { type: 'list', columns: ['sku', 'name', 'qty'], column_labels: { sku: 'SKU', name: 'Name', qty: 'Quantity' } });
const all = [total, created, items, value('trigger.order_currency_code', 'CHF')];
const plain = (text?: string): string | undefined => text?.replace(/[\u00a0\u202f]/g, ' ');

beforeEach(() => setShopFormat({ locale: 'de-DE', timezone: 'Europe/Berlin', currency: 'EUR' }));

describe('formats of values', () => {
  it('knows prices, dates and lists', () => {
    const kinds = (paths: string[], sample: string | null = null): string[] => paths.map((p) => kindOf(value(p, sample)));
    expect(kinds(['trigger.grand_total', 'item.price', 'trigger.base_shipping_amount', 'steps.s1.refund_amount'])).toEqual(Array(4).fill('money'));
    expect(kinds(['trigger.total_qty_ordered', 'trigger.tax_class_id', 'item.discount_percent', 'trigger.shipping_method', 'trigger.discount_description'])).toEqual(Array(5).fill('text'));
    expect(kinds(['trigger.grand_total'], 'n/a')).toEqual(['text']);
    expect(kinds(['steps.a.comparison_after_refunds', 'steps.a.after_refunds_change', 'steps.a.revenue_change'])).toEqual(Array(3).fill('money'));
    expect(kinds(['steps.a.revenue_change_percent', 'steps.a.orders_change'])).toEqual(['text', 'text']);
    expect([created, value('trigger.updated_at'), value('trigger.customer_dob', '1990-05-01'), value('trigger.dob'), items].map(kindOf)).toEqual(['time', 'time', 'date', 'date', 'list']);
  });

  it('shows examples for other programs the way the shop writes them', () => {
    const examples = (v: Variable): Record<string, string | undefined> => Object.fromEntries(formatsOf(v, all, false).map((f) => [f.filter, plain(f.example)]));
    expect(examples(total)).toEqual({ '': '1234.5000', 'money: trigger.order_currency_code': '1.234,50 CHF', 'round: 2': '1234.50', round: '1235' });
    // 23:30 UTC is already Christmas Day in the shop
    expect(examples(created)).toMatchObject({ 'date: "medium"': '25.12.2026', 'date: "long"': '25. Dezember 2026', 'date: "time"': '00:30' });
    expect(examples(value('trigger.dob', '1990-05-01'))).toMatchObject({ 'date: "medium"': '01.05.1990' });
    expect(formatsOf(items, all)[0]).toMatchObject({ filter: 'map: "name" | join: ", "', label: 'Name, separated by commas' });
  });

  it('starts with what people expect in an email', () => {
    expect([total, created, items, value('trigger.status', 'pending')].map((v) => usualFormat(v, all))).toEqual(['', '', 'map: "name" | join: ", "', '']);
    expect(formatsOf(value('trigger.base_grand_total', '5.0000'), all, false)[1].filter).toBe('money');
  });

  it('needs no filter where the server says how a value reads', () => {
    const price = value('trigger.grand_total', '$1,234.50', { raw: '1234.5000', kind: 'money' });
    const time = value('trigger.created_at', 'Dec 25, 2026, 12:30 AM', { raw: '2026-12-24 23:30:00', kind: 'time' });
    const products = value('trigger.items', '2 × Bag (B-1)', { type: 'list', kind: 'list', usual_line: '[qty] × [name] ([sku])', usual_columns: 'name: Name, sku: SKU' });

    expect([price, time, products, value('trigger.country', 'Germany', { raw: 'DE', kind: 'country' })].map((v) => usualFormat(v, all))).toEqual(['', '', 'lines: "[qty] × [name] ([sku])"', '']);
    expect(formatsOf(price, all).map((f) => [f.filter, f.label, f.example])).toEqual([['', 'Price', '$1,234.50'], ['round: 2', 'Number with 2 decimals', '1234.50'], ['round', 'Whole number', '1235']]);
    // Another program gets the plain value unless you ask for more
    expect(formatsOf(price, all, false)[0]).toMatchObject({ label: 'As it is', example: '1234.5000' });
    expect(formatsOf(products, all).slice(0, 2)).toEqual([
      { filter: 'lines: "[qty] × [name] ([sku])"', label: 'One per line', example: '2 × Bag (B-1)' },
      { filter: 'table: "name: Name, sku: SKU"', label: 'Table', example: 'Name, SKU' },
    ]);
  });

  it('turns a link into a button with a text of its own', () => {
    const link = value('trigger.cart_url', 'https://shop.test/cart');
    expect(formatsOf(link, all).map((f) => f.label)).toEqual(['Button', 'Link in the text', 'Web address']);
    expect(formatsOf(link, all, false).map((f) => f.label)).toEqual(['As it is', 'Button']);
    // The server knows a fitting text. A subject has no place for a button
    const cart = value('trigger.cart_url', '', { kind: 'link', format: 'button: "Open my cart"' });
    expect([usualFormat(cart, all), usualFormat(cart, all, false), usualFormat(link, all)]).toEqual(['button: "Open my cart"', '', 'button: "Open"']);
    expect(formatLabel('button: "Open my cart"', link, all)).toBe('Button “Open my cart”');
    expect(isSameFormat('button: "Open"', 'button: "Open my cart"')).toBe(true);
    expect(linkText(linkFormat('Say "yes" | {now}', 'button'))).toBe('Say yes  now');
    expect(linkText('round: 2')).toBeNull();
    expect(formatLabel('date: "Y-m-d"', created, all)).toBe('Other date format');
  });

  it('shows the link to unsubscribe as words in the text, unless somebody wants a button', () => {
    const link = value('trigger.unsubscribe_url', '', { kind: 'link', format: 'link: "Unsubscribe"' });
    expect(usualFormat(link, all)).toBe('link: "Unsubscribe"');
    expect(formatsOf(link, all).map((f) => f.filter)).toEqual(['link: "Unsubscribe"', 'button: "Unsubscribe"', '']);
    expect(formatLabel('link: "No more emails"', link, all)).toBe('Link “No more emails”');
    expect(isSameFormat('link: "Unsubscribe"', 'button: "Unsubscribe"')).toBe(false);
  });

  it('knows a picture, which is no web address to click', () => {
    const picture = value('trigger.image_url', 'https://shop.test/bag.jpg', { kind: 'picture' });
    expect(formatsOf(picture, all)).toEqual([{ filter: '', label: 'Picture', example: '' }]);
    expect(usualFormat(picture, all)).toBe('');
  });

  it('says nothing about a price that reads like a price', () => {
    const price = value('trigger.grand_total', '$1,234.50', { raw: '1234.5000', kind: 'money' });
    expect(['', 'money: trigger.order_currency_code', 'number: 2', 'round'].map((f) => formatLabel(f, price, all))).toEqual(['', '', 'Number with 2 decimals', 'Whole number']);
    expect(formatLabel('table: "name: What"', items, all)).toBe('Table');
    expect(formatLabel('count', items, all)).toBe('how many');
    expect(formatLabel('lower', { ...created, path: 'trigger.customer_email', kind: 'text' }, all)).toBe('Small letters');
    expect([isSameFormat('', 'money'), isSameFormat('', 'money', false)]).toEqual([true, false]);
  });

  it('reads and writes the engine’s syntax', () => {
    for (const raw of ['{{ trigger.status }}', '{{ trigger.created_at | date: "d.m.Y | H" }}', '{{ trigger.items | map: "name" | join: ", " }}', '{{ trigger.items | lines: "[qty] × [name] ([sku])" }}', '{{ trigger.firstname | capitalize | default: "there" }}']) {
      expect(writeChip(parseChip(raw) as NonNullable<ReturnType<typeof parseChip>>)).toBe(raw);
    }
    expect(parseChip("{{trigger.firstname|default:'you'}}")).toEqual({ path: 'trigger.firstname', format: '', fallback: 'you' });
    expect(writeChip({ path: 'a.b', format: '', fallback: 'the "best" one’s {x}|' })).toBe('{{ a.b | default: \'the "best" one’s x\' }}');
    expect(parseChip('{{ nonsense here }}')).toBeNull();
  });

  it('names known formats and shows no code for others', () => {
    expect(formatLabel("date:'long'", created, all)).toBe('Long date');
    expect(formatLabel('date: "d.m."', created, all)).toBe('Other date format');
    expect(formatLabel('truncate: 20', created, all)).toBe('own format');
    expect(formatLabel('size', items, all)).toBe('how many');
    expect(formatLabel('map: "sku" | join: ", "', items, all)).toBe('SKU, separated by commas');
  });

  it('shows the totals of an order as a table or as lines, there is nothing to count', () => {
    const totals = value('trigger.totals', 'Subtotal: $45.00, Total: $50.00', { type: 'list', kind: 'record', usual_line: '', usual_columns: 'subtotal: Subtotal, total: Total' });
    expect(formatsOf(totals, all).map((f) => [f.filter, f.label])).toEqual([
      ['table: "subtotal: Subtotal, total: Total"', 'Table'],
      ['lines: "subtotal: Subtotal, total: Total"', 'One per line'],
    ]);
  });

  it('reads and writes the columns of a table', () => {
    const columns = [{ name: 'name', heading: 'What: exactly' }, { name: 'qty', heading: '' }];
    expect(columnsOf('table: "name: What: exactly, qty"')).toEqual(columns);
    expect(tableOf(columns)).toBe('table: "name: What: exactly, qty"');
    expect(columnsOf('lines: "[name]"')).toBeNull();
    // A comma would start the next column
    expect(headingOf('Price, net: "EUR"')).toBe('Price net EUR');
  });
});
