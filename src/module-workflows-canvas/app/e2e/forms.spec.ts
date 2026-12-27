/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Page } from '@playwright/test';
import { check, comment, conditionsOf, config, coupon, EditorPage, hold, ORDER } from './page';

/** Filling in a step: calm, and always ready for the next word. */

test('a form stands still, and says what is missing where it is missing', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('http request');
  const tops = (): Promise<number[]> => page.locator('.wfe-panel [data-field]').evaluateAll((fields) => fields.map((f) => f.getBoundingClientRect().top));
  const address = page.getByRole('textbox', { name: 'Address' });
  const field = page.locator('[data-field=url]');
  await expect(address).toBeFocused();
  await expect(field).not.toContainText('Please');
  const before = await tops();

  // Left empty
  await page.locator('.wfe-panel h2').click();
  await expect(field).toContainText('Please fill this in.');
  await expect(editor.card('Send HTTP Request')).toContainText('Fill in: Address');
  expect(await tops()).toEqual(before);

  await address.click();
  await page.keyboard.type('https://example.com');
  await expect(field).not.toContainText('Please');
  await expect(editor.card('Send HTTP Request')).not.toContainText('Needs attention');
  expect(await tops()).toEqual(before);
});

test('puts the cursor into what was just added', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps({ s1: hold() }, 's1', { triggerType: 'schedule', triggerRef: '0 9 * * *' });
  await editor.card('Every day').click();
  await page.getByRole('button', { name: 'Add another time' }).click();
  await expect(page.getByRole('combobox', { name: 'How often' }).last()).toBeFocused();
  await expect(page.getByRole('combobox', { name: 'How often' })).toHaveCount(2);
});

test('sets up a schedule with the keyboard alone', async ({ page }) => {
  await new EditorPage(page).open();
  await expect(page.getByRole('textbox', { name: 'Search', exact: true })).toBeFocused();
  await page.keyboard.type('every day');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Nothing, just run the steps once' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Add the first step' })).toBeFocused();
  await page.keyboard.press('Tab'); // Close
  await page.keyboard.press('Tab'); // Choose another start
  await page.keyboard.press('Tab');
  const frequency = page.getByRole('combobox', { name: 'How often' });
  await expect(frequency).toBeFocused();
  await page.keyboard.press('ArrowDown'); // Every weekday
  await page.keyboard.press('ArrowDown'); // Every week
  await page.keyboard.press('ArrowDown'); // Every month
  await expect(frequency).toHaveValue('month');
  const day = page.getByRole('spinbutton', { name: 'On day' });
  // The number of tab stops inside a native time field depends on the locale.
  for (let i = 0; i < 6 && !(await day.evaluate((input) => input === document.activeElement)); i++) {
    await page.keyboard.press('Tab');
  }
  await expect(day).toBeFocused();
  await page.keyboard.press('End');
  await page.keyboard.press('Backspace');
  await page.keyboard.type('5');
  await expect(day).toHaveValue('5');
});

test('a check waits for its first condition, also while the conditions are still loading', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await page.route('**/__conditionMeta*', async (route) => {
    await new Promise((done) => setTimeout(done, 300));
    await route.fallback();
  });
  await editor.startWith('Order Created');
  await editor.add('check');
  await expect(page.getByRole('button', { name: 'Add condition' })).toBeFocused();
  await page.keyboard.type('status');
  await expect(page.getByRole('combobox', { name: 'Add condition' })).toHaveValue('status');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('combobox', { name: 'Value for Order Status' })).toBeFocused();
});

test('a field stays as high as it is when it’s empty and has the cursor', async ({ page }) => {
  const editor = await new EditorPage(page).open({ actionsMeta: config.actionsMeta.map((a) => ('code' in a && a.code === 'notify.webhook' ? { ...a, configForm: [{ name: 'url', label: 'Address', type: 'text', required: true, placeholder: 'An example that is far too long for the width of this field, so it ends with dots' }, { name: 'note', label: 'Note', type: 'text' }] } : a)) });
  await editor.startWith('Order Created');
  await editor.add('http request');
  const height = async (name: string): Promise<number | undefined> => (await page.getByRole('textbox', { name }).boundingBox())?.height;
  await expect(page.getByRole('textbox', { name: 'Address' })).toBeFocused();
  expect(await height('Address')).toBe(await height('Note'));
});

test('marks the first overlong wait on a path and clears it when the merchant shortens it', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps({
    s1: { type: 'delay', config: { duration: 'P60D' }, next: 's2' },
    s2: { type: 'delay', config: { duration: 'P32D', follow_changes: true }, next: 's3' },
    s3: comment('Send a reminder'),
  }, 's1', {}, { limits: { waitDays: 365, pathWaitDays: 91 } });
  await expect(editor.card('Wait 60 days')).not.toContainText('Needs attention');
  await expect(editor.card('Wait 32 days')).toContainText('Needs attention');
  await editor.card('Wait 32 days').click();
  await expect(page.locator('[data-field=duration]')).toContainText('more than 91 days');
  await expect(page.locator('.wfe-panel')).toContainText('Other branches count separately.');
  await page.getByRole('spinbutton', { name: 'Wait' }).fill('31');
  await page.locator('.wfe-panel h2').click();
  await expect(editor.card('Wait 31 days')).not.toContainText('Needs attention');
  const stored = await editor.saved();
  expect(stored.steps.s2.config).toEqual({ duration: 'P31D', follow_changes: true });
});

test('says how long a wait can be, and stays below that', async ({ page }) => {
  const editor = await new EditorPage(page).open({ limits: { waitDays: 365 } });
  await editor.startWith('Order Created');
  await editor.add('wait for some time');
  await expect(page.getByRole('spinbutton', { name: 'Wait' })).toBeFocused();
  await page.keyboard.type('9999');
  await expect(page.locator('[data-field=duration]')).toContainText('At most 365 days');
  await expect(page.getByRole('spinbutton', { name: 'Wait' })).toHaveValue('9999');
  await expect(editor.card('Wait 365 days')).toBeVisible();
  await page.locator('.wfe-panel h2').click();
  await expect(page.getByRole('spinbutton', { name: 'Wait' })).toHaveValue('365');
  await expect(page.getByRole('combobox', { name: 'Unit' })).toHaveValue('days');
});

async function salesEditor(page: Page): Promise<EditorPage> {
  const report = { ...config.actionsMeta[1], code: 'data.sales_figures', label: 'Get Sales Figures', configForm: [
    { name: 'period', label: 'Period', type: 'select', options: [{ value: 'yesterday', label: 'Yesterday' }, { value: 'last_7_days', label: 'Last 7 days' }] },
    { name: 'comparison', label: 'Compare with', type: 'select', options: [{ value: 'none', label: 'None' }, { value: 'previous_period', label: 'Previous period' }] },
    { name: 'conditions', label: 'Only orders that match', type: 'conditions', entity: 'data.find_orders' },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, report],
    actions: {
      ...config.actions,
      'data.sales_figures': { label: 'Get Sales Figures', group: 'Sales' },
      'data.find_orders': { label: 'Get Orders', group: 'Sales' },
    },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount', salesPreview: '/__salesPreview' },
  });
  await editor.startWith('Order Created');
  await editor.add('get sales figures');
  return editor;
}

const sales = {
  currency: 'USD',
  selected: { from: 'Dec 18, 2026', to: 'Dec 24, 2026', orders: '2', revenue: '$100.00', refunded: '$5.00', afterRefunds: '$95.00', average: '$50.00' },
  comparison: { from: 'Dec 11, 2026', to: 'Dec 17, 2026', orders: '1', revenue: '$80.00', refunded: '$10.00', afterRefunds: '$70.00', average: '$80.00' },
  change: { revenue: '$20.00', afterRefunds: '$25.00', percent: '25%' },
};

test('a sales query previews only the selected columns and keeps the filters when switching back', async ({ page }) => {
  const report = { ...config.actionsMeta[1], code: 'data.sales_report', label: 'Group Sales and Payments', configForm: [
    { name: 'report_mode', label: 'Build the report with', type: 'select', default: 'fields',
      options: [{ value: 'fields', label: 'Report settings' }, { value: 'query', label: 'Analytics query' }] },
    { name: 'query', label: 'Analytics query', type: 'textarea', depends: { report_mode: ['query'] }, content: 'literal',
      placeholder: 'FROM sales SHOW total_sales, orders DURING last_month',
      analytics: { datasets: ['sales', 'payments'], measures: ['orders', 'total_sales'], aliases: { total_sales: 'after_refunds' }, filters: ['status'], groups: ['day'], dated: true } },
    { name: 'period', label: 'Period', type: 'select', default: 'last_month', depends: { report_mode: ['fields'] },
      options: [{ value: 'last_month', label: 'Last month' }] },
    { name: 'conditions', label: 'Only orders that match', type: 'conditions', entity: 'data.find_orders' },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, report],
    actions: { ...config.actions, 'data.sales_report': { label: 'Group Sales and Payments', group: 'Sales' } },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, salesPreview: '/__salesPreview' },
  });
  const posted: URLSearchParams[] = [];
  await page.route('**/__salesPreview', (route) => {
    posted.push(new URLSearchParams(route.request().postData() ?? ''));
    return route.fulfill({ json: { columns: ['Revenue after refunds', 'Orders'], rows: [{ cells: ['$58.00', '2'] }], total: 1,
      currency: 'USD', from: 'Mar 1', to: 'Mar 31' } });
  });
  await editor.startWith('Order Created');
  await editor.add('group sales and payments');
  const mode = page.getByRole('combobox', { name: 'Build the report with' });
  await mode.selectOption('query');
  await expect(page.getByRole('combobox', { name: 'Period' })).toHaveCount(0);
  await page.getByText('Available fields and examples').click();
  await expect(page.locator('.wfe-query dl')).toContainText('sales, payments');
  await expect(page.locator('.wfe-query details')).toContainText('SHOW orders AS result');
  await expect(page.locator('.wfe-query details')).toContainText('LIMIT 10 OFFSET 10');
  await page.getByRole('button', { name: 'Use this example' }).click();
  const text = page.getByRole('textbox', { name: 'Analytics query' });
  await expect(text).toHaveValue('FROM sales\nSHOW total_sales, orders\nDURING last_month');
  expect(posted).toHaveLength(0);
  await page.getByRole('button', { name: 'Preview report' }).click();
  await expect(page.getByRole('row', { name: '58.00 2' }).first()).toBeVisible();
  expect(JSON.parse(posted[0].get('report')!)).toEqual({ grouped: 'sales', websites: [2],
    settings: { report_mode: 'query', query: await text.inputValue(), conditions: '' } });
  await page.keyboard.press('Escape');
  await text.fill('FROM sales SHOW orders SINCE today');
  await expect(page.getByText('58.00')).toHaveCount(0);
  await mode.selectOption('fields');
  await expect(page.getByRole('combobox', { name: 'Period' })).toHaveValue('last_month');
});

test('a grouped report shows the ranked rows, respects the draft scope and drops stale results', async ({ page }) => {
  const report = { ...config.actionsMeta[1], code: 'data.product_report', label: 'Group Ordered Products', configForm: [
    { name: 'group_by', label: 'One row per', type: 'select', default: 'sku', options: [{ value: 'sku', label: 'SKU' }] },
    { name: 'sort', label: 'Rank by', type: 'select', default: 'quantity', options: [{ value: 'quantity', label: 'Quantity ordered' }, { value: 'orders', label: 'Orders' }] },
    { name: 'direction', label: 'Start with', type: 'select', default: 'desc', options: [{ value: 'desc', label: 'Highest' }] },
    { name: 'period', label: 'Period', type: 'select', default: 'yesterday', options: [{ value: 'yesterday', label: 'Yesterday' }] },
    { name: 'limit', label: 'Maximum rows', type: 'integer', default: '10' },
    { name: 'conditions', label: 'Only orders that match', type: 'conditions', entity: 'data.find_orders' },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, report],
    actions: { ...config.actions, 'data.product_report': { label: 'Group Ordered Products', group: 'Sales' } },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount', salesPreview: '/__salesPreview' },
  });
  const posted: URLSearchParams[] = [];
  await page.route('**/__salesPreview', (route) => {
    posted.push(new URLSearchParams(route.request().postData() ?? ''));
    return route.fulfill({ json: {
      rows: Array.from({ length: 7 }, (_, i) => ({ label: 'SKU-' + i, value: String(20 - i), number: 20 - i })),
      total: 14, from: 'Dec 5', to: 'Dec 5', currency: '', metric: 'quantity',
    } });
  });
  await editor.startWith('Order Created');
  await editor.add('group ordered products');
  expect(posted).toHaveLength(0);
  await page.getByRole('button', { name: 'Preview report' }).click();
  await expect(page.getByText('Showing 5 of 14 groups')).toBeVisible();
  expect(JSON.parse(posted[0].get('report')!)).toMatchObject({ grouped: 'products', websites: [2], settings: { limit: '10', group_by: 'sku', sort: 'quantity' } });
  await page.getByRole('button', { name: 'Larger view' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('row', { name: 'SKU-6 14' })).toBeVisible();
  await page.keyboard.press('Escape');
  await page.getByRole('combobox', { name: 'Rank by' }).selectOption('orders');
  await expect(page.getByRole('table', { name: 'Dec 5' })).toHaveCount(0);
  expect(editor.posted.map((p) => p.kind)).not.toContain('matchCount');
});

test('inventory has a separate preview without order access or a date range', async ({ page }) => {
  const report = { ...config.actionsMeta[1], code: 'data.inventory_report', label: 'Group Inventory', configForm: [
    { name: 'group_by', label: 'One row per', type: 'select', default: 'sku', options: [{ value: 'sku', label: 'SKU' }] },
    { name: 'sort', label: 'Rank by', type: 'select', default: 'quantity', options: [{ value: 'quantity', label: 'Quantity on hand' }, { value: 'orders', label: 'Orders' }] },
    { name: 'direction', label: 'Start with', type: 'select', default: 'desc', options: [{ value: 'desc', label: 'Highest' }] },
    { name: 'limit', label: 'Maximum rows', type: 'integer', default: '10' },
    { name: 'conditions', label: 'Only stock that matches', type: 'conditions', entity: 'data.find_stock' },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, report],
    actions: { ...config.actions, 'data.inventory_report': { label: 'Group Inventory', group: 'Sales' } },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount', inventoryPreview: '/__inventoryPreview' },
  });
  await page.route('**/__inventoryPreview', (route) => {
    const report = JSON.parse(new URLSearchParams(route.request().postData() ?? '').get('report')!);
    expect(report).toMatchObject({ grouped: 'inventory', websites: [2], settings: { limit: '10', group_by: 'sku' } });
    expect(report.settings).not.toHaveProperty('period');
    return route.fulfill({ json: {
      rows: [{ label: 'SKU-A', value: '3.25', number: 3.25 }],
      total: 1, from: '', to: '', currency: '', metric: 'quantity',
    } });
  });
  await editor.startWith('Order Created');
  await editor.add('group inventory');
  await page.getByRole('button', { name: 'Preview report' }).click();
  await expect(page.getByRole('table', { name: 'Current inventory' })).toContainText('SKU-A');
  await page.getByRole('button', { name: 'Larger view' }).click();
  await expect(page.getByRole('dialog', { name: 'Inventory preview' })).toContainText('3.25');
  expect(editor.posted.map((p) => p.kind)).not.toContain('matchCount');
});

test('visit previews use only a period and an audience, clearing the report when the audience changes', async ({ page }) => {
  const report = { ...config.actionsMeta[1], code: 'data.product_visits', label: 'Group Product Visits', configForm: [
    { name: 'group_by', label: 'One row per', type: 'select', default: 'day', options: [{ value: 'day', label: 'Day' }] },
    { name: 'sort', label: 'Rank by', type: 'select', default: 'visits', options: [{ value: 'visits', label: 'Visits' }] },
    { name: 'direction', label: 'Start with', type: 'select', default: 'desc', options: [{ value: 'desc', label: 'Highest' }] },
    { name: 'limit', label: 'Maximum rows', type: 'integer', default: '10' },
    { name: 'period', label: 'Period', type: 'select', default: 'yesterday', options: [{ value: 'yesterday', label: 'Yesterday' }] },
    { name: 'audience', label: 'Include', type: 'select', default: 'all', options: [{ value: 'all', label: 'All' }, { value: 'guest', label: 'Guests' }] },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, report],
    actions: { ...config.actions, 'data.product_visits': { label: 'Group Product Visits', group: 'Catalog' } },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, productVisitsPreview: '/__productVisitsPreview' },
  });
  await page.route('**/__productVisitsPreview', (route) => {
    const report = JSON.parse(new URLSearchParams(route.request().postData() ?? '').get('report')!);
    expect(report).toMatchObject({ grouped: 'visits', websites: [2], settings: { audience: 'all', period: 'yesterday' } });
    expect(report.settings).not.toHaveProperty('conditions');
    return route.fulfill({ json: {
      rows: [{ label: '2024-06-07', value: '8', number: 8 }],
      total: 1, from: 'Jun 7', to: 'Jun 7', currency: '', metric: 'visits',
    } });
  });
  await editor.startWith('Order Created');
  await editor.add('group product visits');
  await page.getByRole('button', { name: 'Preview report' }).click();
  await expect(page.getByRole('table', { name: 'Jun 7' })).toContainText('2024-06-07');
  await page.getByRole('combobox', { name: 'Include' }).selectOption('guest');
  await expect(page.getByRole('table', { name: 'Jun 7' })).toHaveCount(0);
});

test('a sales preview uses the draft websites, refreshes on request and clears an outdated result', async ({ page }) => {
  const editor = await salesEditor(page);
  const posted: URLSearchParams[] = [];
  await page.route('**/__salesPreview', (route) => {
    posted.push(new URLSearchParams(route.request().postData() ?? ''));
    return route.fulfill({ json: sales });
  });
  const compare = page.getByRole('combobox', { name: 'Compare with' });
  await compare.selectOption('previous_period');
  expect(posted).toHaveLength(0);
  await page.getByRole('button', { name: 'Preview sales' }).click();
  const results = page.getByRole('table', { name: 'Sales in USD' });
  await expect(results.getByRole('row', { name: 'After refunds $95.00 $70.00' })).toBeVisible();
  expect(posted[0].get('form_key')).toBe(config.formKey);
  expect(JSON.parse(posted[0].get('report')!)).toMatchObject({ websites: [2], settings: { comparison: 'previous_period' } });
  await page.getByRole('button', { name: 'Larger view' }).click();
  await expect(page.getByRole('dialog')).toContainText('$20.00 (25%)');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('button', { name: 'Larger view' })).toBeFocused();
  await page.getByRole('button', { name: 'Refresh sales preview' }).click();
  await expect(page.getByRole('button', { name: 'Larger view' })).toBeVisible();
  expect(posted).toHaveLength(2);
  await compare.selectOption('none');
  await expect(results).toHaveCount(0);
  expect(posted).toHaveLength(2);
  expect(editor.posted.map((p) => p.kind)).not.toContain('test');
});

test('a pending sales request is not repeated and a change of period cancels it', async ({ page }) => {
  await salesEditor(page);
  let release!: () => void;
  const wait = new Promise<void>((resolve) => { release = resolve; });
  let calls = 0;
  await page.route('**/__salesPreview', async (route) => {
    calls += 1;
    await wait;
    await route.fulfill({ json: sales });
  });
  await page.getByRole('button', { name: 'Preview sales' }).click();
  const pending = page.getByRole('button', { name: 'Getting sales figures…' });
  await expect(pending).toBeDisabled();
  await pending.press('Enter');
  await expect.poll(() => calls).toBe(1);
  const aborted = page.waitForEvent('requestfailed', (request) => request.url().endsWith('/__salesPreview'));
  await page.getByRole('combobox', { name: 'Period' }).selectOption('last_7_days');
  await aborted;
  release();
  await expect(page.getByRole('button', { name: 'Preview sales' })).toBeEnabled();
  await expect(page.locator('.wfe-sales-figures')).toHaveCount(0);
  expect(calls).toBe(1);
});

test('on a short screen a sales preview can be retried, read in full and dismissed with Escape', async ({ page }) => {
  await salesEditor(page);
  await page.setViewportSize({ width: 320, height: 740 });
  let failed = false;
  await page.route('**/__salesPreview', (route) => {
    if (failed) return route.fulfill({ json: sales });
    failed = true;
    return route.fulfill({ status: 403, json: { error: 'You need permission to view sales.' } });
  });
  const preview = page.getByRole('button', { name: 'Preview sales' });
  await preview.click();
  await expect(page.getByRole('alert')).toContainText('You need permission to view sales.');
  await preview.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Sales preview' });
  await expect(dialog.getByText('Change after refunds')).toBeInViewport({ ratio: 1 });
  expect(await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth && node.scrollHeight <= node.clientHeight)).toBe(true);
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Refresh sales preview' })).toBeFocused();
});

test('a sales period never shows the count of all orders in the shop', async ({ page }) => {
  const editor = await salesEditor(page);
  await expect(page.getByRole('button', { name: 'Add condition' })).toBeVisible();
  await page.waitForTimeout(700);
  expect(editor.posted.map((p) => p.kind)).not.toContain('matchCount');
  expect(editor.posted.map((p) => p.kind)).not.toContain('salesPreview');
  await expect(page.locator('.wfe-matches')).toHaveCount(0);
});

test('a search uses the websites just chosen in Settings, including clearing them', async ({ page }) => {
  const find = { ...config.actionsMeta[1], code: 'data.find_orders', label: 'Get Orders',
    configForm: [{ name: 'conditions', label: 'Conditions', type: 'conditions', entity: 'data.find_orders' }] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, find],
    actions: { ...config.actions, 'data.find_orders': { label: 'Get Orders', group: 'Sales' } },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount' },
    workflowOptions: { ...config.workflowOptions, websites: [{ value: '1', label: 'Main store' }, { value: '2', label: 'Outlet' }] },
  });
  const requests = (): string[][] => editor.posted.filter((p) => p.kind === 'matchCount').map((p) => p.fields.getAll('website_ids[]'));
  await editor.startWith('Order Created');
  await editor.add('get orders');
  await expect.poll(requests).toEqual([[]]);
  for (const selected of [true, false]) {
    await page.getByRole('button', { name: 'More', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Settings' }).click();
    await page.getByRole('checkbox', { name: 'Outlet' }).setChecked(selected);
    await editor.card('Get Orders').click();
    await expect.poll(requests).toEqual(selected ? [[], ['2']] : [[], ['2'], []]);
  }
});

test('a count hides list settings and the warning about omitted records', async ({ page }) => {
  const find = { ...config.actionsMeta[1], code: 'data.find_orders', label: 'Get Orders', description: 'Shows individual orders.', configForm: [
    { name: 'result', label: 'What do you need?', type: 'select', default: 'records',
      options: [{ value: 'records', label: 'Records and total count' }, { value: 'count', label: 'Count only' }] },
    { name: 'conditions', label: 'Conditions', type: 'conditions', entity: 'data.find_orders' },
    { name: 'limit', label: 'Maximum', type: 'integer', default: '10', depends: { result: ['records'] } },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, find],
    actions: { ...config.actions, 'data.find_orders': { label: 'Get Orders', group: 'Sales' } },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount' },
  });
  await page.route('**/__matchCount', (route) => {
    const limit = new URLSearchParams(route.request().postData() ?? '').get('limit');
    return route.fulfill({ json: { count: 1824, more: false, warning: limit ? 'Some records are left out.' : null } });
  });
  await editor.startWith('Order Created');
  await editor.add('get orders');
  const maximum = page.getByLabel('Maximum');
  await expect(page.getByText('Shows individual orders.')).toBeVisible();
  await maximum.fill('3');
  const warning = page.getByText('Some records are left out.');
  await expect(warning).toBeVisible();
  const mode = page.getByRole('combobox', { name: 'What do you need?' });
  await mode.selectOption('count');
  await expect(page.getByText('Shows individual orders.')).toHaveCount(0);
  await expect(maximum).toHaveCount(0);
  await expect(warning).toHaveCount(0);
  await expect(page.getByText('Matches right now: 1,824')).toBeVisible();
  await expect(editor.card('Get Orders')).toContainText('Count all matches');
  await mode.selectOption('records');
  await expect(maximum).toHaveValue('3');
  await expect(warning).toBeVisible();
});

test('counts what a search finds without moving the form', async ({ page }) => {
  const find = { ...config.actionsMeta[1], code: 'data.find_orders', label: 'Get Orders', configForm: [{ name: 'conditions', label: 'Conditions', type: 'conditions', entity: 'data.find_orders' }, { name: 'limit', label: 'Maximum', type: 'text' }] };
  let answer = (): void => undefined;
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, find],
    actions: { ...config.actions, 'data.find_orders': { label: 'Get Orders', group: 'Sales' } },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount' },
  });
  await page.route('**/__matchCount', async (route) => {
    await new Promise<void>((done) => (answer = done));
    await route.fulfill({ json: { count: 1910, more: false, message: null, warning: 'The step takes the first 10.' } });
  });
  await editor.startWith('Order Created');
  await editor.add('get orders');
  await expect(page.getByRole('button', { name: 'Add condition' })).toBeFocused();
  const maximum = page.locator('[data-field=limit]');
  const before = await maximum.boundingBox();
  await page.waitForTimeout(700);
  answer();
  await expect(page.getByText('Matches right now: 1,910')).toBeVisible();
  await expect(page.getByText('The step takes the first 10.')).toBeVisible();
  expect((await maximum.boundingBox())?.x).toEqual(before?.x);
});

test('what few people need is folded away, until it matters', async ({ page }) => {
  const send = { ...config.actionsMeta[3], configForm: [
    { name: 'url', label: 'Address', type: 'text', required: true },
    { name: 'timeout', label: 'Give up after', type: 'text', kind: 'number', advanced: true, placeholder: '30' },
  ] };
  const editor = new EditorPage(page);
  await editor.openSteps({ s1: { type: 'action', action: 'notify.webhook', config: { url: 'https://example.com' }, next: null } }, 's1', {}, { actionsMeta: [...config.actionsMeta.slice(0, 3), send] });
  await editor.card('Send HTTP Request').click();
  const seconds = page.getByLabel('Give up after');
  await expect(seconds).toBeHidden();
  await page.getByText('More settings').click();
  await seconds.fill('soon');
  await page.keyboard.press('Escape');
  await expect(editor.card('Send HTTP Request')).toContainText('soon');

  // What is wrong or filled in is never hidden
  await editor.card('Send HTTP Request').click();
  await expect(seconds).toBeVisible();
});

test('says who decides, how often to ask again and what a rejection needs', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps({ s1: { type: 'approval', config: { title: 'Release it?', timeout: 'P1D' }, on_approved: null, on_rejected: null, on_timeout: null } });
  await editor.card('Release it?').click();
  const settings = async (): Promise<unknown> => (await editor.saved()).steps.s1.config;
  const who = page.locator('[data-field=assignee_role], [data-field=assignee_user]');
  await expect(who).toContainText('Everybody who may decide');
  await who.getByRole('button').click();
  await page.getByRole('option', { name: 'Administrators' }).click();
  await page.getByRole('switch', { name: 'A rejection needs a note' }).click();
  await page.getByRole('switch', { name: 'Can be decided together with others' }).click();
  await page.getByRole('switch', { name: 'Ask again if nobody has decided' }).click();
  // After a day nobody is asked again, because a day is all the time there is
  await expect(page.locator('[data-field=remind_every]')).toContainText('Nobody is asked again');
  await page.locator('[data-field=remind_every] select').selectOption('hours');
  await expect(page.locator('[data-field=remind_every]')).not.toContainText('Nobody is asked again');
  expect(await settings()).toEqual({ title: 'Release it?', timeout: 'P1D', assignee_role: 'Administrators', reject_needs_note: true, allow_bulk: false, remind_every: 'PT1H' });

  // A person instead of the role, never both. Enter counts, also while the shop is still looking.
  await page.route('**/__options*', async (route) => {
    await new Promise((done) => setTimeout(done, 500));
    await route.fallback();
  });
  await who.getByRole('button').click();
  editor.optionsOf.approval_roles = [];
  await page.keyboard.type('david');
  await page.keyboard.press('Enter');
  await expect(who).toContainText('Gets an email with the question.');
  await page.getByRole('switch', { name: 'A rejection needs a note' }).click();
  await page.getByRole('switch', { name: 'Can be decided together with others' }).click();
  await page.getByRole('switch', { name: 'Ask again if nobody has decided' }).click();
  expect(await settings()).toEqual({ title: 'Release it?', timeout: 'P1D', assignee_user: 'david' });
});

test('creates what a list doesn’t have yet', async ({ page }) => {
  const editor = await new EditorPage(page).open({ actionsMeta: [...config.actionsMeta, coupon], actions: { ...config.actions, 'coupon.create': { label: 'Create Coupon', group: 'Sales' } } });
  await editor.startWith('Order Created');
  await editor.add('coupon');
  const rule = page.getByRole('button', { name: 'Cart price rule' });
  await expect(rule).toBeFocused();
  await rule.click();
  await expect(page.getByText('There is nothing to choose from yet.')).toBeVisible();
  await expect(page.getByRole('option', { name: 'Create a discount' })).toBeVisible();
  await page.keyboard.press('Enter');
  const amount = page.getByRole('textbox', { name: 'Discount' });
  await expect(amount).toBeFocused();
  await page.keyboard.type('15');
  await page.keyboard.press('Enter');
  await expect(page.locator('[data-field=rule]')).toContainText('15% off');
  expect(editor.posted.find((p) => p.kind === 'createOption')?.fields.toString()).toBe('form_key=test-form-key&amount=15');
  expect((await editor.saved()).steps.s1.config).toEqual({ rule: '7' });
});

test('says when a list couldn’t be loaded, and tries again', async ({ page }) => {
  const sheet = { code: 'sheet.add_row', label: 'Add Row to Sheet', group: 'Sales', applicableEntities: [], configForm: [{ name: 'sheet', label: 'Sheet', type: 'text' }, { name: 'row', label: 'Row', type: 'textarea', columns: { source: 'sheet_columns', of: 'sheet' } }] };
  const editor = await new EditorPage(page).open({ actionsMeta: [...config.actionsMeta, coupon, sheet], actions: { ...config.actions, 'coupon.create': { label: 'Create Coupon', group: 'Sales' }, 'sheet.add_row': { label: 'Add Row to Sheet', group: 'Sales' } } });
  editor.failing.set('options', 500);
  await editor.startWith('Order Created');
  await editor.add('coupon');
  await page.getByRole('button', { name: 'Cart price rule' }).click();
  await expect(page.getByText('The list couldn’t be loaded.')).toBeVisible();
  await expect(page.getByRole('option', { name: 'Create a discount' })).toHaveCount(0);
  editor.failing.clear();
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByRole('option', { name: 'Create a discount' })).toBeVisible();
  await page.keyboard.press('Escape');
  editor.failing.set('options', 500);
  await editor.add('row to sheet');
  await page.getByRole('textbox', { name: 'Sheet' }).fill('A');
  await expect(page.getByRole('alert')).toContainText('That didn’t work. Please try again.');
  await expect(page.getByText('The sheet is empty.')).toHaveCount(0);
  editor.failing.clear();
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('The sheet is empty.')).toBeVisible();
});

test('conditions of an extension that is off say so, and can be tried again when it’s only the connection', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  editor.failing.set('conditionMeta', 500);
  await editor.startWith('Order Created');
  await editor.add('check');
  await expect(page.getByText('The conditions couldn’t be loaded.')).toBeVisible();
  editor.failing.set('conditionMeta', 400);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('These conditions need an extension')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
});

test('no condition is called missing just because the shop hasn’t answered yet', async ({ page }) => {
  const conditions = [{ type: `${ORDER}Attribute`, attribute: 'status', operator: '==', value: 'complete' }];
  const editor = await new EditorPage(page).openSteps({ s1: { ...check(null), conditions_serialized: JSON.stringify({ type: `${ORDER}Combine`, aggregator: 'all', value: '1', conditions }) } });
  let isBusy = true;
  await page.route('**/__conditionMeta*Attribute', async (route) => {
    await new Promise((done) => setTimeout(done, 500));
    await (isBusy ? route.fulfill({ status: 503, body: 'busy' }) : route.fallback());
  });
  await page.reload();
  await editor.card('Check').click();
  const form = page.locator('.wfe-panel');
  await expect(form).toContainText('Loading…');
  await expect(form.getByRole('alert')).toContainText('The conditions couldn’t be loaded.');
  isBusy = false;
  await form.getByRole('button', { name: 'Try again' }).click();
  await expect(form.getByRole('combobox', { name: 'Value for Order Status' })).toBeVisible();
  await expect(form.getByRole('button', { name: 'Try again' })).toHaveCount(0);
});

test('values and their names arrive later when the shop is busy at first', async ({ page }) => {
  const editor = new EditorPage(page);
  editor.failing.set('variables', 503);
  const refused = page.waitForResponse((r) => r.url().includes('__variables') && r.status() === 503);
  await editor.openSteps({ s1: comment('About {{ trigger.increment_id }}') });
  await refused;
  editor.failing.clear();
  await editor.card('Add Order Comment').click();
  await expect(page.getByRole('button', { name: 'Insert a value' })).toBeVisible();
  await expect(page.locator('.wfe-panel')).toContainText('Order number');
});

test('a schedule can go through orders, also when the shop was busy at first', async ({ page }) => {
  await new EditorPage(page).open();
  let answers = 0;
  await page.route('**/__schedulePreview*', (route) => (answers++ === 0 ? route.fulfill({ status: 503, body: 'busy' }) : route.fulfill({ json: { valid: true, error: null, description: '', next: [], timezone: 'UTC', recordTypes: ['sales_order'] } })));
  await page.getByRole('button', { name: 'On a schedule' }).click();
  await expect(page.getByRole('heading', { name: 'What should it go through each time?' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Order', exact: true })).toBeVisible();
});

test('a double click adds or removes one entry, and the step stays', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('split');
  const paths = page.getByRole('textbox', { name: /^Name of path/ });
  const before = await paths.count();
  await page.getByRole('button', { name: 'Add path' }).dblclick();
  await expect(paths).toHaveCount(before + 1);
  await expect(paths.last()).toBeFocused();
  await page.getByRole('button', { name: 'Remove path' }).first().dblclick();
  await expect(paths).toHaveCount(before);
  await page.keyboard.press('Delete');
  await expect(editor.card('Split into several paths')).toBeVisible();
  await page.getByRole('button', { name: 'Close' }).click();
  await editor.add('approval');
  await page.getByRole('button', { name: 'Add detail' }).dblclick();
  await expect(page.getByRole('textbox', { name: /^Detail/ })).toHaveCount(1);
  await expect(page.getByRole('textbox', { name: 'Detail 1' })).toBeFocused();
});

test('a click counts, also when leaving a field moves the form', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('approval');
  await page.getByRole('button', { name: 'Add email address' }).click();
  await page.keyboard.type('jane');
  await page.addStyleTag({ content: '.wfe-field [role=alert] { display: block; height: 60px; }' });
  await page.getByRole('button', { name: 'Add detail' }).click();
  await expect(page.getByText('This isn’t an email address.', { exact: true })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Detail 1' })).toBeFocused();
});

test('offers keys only where they belong', async ({ page }) => {
  const secret = { ...config, secrets: ['crm_token'], actionsMeta: [...config.actionsMeta.filter((a) => !('code' in a) || a.code !== 'notify.webhook'), { ...config.actionsMeta[3], configForm: [{ name: 'headers', label: 'Headers', type: 'textarea', secrets: true }, { name: 'note', label: 'Note', type: 'textarea' }] }] };
  const editor = await new EditorPage(page).open(secret);
  await editor.startWith('Order Created');
  await editor.add('http request');
  for (const [field, count] of [['headers', 1], ['note', 0]] as const) {
    await page.locator(`[data-field=${field}]`).getByRole('button', { name: 'Insert a value' }).click();
    await expect(page.getByRole('option', { name: 'Order number' })).toBeVisible();
    await expect(page.getByRole('option', { name: 'crm_token' })).toHaveCount(count);
    await page.keyboard.press('Escape');
  }
});

test('shows an email as it will arrive, and sends a test', async ({ page }) => {
  const email = { emailActions: { 'order.add_comment': true }, endpoints: { ...config.endpoints, emailPreview: '/__emailPreview', emailTest: '/__emailTest' } };
  const workflow = { ...config.workflow, id: 7, entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: comment('Hello', 's2'), s2: hold() } } };
  const editor = await new EditorPage(page).open({ ...email, workflow });
  await editor.card('Hold Order').click();
  await expect(page.getByRole('button', { name: 'Preview' })).toHaveCount(0);
  await editor.card('Add Order Comment').click();
  await page.getByRole('button', { name: 'Preview' }).dblclick();
  const dialog = page.getByRole('dialog', { name: 'Preview' });
  await expect(dialog.getByRole('group', { name: 'With the data of' })).toContainText('#000000012 · Jane Doe');
  await expect(dialog).toContainText('jane@example.com');
  await expect(page.frameLocator('.wfe-email iframe').getByRole('heading')).toHaveText('Hello Jane');
  await dialog.getByRole('button', { name: 'Send me a test' }).click();
  await expect(dialog.getByRole('status')).toHaveText('Sent to admin@example.com.');
  const sent = editor.posted.find((p) => p.kind === 'emailTest')?.fields;
  expect([sent?.get('step_key'), sent?.get('entity_id'), sent?.get('form_key')]).toEqual(['s1', '12', 'test-form-key']);
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Preview' })).toBeFocused();
});

test('an email is shown with the record and sent to the address somebody chooses', async ({ page }) => {
  const email = { emailActions: { 'order.add_comment': true }, endpoints: { ...config.endpoints, emailPreview: '/__emailPreview', emailTest: '/__emailTest' } };
  const workflow = { ...config.workflow, id: 7, entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: comment('Hello') } } };
  const editor = await new EditorPage(page).open({ ...email, workflow });
  editor.records.push({ id: 27, label: '#000000027 · Emil Klein' });
  editor.email = { testTo: 'admin@example.com', notes: ['SAVE-1234 is only an example.'] };
  await editor.card('Add Order Comment').click();
  await page.getByRole('button', { name: 'Preview' }).click();
  const dialog = page.getByRole('dialog', { name: 'Preview' });
  await expect(dialog.getByRole('status')).toHaveText('SAVE-1234 is only an example.');
  // The record is one the workflow runs for
  expect(editor.posted.find((p) => p.kind === 'entitySearch')?.fields.get('trigger_ref')).toBe('sales.order.created');
  // Before anything is sent, everybody sees where it goes
  await expect(dialog.getByLabel('Send a test to')).toHaveValue('admin@example.com');

  await dialog.getByRole('button', { name: '#000000012' }).click();
  await page.keyboard.type('emil');
  // Esc goes back to the record, not out of the preview
  await page.keyboard.press('Enter');
  await expect.poll(() => editor.posted.filter((p) => p.kind === 'emailPreview').map((p) => p.fields.get('entity_id'))).toEqual(['12', '27']);

  await dialog.getByLabel('Send a test to').fill('phone@example.com');
  await page.keyboard.press('Enter');
  await expect(dialog.getByRole('status')).toHaveText('Sent to phone@example.com.');
  const sent = editor.posted.find((p) => p.kind === 'emailTest')?.fields;
  expect([sent?.get('entity_id'), sent?.get('to')]).toEqual(['27', 'phone@example.com']);

  // The test that follows is about the same order
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await expect(page.getByRole('group', { name: 'Test with' })).toContainText('#000000027');
});

test('says what a start waits for, with the way to change it', async ({ page }) => {
  const note = { text: 'An order counts as paid after 2 days.', url: '/settings', label: 'Change' };
  const triggers = config.triggers.map((trigger) => ({ ...trigger, ...((trigger as { event: string }).event === 'sales.order.created' ? { note } : {}) }));
  const editor = await new EditorPage(page).open({ triggers });
  await editor.startWith('Order Created');
  await expect(editor.card('Order Created')).toContainText(note.text);
  await editor.card('Order Created').click();
  const panel = page.getByRole('complementary', { name: 'Order Created' });
  await expect(panel).toContainText('A customer places an order.');
  await expect(panel.getByRole('link', { name: 'Change' })).toHaveAttribute('href', '/settings');
});

test('screen readers hear what a field needs, and what a button removes', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('wait for some time');
  await expect(page.getByLabel('Then continue at')).toHaveAccessibleDescription(/^optional .*time zone\.$/);

  await editor.add('http request');
  const address = page.getByRole('textbox', { name: 'Address' });
  await address.focus();
  await page.locator('.wfe-panel h2').click();
  await expect(address).toHaveAccessibleDescription('Please fill this in.');

  await editor.add('check');
  await expect(page.getByRole('button', { name: 'Add condition' })).toBeFocused();
  await page.keyboard.type('status');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Remove Order Status' })).toBeVisible();

  await editor.add('approval');
  await page.getByRole('button', { name: 'Add email address' }).click();
  await expect(page.getByRole('button', { name: 'Remove Email 1' })).toBeVisible();
  await page.keyboard.type('anna@example.com');
  await expect(page.getByRole('button', { name: 'Remove anna@example.com' })).toBeVisible();
});

test('high contrast shows switches and the chosen entry, which are only colors otherwise', async ({ page }) => {
  await page.emulateMedia({ forcedColors: 'active' });
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('check');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await expect(page.locator('.wfe-menu__item.is-current')).toHaveCSS('outline-style', 'solid');
  await page.keyboard.press('Escape');
  await editor.add('wait');
  const background = (): Promise<string> => page.getByRole('switch', { name: 'Count working days only' }).evaluate((e) => getComputedStyle(e).backgroundColor);
  const off = await background();
  await page.getByText('Count working days only').click();
  await expect.poll(background).not.toBe(off);
});

test('a new password is there for every other step, and nobody sees it again', async ({ page }) => {
  const webhook = config.actionsMeta.map((a) => ('code' in a && a.code === 'notify.webhook' ? { ...a, configForm: [{ name: 'secret', label: 'Key', type: 'secret', stores: 'name', required: true }] } : a));
  const editor = await new EditorPage(page).open({ actionsMeta: webhook, endpoints: { ...config.endpoints, secretSave: '/__secretSave' }, grants: { ...config.grants, secrets: true } });
  await page.route('**/__secretSave', (route) => route.fulfill({ json: { name: new URLSearchParams(route.request().postData() ?? '').get('name') } }));
  await editor.startWith('Order Created');
  await editor.add('http request');
  await page.getByRole('button', { name: 'Add a password or key' }).click();
  await page.keyboard.type('ERP Schlüssel');
  await page.getByLabel('Password or key', { exact: true }).fill('hush');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByLabel('Key')).toHaveValue('ERP_Schluessel');

  await editor.add('http request');
  await page.getByLabel('Key').selectOption('ERP_Schluessel');
  expect(await page.content()).not.toContain('hush');
});

test('a trigger remembers the selected sender even if its name looks like a number', async ({ page }) => {
  const field = {
    name: 'connection',
    label: 'Accept messages from',
    type: 'select',
    required: true,
    options: ['Warehouse', '007'].map((value) => ({ value, label: value })),
  };
  const incoming = {
    event: 'webhook.received',
    entity: 'none',
    label: 'Incoming Webhook',
    group: 'Workflows',
    available: true,
    fields: [field],
    summary: 'Message from {connection}',
  };
  const editor = await new EditorPage(page).open({
    triggers: [...config.triggers, incoming],
    actionsMeta: config.actionsMeta.map((item) => item.code === 'notify.webhook' ? { ...item, applicableEntities: [] } : item),
  });
  await editor.startWith(incoming.label);
  const panel = page.getByRole('complementary', { name: incoming.label });
  const sources = panel.getByLabel(field.label);
  await sources.selectOption('Warehouse');
  await expect(editor.card(incoming.label)).toContainText('Message from Warehouse');
  await expect(panel).not.toContainText('Enter a whole number');
  await sources.selectOption('007');
  await editor.add('http request');
  await expect.poll(async () => (await editor.saved()).trigger_config).toEqual({ connection: '007' });
});

test('each workflow says after how many hours a cart counts as abandoned', async ({ page }) => {
  const hours = { name: 'hours', label: 'Hours since the last change of the cart', type: 'integer', min: 1, max: 720, placeholder: '4' };
  const cart = { event: 'quote.abandoned', entity: 'sales_order', label: 'Cart Abandoned', group: 'Cart', available: true, fields: [hours], summary: 'Cart left for {hours} hours', summaryOne: 'Cart left for 1 hour' };
  const editor = await new EditorPage(page).open({ triggers: [...config.triggers, cart] });
  await editor.startWith('Cart Abandoned');
  // The start opens by itself: this is where a workflow is limited to some of the carts
  const panel = page.getByRole('complementary', { name: 'Cart Abandoned' });
  await expect(panel).toContainText('Add a condition if it should run only for some.');
  await expect(editor.card('Cart Abandoned')).toContainText('Cart left for 4 hours');
  await panel.getByLabel(hours.label).fill('3');
  await expect(editor.card('Cart Abandoned')).toContainText('Cart left for 3 hours');
  await editor.add('hold');
  await expect.poll(async () => (await editor.saved()).trigger_config).toEqual({ hours: 3 });

  await editor.card('Cart Abandoned').click();
  await panel.getByLabel(hours.label).fill('5000');
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(panel.getByRole('alert')).toHaveText('Enter a whole number from 1 to 720.');
  await expect(panel.getByLabel(hours.label)).toBeFocused();
});

test('a schedule runs every weekday with one choice, and once without a last day', async ({ page }) => {
  const editor = await new EditorPage(page).open({ workflow: { ...config.workflow, websiteIds: [2] } });
  const asked: string[] = [];
  page.on('request', (r) => r.url().includes('__schedulePreview') && asked.push(new URL(r.url()).searchParams.getAll('website_ids[]').join()));
  await page.getByRole('button', { name: 'On a schedule' }).click();
  await page.getByRole('button', { name: /Nothing|just run/i }).click();
  const often = page.getByLabel('How often');
  await often.selectOption('weekday');
  await expect(page.getByRole('group', { name: 'Weekdays' }).locator('[aria-pressed=true]')).toHaveText(['Mo', 'Tu', 'We', 'Th', 'Fr']);
  // Whoever leaves out a day still sees the days
  await page.getByRole('button', { name: 'Friday' }).click();
  await expect(often).toHaveValue('week');
  await page.getByRole('button', { name: 'Friday' }).click();
  await expect(often).toHaveValue('weekday');
  await expect(page.getByLabel('Last day')).toBeVisible();
  await often.selectOption('once');
  await expect(page.getByLabel('Last day')).toHaveCount(0);
  await expect(page.locator('.wfe-preview')).toContainText('Next run:Fri, Jan 1, 2027, 9:00 AM');
  // The time zone of the website counts
  expect(asked.pop()).toBe('2');
  await editor.add('hold');
});

test('a path has any name, and its line says it', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('split');
  await page.getByRole('textbox', { name: 'Name of path 1' }).fill('Über 50 €, bitte prüfen!');
  await page.keyboard.press('Tab');
  await expect(page.locator('.wfe-canvas').getByText('Über 50 €, bitte prüfen!').last()).toBeVisible();
  const [first] = (await editor.saved()).steps.s1.cases as Array<{ key: string; label: string }>;
  expect(first).toMatchObject({ key: 'Ueber_50__bitte_pruefen', label: 'Über 50 €, bitte prüfen!' });
});

test('a step somebody may not use can be read, but not changed', async ({ page }) => {
  const [remark, ...others] = config.actionsMeta;
  const editor = await new EditorPage(page).openSteps({ s1: comment('Call them', 's2'), s2: hold() }, 's1', {}, { actionsMeta: others, actionsToRead: [remark] });
  await editor.card('Add Order Comment').click();
  const panel = page.locator('.wfe-panel');
  await expect(panel).toContainText('You don’t have the permission for this step');
  await expect(panel).toContainText('Call them');
  await expect(panel.locator('[contenteditable=true], input:enabled')).toHaveCount(0);

  await expect(panel.getByRole('button', { name: 'Duplicate' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Duplicate: Add Order Comment' })).toHaveCount(0);
  await page.keyboard.press('Control+d');
  await expect(page.locator('.wfe-notice')).toContainText('You can only view this step.');
  await expect(editor.card('Add Order Comment')).toHaveCount(1);

  await page.keyboard.press('Control+x');
  await expect(editor.card('Add Order Comment')).toHaveCount(1);

  // The shop says it with the way out, and once is enough
  const messages = [{ severity: 'error', code: 'ACTION_UNAUTHORIZED', message: 'Ask somebody who may.', step_key: 's1', edge: null }];
  await editor.openSteps({ s1: comment('Call them', 's2'), s2: hold() }, 's1', {}, { actionsMeta: others, actionsToRead: [remark], messages });
  await editor.card('Add Order Comment').click();
  await expect(panel).toContainText('Ask somebody who may.');
  await expect(panel).not.toContainText('You don’t have the permission for this step');
});

test('who may only look reads "None" where nothing was entered, and nothing is counted', async ({ page }) => {
  const find = { ...config.actionsMeta[1], code: 'data.find_orders', label: 'Get Orders', configForm: [{ name: 'conditions', label: 'Conditions', type: 'conditions', entity: 'data.find_orders' }] };
  const steps = { s1: { type: 'approval', config: { title: 'OK?', timeout: 'P1D' }, on_approved: 's2', on_rejected: null, on_timeout: null }, s2: { type: 'action', action: 'data.find_orders', config: {}, next: null } };
  const editor = await new EditorPage(page).openSteps(steps, 's1', {}, {
    grants: { ...config.grants, manage: false },
    actionsMeta: [], actionsToRead: [find],
    actions: { ...config.actions, 'data.find_orders': { label: 'Get Orders', group: 'Sales' } },
    endpoints: { ...config.endpoints, matchCount: '/__matchCount' },
  });
  await editor.card('Ask for approval').click();
  await expect(page.locator('[data-field=notify_emails]')).toContainText('None');
  await expect(page.locator('[data-field=payload_fields]')).toContainText('None');
  await editor.card('Get Orders').click();
  await expect(page.locator('.wfe-panel')).toContainText('None');
  await page.waitForTimeout(700);
  expect(editor.posted.map((p) => p.kind)).not.toContain('matchCount');
});

test('an email to the team can be one list a day, and a note for the customer says so', async ({ page }) => {
  const mail = { ...config.actionsMeta[0], code: 'notify.email', label: 'Send Email', configForm: [{ name: 'to', label: 'To', type: 'text', required: true, placeholder: 'name@example.com' }, { name: 'body', label: 'Text', type: 'textarea' }] };
  const send = (to: string, body: string, next: string | null = null): object => ({ type: 'action', action: 'notify.email', config: { to, body }, next });
  const steps = { s1: { type: 'approval', config: { title: 'OK?', timeout: 'P1D' }, on_approved: 's2', on_rejected: 's3', on_timeout: null }, s2: send('team@example.com', 'Go: {{ steps.s1.note }}'), s3: send('{{ trigger.customer_email }}', 'Sorry: {{ steps.s1.note }}') };
  const editor = await new EditorPage(page).openSteps(steps, 's1', {}, { actions: { ...config.actions, 'notify.email': { label: 'Send Email', group: 'Sales' } }, actionsMeta: [...config.actionsMeta, mail], emailActions: { 'notify.email': true } });
  const panel = page.locator('.wfe-panel');
  await editor.card('team@example.com').click();
  await expect(panel.getByRole('link', { name: 'Get one list a day' })).toHaveAttribute('href', /template\/new-orders-list\/$/);
  await expect(panel).not.toContainText('The customer reads');
  await panel.locator('[data-field=to]').getByRole('button', { name: 'Insert a value' }).click();
  await expect(page.getByRole('option').first()).toContainText('Customer email');
  await page.keyboard.press('Escape');
  await editor.card('Customer email').click();
  await expect(panel).toContainText('The customer reads “Note about the decision”.');
  await expect(panel).not.toContainText('Too many emails?');
});

test('whoever may only look can read every step', async ({ page }) => {
  const grants = { manage: false, dryRun: false, enable: false, run: false, secrets: false };
  const mail = { code: 'notify.email', label: 'Send Email', group: 'Messages', applicableEntities: [], outputFields: {}, configForm: [
    { name: 'body', label: 'Text', type: 'textarea', required: true, content: 'message' }, { name: 'frame', label: 'Add the header of your shop', type: 'boolean' },
  ] };
  const editor = new EditorPage(page);
  editor.message = 'This is the copy.';
  await editor.openSteps({ s1: { type: 'action', action: 'notify.email', config: { body: 'Hello {{ trigger.increment_id }}', frame: true }, next: 's2' }, s2: { ...check(null), conditions_serialized: conditionsOf(['grand_total', '>=', '500'], ['status', '==', 'pending']) } }, 's1', {}, { grants, actions: { ...config.actions, 'notify.email': { label: 'Send Email', group: 'Messages' } }, actionsMeta: [mail] });
  await editor.card('Send Email').click();
  const panel = page.locator('.wfe-panel');
  await expect(panel).toContainText('Hello Order number');
  await expect(panel.getByRole('group', { name: 'Add the header of your shop' })).toContainText('Yes');
  await expect(panel.getByRole('switch')).toHaveCount(0);
  await expect(panel.locator('[contenteditable=true], input:enabled, button:not([aria-label="Close"])')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /^(Test|Turn on|Steps)$/ })).toHaveCount(0);

  // Conditions are sentences, not fields that don't react
  await editor.card('Check a condition').click();
  await expect(panel).toContainText('Grand Total is at least $500.00\nand Order Status is Pending', { useInnerText: true });
  await expect(panel.locator('input, select')).toHaveCount(0);

  // A message of the page before goes away
  const top = async (): Promise<number> => (await page.locator('.wfe-page').boundingBox())?.y ?? 0;
  const before = await top();
  await page.locator('#messages').getByRole('button', { name: 'Close' }).click();
  await expect.poll(top).toBeLessThan(before);
});

test('one condition needs no box around it, and says what its field means', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps({ s1: { ...check(null), conditions_serialized: conditionsOf([['grand_total', '>=', '500']], ['status', '==', 'pending']) } }, 's1', {}, { shop: { ...config.shop, oneCurrency: false } });
  await editor.card('Check a condition').click();
  const panel = page.locator('.wfe-panel');
  await expect(panel.locator('.wfe-cond')).toHaveCount(3);
  await expect(panel.getByRole('combobox', { name: 'How many conditions must apply' })).toHaveCount(1);
  await expect(panel).toContainText('With shipping, tax and discount. In the currency of the order.');
  await expect(panel.locator('.wfe-tokens__sign')).toHaveCount(0);
  await expect(editor.card('Check a condition')).toContainText('Grand Total is at least 500.00');

  // With it goes its group
  await panel.getByRole('button', { name: 'Remove Grand Total' }).click();
  const { steps } = await editor.saved();
  expect(steps.s1.conditions_serialized).toBe(conditionsOf(['status', '==', 'pending']));

  // A group somebody just made stays one
  await panel.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('group');
  await page.keyboard.press('Enter');
  await panel.getByRole('button', { name: 'Add condition' }).first().click();
  await page.keyboard.type('grand');
  await page.keyboard.press('Enter');
  await expect(panel.getByRole('combobox', { name: 'How many conditions must apply' })).toHaveCount(2);
});

test('an amount is shown the way it was understood', async ({ page }) => {
  const editor = await new EditorPage(page).open({ numbers: { locale: 'de-DE', decimal: ',', group: '.' } });
  await editor.startWith('Order Created');
  await editor.add('check a condition');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('grand total');
  await page.keyboard.press('Enter');
  const amount = page.getByRole('textbox', { name: 'Value for Grand Total' });
  await expect(amount).toBeFocused();
  await page.keyboard.type('1.000');
  await page.keyboard.press('Tab');
  await expect(amount).toHaveValue('1.000,00');
  await expect(editor.card('Check a condition')).toContainText(/Grand Total is at least 1\.000,00\s\$/);
  // Typing goes over the old number
  await amount.click();
  await page.keyboard.type('1.249,5');
  await page.locator('.wfe-panel h2').click();
  await expect(amount).toHaveValue('1.249,50');
  const { steps } = await editor.saved();
  expect(JSON.parse(String(steps.s1.conditions_serialized)).conditions[0].value).toBe('1249.5');

  // What isn't a number is said when the field is left, not before
  await amount.click();
  await page.keyboard.type('viel');
  await page.waitForTimeout(1500);
  await expect(editor.card('Needs attention')).toHaveCount(0);
  await page.locator('.wfe-panel h2').click();
  await expect(page.locator('.wfe-panel').getByRole('alert')).toHaveText('“viel” isn’t a number. Write it like 1.000,50.');
  await expect(editor.card('Needs attention')).toHaveCount(1);

  // A value of the workflow fits, too
  await amount.click();
  await page.keyboard.press('Backspace');
  await page.keyboard.type('{{');
  await page.getByRole('option', { name: 'Order number' }).click();
  await expect(page.locator('.wfe-cond__value .wfe-chip')).toHaveText('Order number');
  await page.keyboard.press('Backspace');
  await page.keyboard.type('5');
  await expect(amount).toHaveValue('5');
});

async function openEmail(page: Page, myEmail?: string): Promise<EditorPage> {
  const email = { code: 'notify.email', label: 'Send Email', group: 'Messages', applicableEntities: [], outputFields: {}, configForm: [
    { name: 'to', label: 'To', type: 'text', required: true, placeholder: 'name@example.com' },
    { name: 'subject', label: 'Subject', type: 'text', required: true, content: 'message' },
    { name: 'body', label: 'Text', type: 'textarea', required: true, content: 'message' },
  ] };
  const editor = await new EditorPage(page).open({
    actionsMeta: [email], actions: { 'notify.email': { label: 'Send Email', group: 'Messages' } },
    endpoints: { ...config.endpoints, myEmail },
  });
  await editor.startWith('Order Created');
  await editor.add('send email');
  return editor;
}

test('my email is fetched only on request, lets me retry, and is editable', async ({ page }) => {
  const editor = await openEmail(page, '/__myEmail');
  const shortcut = page.getByRole('button', { name: 'Use my email' });
  await expect(shortcut).toBeVisible();
  await page.locator('.wfe-panel h2').click();
  await expect(editor.card('Send Email')).toContainText('Who should get the email?');
  expect(editor.posted.some((p) => p.kind === 'myEmail')).toBe(false);
  editor.failing.set('myEmail', 403);
  await shortcut.click();
  await expect(page.getByText('Couldn’t get your email.', { exact: false })).toBeVisible();
  editor.failing.delete('myEmail');
  await shortcut.press('Enter');
  const to = page.getByRole('textbox', { name: 'To', exact: true });
  await expect(to).toHaveText('admin@example.com');
  await expect(editor.card('Send Email')).not.toContainText('Who should get the email?');
  await expect(to).toBeFocused();
  await expect(shortcut).toHaveCount(0);
  await to.fill('ops@example.com');
  await expect(to).toHaveText('ops@example.com');
  expect(editor.posted.filter((p) => p.kind === 'myEmail')).toHaveLength(2);
  expect(editor.posted.some((p) => p.kind === 'emailTest' || p.kind === 'aiDraft')).toBe(false);
});

test('my email arriving late does not replace what I typed', async ({ page }) => {
  await openEmail(page, '/__myEmail');
  let release!: () => void;
  const wait = new Promise<void>((done) => { release = done; });
  await page.route('**/__myEmail', async (route) => {
    await wait;
    await route.fulfill({ json: { email: 'admin@example.com' } });
  });
  await page.getByRole('button', { name: 'Use my email' }).click();
  await expect(page.getByRole('button', { name: 'Getting your email…' })).toBeVisible();
  const to = page.getByRole('textbox', { name: 'To', exact: true });
  const aborted = page.waitForEvent('requestfailed', (request) => request.url().endsWith('/__myEmail'));
  await to.fill('ops@example.com');
  await aborted;
  release();
  await expect(to).toHaveText('ops@example.com');
});

test('marks a field once it was left empty or wrong', async ({ page }) => {
  const editor = await openEmail(page);
  await expect(page.getByRole('button', { name: 'Use my email' })).toHaveCount(0);
  const alerts = page.locator('.wfe-panel').getByRole('alert');
  await page.keyboard.type('emma');
  await page.waitForTimeout(1500);
  await expect(alerts).toHaveCount(0);
  await page.locator('.wfe-panel h2').click();
  await expect(alerts).toHaveText(['"emma" is not an email address.']);
  await expect(editor.card('Needs attention')).toHaveCount(1);
  await page.getByRole('textbox', { name: 'To' }).click();
  await page.keyboard.press('End');
  await page.keyboard.type('@example.com');
  await expect(alerts).toHaveCount(0);

  // Going live leads to the field that is marked
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.getByRole('textbox', { name: 'Subject' })).toBeFocused();
  await expect(alerts).toHaveText(['Please fill this in.', 'Please fill this in.']);
  await page.keyboard.type('Hi');
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.getByRole('textbox', { name: 'Text' })).toBeFocused();
});

test('a condition is marked when somebody goes on without a value', async ({ page }) => {
  const editor = await new EditorPage(page).open();
  await editor.startWith('Order Created');
  await editor.add('check a condition');
  await page.locator('.wfe-panel h2').click();
  await expect(page.getByText('Please add one.')).toBeVisible();
  const add = async (name: string): Promise<void> => {
    await page.getByRole('button', { name: 'Add condition' }).click();
    await page.keyboard.type(name);
    await page.keyboard.press('Enter');
  };
  await add('order status');
  await expect(page.getByRole('combobox', { name: 'Value for Order Status' })).toBeFocused();
  await expect(editor.card('Needs attention')).toHaveCount(0);
  await add('shipping country');
  await expect(editor.card('Needs attention')).toHaveCount(1);
  await expect(page.locator('.wfe-cond__value.is-invalid')).toHaveCount(1);
});
