/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test } from '@playwright/test';
import { config, EditorPage, ORDER } from './page';

/**
 * What a merchant does, with the real bundle in a real browser and without a
 * shop. The controllers have their own tests.
 */

test.describe.configure({ mode: 'parallel' });

let editor: EditorPage;
const errors: string[] = [];

test.beforeEach(async ({ page }) => {
  errors.length = 0;
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => m.type() === 'error' && !/\b(400|409)\b/.test(m.text()) && errors.push(m.text()));
  editor = await new EditorPage(page).open();
});

test.afterEach(() => expect(errors).toEqual([]));

test('from an empty page to a workflow that is on', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('comment');
  const comment = page.getByRole('textbox', { name: 'Comment' });
  await comment.click();
  await page.keyboard.type('Order {{');
  await page.keyboard.type('number');
  await page.keyboard.press('Enter');
  await page.keyboard.type(' is in');
  await expect(comment.locator('.wfe-chip')).toHaveText('Order number');

  const saved = await editor.saved();
  expect(saved.steps.s1).toEqual({ type: 'action', action: 'order.add_comment', config: { comment: 'Order {{ trigger.increment_id }} is in' }, next: null });
  expect(editor.posted[0].fields.get('name')).toBe('Order Created');
  expect(page.url()).toContain('workflow_id/7');

  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-state')).toHaveText('On');
  await expect(page.getByRole('button', { name: 'Turn on' })).toHaveCount(0);

  // A change is saved, but stays out of the live workflow until it is applied
  await page.keyboard.press('Escape');
  await editor.add('hold');
  await expect(page.getByRole('button', { name: 'Apply changes' })).toBeVisible();
});

test('drag steps from the list and between places', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 });
  await editor.startWith('Order Created');
  await editor.add('check');
  await editor.drag(page.locator('.wfe-library').getByRole('button', { name: 'Hold Order' }), page.getByRole('button', { name: 'Add a step here' }).first());
  await expect(editor.card('Hold Order')).toBeVisible();
  expect((await editor.saved()).steps.s1).toMatchObject({ on_true: 's2', on_false: null });

  // Both paths may end at the same step
  await editor.drag(page.getByRole('button', { name: 'Add a step here' }).first(), editor.card('Hold Order'));
  expect((await editor.saved()).steps.s1).toMatchObject({ on_true: 's2', on_false: 's2' });

  // Moving a step in front of the check
  await editor.drag(editor.card('Hold Order'), page.getByRole('button', { name: 'Add a step in between' }).first());
  expect(await editor.saved()).toMatchObject({ entry: 's2', steps: { s2: { next: 's1' } } });

  await page.keyboard.press('Control+z');
  expect((await editor.saved()).entry).toBe('s1');
});

test('conditions in plain words', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  // Nobody has to hear that a new step is empty
  await expect(editor.card('Check a condition')).not.toContainText('Needs attention');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('grand');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('textbox', { name: 'Value for Grand Total' })).toBeFocused();
  await page.keyboard.type('500');
  await page.getByRole('combobox', { name: 'Comparison for Grand Total' }).selectOption('>=');
  await expect(editor.card('Check a condition')).toContainText('Grand Total is at least $500.00');
  await page.getByRole('button', { name: 'Close' }).click();
  await expect(editor.card('Check a condition')).toContainText('Nothing happens after this check yet.');
  const tree = JSON.parse(String((await editor.saved()).steps.s1.conditions_serialized));
  expect(tree.conditions).toEqual([expect.objectContaining({ attribute: 'grand_total', operator: '>=', value: '500' })]);
});

test('a new loop stops before a partial list and keeps the selected policy', async ({ page }) => {
  await editor.open({ limits: { loopItems: 25 } });
  await editor.startWith('Order Created');
  await editor.add('repeat for each');
  const stop = page.getByRole('switch', { name: /Stop if the list is too long/ });
  await expect(stop).toBeChecked();
  await expect(page.locator('.wfe-panel')).toContainText('more than 25 items');
  expect((await editor.saved()).steps.s1.config).toEqual({ stop_on_overflow: true });
  await stop.uncheck();
  await expect(page.locator('.wfe-panel')).toContainText('Only the first 25 items');
  expect((await editor.saved()).steps.s1.config).toEqual({ stop_on_overflow: false });
});

test('an existing loop keeps its partial list until the merchant opts in', async ({ page }) => {
  await editor.openSteps({ s1: { type: 'foreach', list: 'trigger.items', body: null, next: null } });
  await page.locator('[data-wf-card="s1"]').click();
  const stop = page.getByRole('switch', { name: /Stop if the list is too long/ });
  await expect(stop).not.toBeChecked();
  await stop.check();
  expect((await editor.saved()).steps.s1.config).toEqual({ stop_on_overflow: true });
});

test('following published changes is opt-in and appears on the wait card', async ({ page }) => {
  await editor.openSteps({ s1: { type: 'delay', config: { duration: 'P1D' }, next: null } });
  await editor.card('Wait 1 day').click();
  const follow = page.getByRole('switch', { name: /Use published changes after this wait/ });
  await expect(follow).not.toBeChecked();
  await follow.check();
  await expect(page.locator('.wfe-panel')).toContainText('cancels the waiting run');
  await expect(editor.card('Wait 1 day')).toContainText('Uses published changes');
  expect((await editor.saved()).steps.s1.config).toEqual({ duration: 'P1D', follow_changes: true });
});

test('a later field names the lookup to repeat when the wait follows published changes', async ({ page }) => {
  const find = { ...config.actionsMeta[1], code: 'data.find_orders', label: 'Get Orders', configForm: [], outputFields: { count: 'Number of results' } };
  const log = { ...config.actionsMeta[0], code: 'flow.log', label: 'Write to Run Log',
    description: 'Notes a text in the details of the run. Handy to check a value.',
    configForm: [{ name: 'message', label: 'Text', type: 'textarea', help: 'Shown in the details of the run. Handy to check a value.' }] };
  await editor.openSteps({
    s1: { type: 'action', action: 'data.find_orders', next: 's2' },
    s2: { type: 'delay', config: { duration: 'P1D' }, next: 's3' },
    s3: { type: 'action', action: 'flow.log', config: { message: '{{ steps.s1.count }}' }, next: null },
  }, 's1', {}, {
    actionsMeta: [...config.actionsMeta, find, log],
    actions: { ...config.actions, 'flow.log': { label: 'Write to Run Log', group: 'Tools' }, 'data.find_orders': { label: 'Get Orders', group: 'Sales' } },
  });
  const after = editor.card('Write to Run Log');
  await expect(after).not.toContainText('Repeat “Get Orders”');
  await editor.card('Wait 1 day').click();
  const follow = page.getByRole('switch', { name: /Use published changes after this wait/ });
  await follow.check();
  await expect(after).toContainText('Repeat “Get Orders”');
  await expect(page.locator('.wfe-panel')).toContainText('Add a fresh lookup');
  await follow.uncheck();
  await expect(after).not.toContainText('Repeat “Get Orders”');
  await follow.check();
  await page.setViewportSize({ width: 375, height: 720 });
  await page.getByRole('button', { name: 'Turn on', exact: true }).click();
  const warning = page.locator('.wfe-panel .is-error').filter({ hasText: 'Repeat “Get Orders”' });
  await expect(warning).toBeVisible();
  await expect.poll(() => warning.evaluate((el) => {
    const panel = (el.closest('.wfe-panel__body') as Element).getBoundingClientRect();
    const field = (el.closest('.wfe-field') as Element).getBoundingClientRect();
    return field.top >= panel.top - 1 && field.bottom <= panel.bottom + 1;
  })).toBe(true);
});

test('shows settings of older workflows in words', async ({ page }) => {
  const type = `${ORDER}Attribute`;
  const conditions = [{ type, attribute: 'status', operator: '{}', value: 'pending' }, { type, attribute: 'gone', operator: '==', value: 'x' }];
  await editor.openSteps({
    s1: { type: 'branch', conditions_serialized: JSON.stringify({ type: `${ORDER}Combine`, aggregator: 'all', value: '1', conditions }), on_true: 's2', on_false: null },
    s2: { type: 'delay', config: { duration: 'P1DT12H' }, next: 's3' },
    s3: { type: 'delay', config: { duration: 'P1M' }, next: null },
  });
  await editor.card('Check a condition').click();
  await expect(page.getByRole('combobox', { name: 'Comparison for Order Status' }).locator('option:checked')).toHaveText('contains');
  await expect(page.getByRole('button', { name: 'Field to check: gone (not offered)' })).toBeVisible();
  await editor.card('Wait 1 day 12 hours').click();
  await expect(page.getByRole('spinbutton', { name: 'Wait' })).toHaveValue('36');
  await expect(page.getByRole('combobox', { name: 'Unit' })).toHaveValue('hours');
  await editor.card('Wait 1 month').click();
  await expect(page.locator('[data-field=duration]')).toContainText('Set to 1 month.');
  await page.locator('.wfe-panel h2').click();
  expect(editor.posted.filter((p) => p.kind === 'saveJson')).toEqual([]);
});

test('compares a date with days ago or with a day from the calendar', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  const stored = async (): Promise<string[]> => {
    const [{ operator, value }] = JSON.parse(String((await editor.saved()).steps.s1.conditions_serialized)).conditions;
    return [operator, value];
  };
  await expect(page.getByRole('button', { name: 'Add condition' })).toBeFocused();
  await page.keyboard.type('order date');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('spinbutton', { name: 'Value for Order Date' })).toBeFocused();
  await page.keyboard.type('30');
  await page.getByRole('combobox', { name: 'Comparison for Order Date' }).selectOption({ label: 'is before' });
  await expect(editor.card('Check a condition')).toContainText('Order Date is more than 30 days ago');
  expect(await stored()).toEqual(['<', '-30 days']);
  await page.getByRole('combobox', { name: 'Kind of date' }).selectOption({ label: 'weeks from now' });
  expect(await stored()).toEqual(['<', '+30 weeks']);
  await page.getByRole('combobox', { name: 'Kind of date' }).selectOption({ label: 'a date' });
  await page.getByLabel('Value for Order Date', { exact: true }).fill('2027-01-31');
  await expect(editor.card('Check a condition')).toContainText('Order Date is before Jan 31, 2027');
  expect(await stored()).toEqual(['<', '2027-01-31']);
});

test('chooses instead of typing, also for any other value', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  const stored = async (index: number): Promise<unknown> => JSON.parse(String((await editor.saved()).steps.s1.conditions_serialized)).conditions[index];
  const add = async (name: string): Promise<void> => {
    await page.getByRole('button', { name: 'Add condition' }).click();
    await page.keyboard.type(name);
    await page.keyboard.press('Enter');
  };
  // Click, type, done: nobody has to know the code of a country, or that it's called Shipping Country
  await add('germany');
  await expect(page.getByRole('button', { name: 'Value for Shipping Country: Please choose' })).toBeFocused();
  await page.keyboard.type('germ');
  await page.keyboard.press('Enter');
  await expect(editor.card('Check a condition')).toContainText('Shipping Country is Germany');
  expect(await stored(0)).toMatchObject({ attribute: 'shipping_country', operator: '==', value: 'GER' });

  // The list of values opens by itself, there is nothing else to do first
  await add('any other');
  await expect(page.getByRole('combobox', { name: 'Insert a value' })).toBeFocused();
  await page.keyboard.type('shipping');
  await page.keyboard.press('Enter');
  const values = page.getByRole('button', { name: 'Value for Shipping country:' });
  await expect(values.last()).toBeFocused();
  await page.keyboard.type('swe');
  await page.keyboard.press('Enter');
  await expect(editor.card('Check a condition')).toContainText('Shipping country is Sweden');
  expect(await stored(1)).toMatchObject({ attribute: 'trigger.shipping_country', value: 'SWE' });

  await page.getByRole('combobox', { name: 'Comparison for Shipping country' }).last().selectOption('empty');
  await expect(values).toHaveCount(1);
  await expect(editor.card('Check a condition')).toContainText('Shipping country is empty');
});

test('an empty result shows a way on', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  await page.getByRole('button', { name: 'Add condition' }).click();
  const search = page.getByRole('combobox', { name: 'Add condition' });
  const place = await search.boundingBox();
  await page.keyboard.type('unicorn');
  await expect(page.getByText('Nothing found.')).toBeVisible();
  expect(await search.boundingBox()).toEqual(place);
  await page.getByRole('button', { name: 'Show all' }).click();
  await expect(page.getByRole('option', { name: 'Grand Total' })).toBeVisible();
  await expect(search).toBeFocused();
});

test('“is one of” takes several values', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('status');
  await page.keyboard.press('Enter');
  const comparison = page.getByRole('combobox', { name: 'Comparison for Order Status' });
  const value = page.getByRole('combobox', { name: 'Value for Order Status' });
  const stored = async (): Promise<unknown> => JSON.parse(String((await editor.saved()).steps.s1.conditions_serialized)).conditions[0];
  await value.selectOption('processing');
  await comparison.selectOption('()');
  await page.getByRole('checkbox', { name: 'Complete' }).check();
  await expect(editor.card('Check a condition')).toContainText('Order Status is one of Processing, Complete');
  expect(await stored()).toMatchObject({ operator: '()', value: 'processing,complete' });
  await comparison.selectOption('==');
  await expect(value).toHaveValue('processing');
  expect(await stored()).toMatchObject({ operator: '==', value: 'processing' });
});

test('shows only the chosen values where nothing can be changed', async ({ page }) => {
  const type = 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\';
  const tree = { type: `${type}Combine`, aggregator: 'all', value: '1', conditions: [{ type: `${type}Attribute`, attribute: 'status', operator: '()', value: 'pending,complete' }] };
  await editor.open({
    grants: { ...config.grants, manage: false },
    workflow: { ...config.workflow, id: 7, name: 'Note', entityType: 'sales_order', triggerRef: 'sales.order.created', conditionsSerialized: JSON.stringify(tree) },
  });
  await editor.card('Order Created').click();
  await expect(page.locator('.wfe-panel')).toContainText('Order Status is one of Pending, Complete');
});

test('deleting a step with several paths asks which one stays', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  await editor.add('hold', 0);
  await editor.add('comment', 0);
  await editor.card('Check a condition').focus();
  await page.keyboard.press('Enter');
  await page.keyboard.press('Escape');
  await editor.card('Check a condition').click();
  await page.keyboard.press('Delete');
  await page.getByRole('menuitem', { name: /Keep “No”/ }).click();
  await expect(editor.card('Hold Order')).toHaveCount(0);
  expect(await editor.titles()).toEqual(['Order Created', 'Add Order Comment']);
  await page.locator('.wfe-notice').getByRole('button', { name: 'Undo' }).click();
  expect(await editor.titles()).toHaveLength(4);
});

test('test run shows the way through the workflow', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('comment');
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-panel').getByText('Adds the comment “Order 000000012”')).toBeVisible();
  await expect(editor.card('Add Order Comment')).toHaveClass(/is-done/);
  expect(editor.posted.find((p) => p.kind === 'test')?.fields.get('entity_id')).toBe('12');
});

test('picks a record for the test with the keyboard', async ({ page }) => {
  editor.records.push({ id: 36, label: '#000000036 · Cleo' });
  await editor.startWith('Order Created');
  await editor.add('comment');
  await page.getByRole('button', { name: 'Test', exact: true }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('complementary', { name: 'Test' })).toBeFocused();
  await page.getByRole('button', { name: /000000012/ }).click();
  await expect(page.getByRole('button', { name: 'Run test' })).toBeDisabled();
  // Enter before the answer is there takes the first hit of the answer
  await page.keyboard.type('cleo');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: /000000036/ })).toBeVisible();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(editor.card('Add Order Comment')).toHaveClass(/is-done/);
  expect(editor.posted.find((p) => p.kind === 'test')?.fields.get('entity_id')).toBe('36');
  await page.getByRole('button', { name: 'Close' }).click();
  await expect(page.getByRole('button', { name: 'Test', exact: true })).toBeFocused();
});

test('forgets a refused change once it is undone', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('comment');
  await editor.saved();
  editor.answers.push({ status: 400, json: { error: 'Only Jane can do this.' } });
  await editor.add('hold');
  await expect(page.getByText('Only Jane can do this.')).toBeVisible();
  await page.keyboard.press('Escape');
  await page.keyboard.press('Control+z');
  await expect(page.getByText('Only Jane can do this.')).toHaveCount(0);
  await expect(page.getByRole('status').filter({ hasText: /^Saved/ })).toBeVisible();
});

test('looking at starts leaves nothing behind, and the name follows the start until somebody types one', async ({ page }) => {
  await editor.startWith('Order Created');
  const name = page.getByLabel('Name of the workflow');
  await expect(name).toHaveValue('Order Created');
  await page.waitForTimeout(1500);
  expect(editor.posted.filter((p) => p.kind === 'saveJson')).toHaveLength(0);
  const restart = async (start: string): Promise<void> => {
    await page.getByRole('button', { name: 'Choose another start' }).click();
    await editor.startWith(start);
  };
  await restart('Order Paid');
  await expect(name).toHaveValue('Order Paid');
  await name.fill('Thank you');
  await page.keyboard.press('Enter');
  await restart('Order Created');
  await expect(name).toHaveValue('Thank you');

  await editor.add('hold');
  expect((await editor.saved()).entry).toBe('s1');
  // Its runs, not those of everybody
  await page.getByRole('button', { name: 'More', exact: true }).click();
  const [request] = await Promise.all([page.waitForRequest((r) => r.url().includes('__runs')), page.getByRole('menuitem', { name: 'Show runs' }).click()]);
  expect(new URL(request.url()).searchParams.get('filters[workflow_id]')).toBe('7');
});

test('works without a mouse', async ({ page }) => {
  await expect(page.getByRole('textbox', { name: 'Search', exact: true })).toBeFocused();
  await page.keyboard.type('paid');
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Add the first step' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('combobox', { name: 'Add a step' })).toBeFocused();
  await page.keyboard.type('hold');
  await page.keyboard.press('Enter');
  await expect(editor.card('Hold Order')).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(editor.card('Order Paid')).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Control+d');
  await expect(editor.card('Hold Order')).toHaveCount(2);
});

test('a chat request is editable and sends nothing before the merchant chooses to build', async ({ page }) => {
  const prompt = 'Hold orders over 500 <b>for review</b>';
  await editor.open({ suggestion: { prompt, source: 'Mago' } });
  const field = page.getByLabel('Review your request from Mago');
  await expect(field).toHaveValue(prompt);
  await expect(page.locator('.wfe-describe b')).toHaveCount(0);
  await field.fill('Hold orders over 750');
  const requests = () => editor.posted.filter((p) => ['aiDraft', 'saveJson', 'toggle', 'apply'].includes(p.kind));
  expect(requests()).toEqual([]);
  editor.drafts.push({ ok: false, error: 'Please add a currency.' });
  await page.getByRole('button', { name: 'Build a draft' }).click();
  await expect(page.getByRole('alert')).toHaveText('Please add a currency.');
  expect(requests().map((p) => [p.kind, p.fields.get('prompt')])).toEqual([['aiDraft', 'Hold orders over 750']]);
  await expect(field).toHaveValue('Hold orders over 750');
});

test('a request to change a saved workflow opens beside it without applying anything', async ({ page }) => {
  const suggestion = { prompt: 'Add an internal comment before holding the order', source: 'Mago' };
  await editor.openSteps({ s1: { type: 'action', action: 'order.hold', config: {}, next: null } }, 's1', {}, { suggestion });
  await expect(page.getByLabel('Review your request from Mago')).toHaveValue(suggestion.prompt);
  await expect(page.getByRole('button', { name: 'Suggest changes' })).toBeVisible();
  await expect(editor.card('Hold Order')).toBeVisible();
  expect(editor.posted.filter((p) => ['aiDraft', 'saveJson', 'toggle', 'apply'].includes(p.kind))).toEqual([]);
});

test('a threshold change from Mago previews matching titles with an option to keep them', async ({ page }) => {
  const definition = (amount: string) => ({
    schema: 5, entry: 's1',
    steps: {
      s1: {
        type: 'branch', on_true: 's2', on_false: null,
        conditions_serialized: JSON.stringify({
          type: 'Combine', aggregator: 'all', value: '1',
          conditions: [{ type: 'Attribute', attribute: 'grand_total', operator: '>', value: amount }],
        }),
      },
      s2: { type: 'action', action: 'order.hold', config: {}, next: null },
    },
    ui: { nodes: { s1: { x: 0, y: 0, title: 'Over 500?' } } },
  });
  const name = 'Hold orders over 500';
  const suggestion = { prompt: 'Hold orders over 750 instead', source: 'Mago' };
  await editor.openSteps({}, 's1', { name, definition: definition('500') }, { suggestion });
  editor.drafts.push({
    ok: true, summary: 'Check the higher limit.', open_points: [], messages: [],
    workflow: {
      name, entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created',
      conditions_serialized: null, definition: JSON.stringify(definition('750')),
    },
  });
  await page.getByRole('button', { name: 'Suggest changes' }).click();
  const toggle = page.getByRole('switch', { name: /Update the amount/ });
  await expect(toggle).toBeChecked();
  await expect(editor.card('Over 750?')).toBeVisible();
  await expect(page.locator('.wfe-top [role="status"]')).toHaveText('Preview only');
  await expect(page.locator('.wfe-panel del')).toHaveText('500');
  await expect(page.locator('.wfe-panel ins')).toHaveText('750');
  await toggle.uncheck();
  await expect(editor.card('Over 500?')).toBeVisible();
  await toggle.check();
  expect(editor.posted.filter((p) => ['saveJson', 'toggle', 'apply'].includes(p.kind))).toEqual([]);
  await page.getByRole('button', { name: 'Use this' }).click();
  expect((await editor.saved()).ui?.nodes?.s1?.title).toBe('Over 750?');
  await expect(page.locator('.wfe-top')).not.toContainText('Preview only');
  await expect(editor.card('Over 750?')).toBeVisible();
});

test('an expired suggestion leaves the normal workflow builder available', async ({ page }) => {
  await editor.open({ suggestion: { error: 'Ask for a fresh link.' } });
  await expect(page.getByRole('alert')).toHaveText('Ask for a fresh link.');
  await expect(page.locator('.wfe-describe textarea')).toHaveValue('');
  await expect(page.getByRole('button', { name: 'Build it' })).toBeDisabled();
  await editor.startWith('Order Created');
  await expect(page.locator('.wfe-describe')).toHaveCount(0);
});

test('describes a workflow and a change to it', async ({ page }) => {
  const comment = (text: string, next: string | null = null): object => ({ type: 'action', action: 'order.add_comment', config: { comment: text }, next });
  const answer = (steps: object, summary: string): object => ({
    ok: true,
    workflow: { name: 'Greeting', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null, definition: JSON.stringify({ schema: 5, entry: 's1', steps }) },
    summary,
    open_points: [],
    messages: [],
  });
  const asked = (): string[] => editor.posted.filter((p) => p.kind === 'aiDraft').map((p) => p.fields.get('prompt') ?? '');
  const text = page.locator('.wfe-describe textarea');

  await text.fill('Say hello');
  await page.getByRole('button', { name: 'Build it' }).click();
  await page.getByRole('button', { name: 'Cancel' }).click();
  await expect(page.getByRole('button', { name: 'Build it' })).toBeVisible();
  expect(asked()).toEqual(['Say hello']);

  editor.drafts.push(
    { ...answer({ s1: comment('Hello') }, 'Says hello.'), open_points: ['Check the comment.', 'Tell your team about it.'] },
    { ok: false, error: 'The AI provider doesn’t answer at the moment.' },
    answer({ s1: comment('Good morning', 's2'), s2: { type: 'action', action: 'order.hold', config: {}, next: null } }, 'Holds the order, too.'),
    answer({ s2: { type: 'action', action: 'order.hold', config: {}, next: null } }, 'Only holds the order.'),
  );
  await page.getByRole('button', { name: 'Build it' }).click();
  await expect(page.getByText('Says hello.')).toBeVisible();

  // What is left to do is shown where it gets done, until it's ticked off
  await expect(editor.card('Add Order Comment')).toContainText('Check the comment.');
  await expect(page.getByRole('button', { name: '2 things to check' })).toBeVisible();
  await page.getByRole('button', { name: 'Done: Tell your team about it.' }).click();
  await editor.card('Add Order Comment').click();
  await page.getByRole('button', { name: 'Done: Check the comment.' }).click();
  await expect(editor.card('Add Order Comment')).not.toContainText('Needs attention');

  expect(Object.keys((await editor.saved()).steps)).toEqual(['s1']);
  const saves = () => editor.posted.filter((p) => p.kind === 'saveJson').length;
  const originalSaves = saves();
  await page.getByRole('button', { name: 'Change with AI' }).click();
  await text.fill('Hold it, too');
  await page.getByRole('button', { name: 'Suggest' }).click();
  await expect(page.getByRole('alert')).toHaveText('The AI provider doesn’t answer at the moment.');
  await expect(text).toHaveValue('Hold it, too');
  await page.getByRole('button', { name: 'Suggest' }).click();
  const changes = page.locator('.wfe-changes li');
  await expect(changes).toHaveText(['NewHold Order', 'ChangedAdd Order CommentComment: Hello Good morning']);
  await expect(page.locator('.wfe-top [role="status"]')).toHaveText('Preview only');
  await page.waitForTimeout(1300); // Past the normal autosave interval.
  expect(saves()).toBe(originalSaves);
  await page.getByRole('button', { name: 'Use this' }).click();
  expect(Object.keys((await editor.saved()).steps)).toEqual(['s1', 's2']);

  await text.fill('No comment');
  await page.getByRole('button', { name: 'Suggest' }).click();
  await expect(changes).toHaveText(['RemovedAdd Order Comment']);
  await page.getByRole('button', { name: 'Close' }).click();
  await page.getByRole('button', { name: 'Show the changes' }).click();
  await page.getByRole('button', { name: 'Discard' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Good morning');
});

test('looks around while the AI is working, and undoes what it did', async ({ page }) => {
  const steps = { s1: { type: 'action', action: 'order.add_comment', config: { comment: 'Hello' }, next: null } };
  const workflow = { ...config.workflow, id: 7, name: 'Greeting', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps } };
  let answer: (draft: object) => void = () => undefined;
  editor.drafts.push(new Promise((resolve) => (answer = resolve)));
  await editor.open({ workflow });
  await page.getByRole('button', { name: 'Change with AI' }).click();
  await page.locator('.wfe-describe textarea').fill('Say good morning');
  await page.getByRole('button', { name: 'Suggest' }).dblclick();

  // The steps can be looked at, but not changed: the answer has to fit them
  await editor.card('Add Order Comment').click();
  await expect(page.locator('.wfe-banner')).toContainText('The AI is working on your change.');
  await expect(page.getByRole('textbox', { name: 'Comment' })).toHaveAttribute('contenteditable', 'false');
  await expect(page.getByRole('button', { name: 'Turn on' })).toHaveCount(0);

  steps.s1.config.comment = 'Good morning';
  answer({
    ok: true, summary: 'Says good morning.', open_points: ['Check the comment.'], messages: [],
    workflow: { name: '', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null, definition: JSON.stringify(workflow.definition) },
  });
  await expect(page.locator('.wfe-changes li')).toHaveText(['ChangedAdd Order CommentComment: Hello Good morning']);
  await page.getByRole('button', { name: 'Use this' }).click();
  await expect(page.getByRole('button', { name: '1 thing to check' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Done: Check the comment.' })).toBeVisible();

  await page.locator('.wfe-notice').getByRole('button', { name: 'Undo' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Hello');
  await expect(page.getByText('to check')).toHaveCount(0);
  await expect(page.locator('.wfe-panel')).not.toContainText('Says good morning.');
});

test('without an AI the page says what is missing, and who can set it up', async ({ page }) => {
  const box = page.locator('.wfe-describe');
  await editor.open({ endpoints: { ...config.endpoints, aiDraft: '', aiSetup: '/settings' }, notices: { ai: 'No AI provider is set up.' } });
  await expect(box).toContainText('Describe it in your own words');
  await expect(box).toContainText('No AI provider is set up.');
  await expect(box.getByRole('link', { name: 'Set it up' })).toHaveAttribute('href', '/settings');
  await editor.open({ endpoints: { ...config.endpoints, aiDraft: '' } });
  await expect(box).toContainText('Ask your administrator to set it up.');
  await editor.startWith('Order Created');
  await expect(page.getByRole('button', { name: 'Test', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Change with AI' })).toHaveCount(0);
});

test('without the permission for stored keys, a step with one can only be looked at', async ({ page }) => {
  const steps = {
    s1: { type: 'action', action: 'notify.webhook', config: { url: 'https://example.com', key: 'erp' }, next: 's2' },
    s2: { type: 'action', action: 'notify.webhook', config: {}, next: 's3' },
    s3: { type: 'action', action: 'order.refund', config: { amount: '5' }, next: null },
  };
  await editor.open({
    grants: { ...config.grants, secrets: false },
    actions: { ...config.actions, 'order.refund': { label: 'Refund Order', group: 'Sales' } },
    workflow: { ...config.workflow, id: 7, name: 'Tell the ERP', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps } },
  });
  const panel = page.locator('.wfe-panel');
  await editor.card('Send HTTP Request').first().click();
  await expect(panel).toContainText('Step "Send HTTP Request" uses a stored key. Only people with the permission "Manage Connections, Passwords and Keys" can change it.');
  await expect(panel.getByRole('textbox', { name: 'Address' })).toHaveAttribute('contenteditable', 'false');
  await expect(panel.getByRole('combobox', { name: 'Key' })).toBeDisabled();

  await editor.card('Send HTTP Request').nth(1).click();
  await expect(panel).toContainText('Only people with the permission "Manage Connections, Passwords and Keys" can choose a password or key.');
  await expect(panel.getByRole('textbox', { name: 'Address' })).toHaveAttribute('contenteditable', 'true');

  // A step this person may not use has its name, too
  await editor.card('Refund Order').click();
  await expect(panel).toContainText('You don’t have the permission for this step, so its settings aren’t shown.');
});

test('marks a value the start doesn’t have, and offers a similar one', async ({ page }) => {
  await editor.open({
    workflow: { ...config.workflow, id: 7, name: 'Note', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: { type: 'action', action: 'order.add_comment', config: { comment: 'No. {{ trigger.order_no }}' }, next: null } } } },
  });
  await expect(editor.card('Add Order Comment')).toContainText('Needs attention');
  await editor.card('Add Order Comment').click();
  await expect(page.locator('.wfe-panel')).toContainText('“Order no” isn’t known with this start and may stay empty. Try “Order number”.');
  await page.locator('.wfe-chip.is-missing').click();
  await page.getByRole('button', { name: 'Use “Order number”' }).click();
  await page.keyboard.press('Escape');
  await expect(page.locator('.wfe-chip')).not.toHaveClass(/is-missing/);
  await expect(editor.card('Add Order Comment')).not.toContainText('Needs attention');
  expect((await editor.saved()).steps.s1.config).toEqual({ comment: 'No. {{ trigger.increment_id }}' });
});

test('knows the fields of a product that the newest one doesn’t have', async ({ page }) => {
  const comment = '{{ trigger.weight }} kg, {{ trigger.shipping_method }}';
  await editor.open({
    workflow: { ...config.workflow, id: 7, name: 'Note', entityType: 'catalog_product', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: { type: 'action', action: 'order.add_comment', config: { comment }, next: null } } } },
  });
  await expect(editor.card('Add Order Comment')).toContainText('“Shipping method” isn’t known with this start');
  await expect(editor.card('Add Order Comment')).not.toContainText('“Weight”');
});

test('a template asks for what is missing before it is used', async ({ page }) => {
  await editor.open({
    endpoints: { ...config.endpoints, templates: '/__templates' },
    template: {
      code: 'note', version: '1.0.0', title: 'Leave a note', description: 'Adds a comment to new orders.',
      questions: [{ name: 'days', label: 'Days', type: 'number', required: true, default: '3' }, { name: 'text', label: 'Your note', type: 'text', required: true }],
      workflow: { name: 'Note', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: { type: 'action', action: 'order.add_comment', config: { comment: '%param.text%' }, next: null } } } },
    },
  });
  await expect(page.getByRole('link', { name: 'Back to templates' })).toHaveAttribute('href', '/__templates');
  await expect(page.getByText('Please fill this in.')).toHaveCount(0);
  await page.getByRole('button', { name: 'Use this template' }).click();
  await expect(page.getByText('Please fill this in.')).toHaveCount(1);
  const note = page.getByRole('textbox', { name: 'Your note' });
  await expect(note).toBeFocused();
  await page.keyboard.type('Thank you');
  await page.getByRole('button', { name: 'View steps', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Use this template' })).toHaveCount(0);
  await expect(editor.card('Add Order Comment')).toContainText('Thank you');
  await page.getByRole('button', { name: 'Show setup', exact: true }).click();
  await expect(note).toHaveText('Thank you');
  await expect(page.getByText('Please fill this in.')).toHaveCount(0);
  await page.getByRole('button', { name: 'Use this template' }).click();
  expect((await editor.saved()).steps.s1.config).toEqual({ comment: 'Thank you' });
  await expect(page.getByRole('link', { name: 'All workflows' })).toHaveAttribute('href', '/__list');
});

test('View steps fits a branching template on a phone until the merchant zooms', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const title = 'Explain why the order is waiting for a manual check';
  const steps = {
    s1: { type: 'action', action: 'order.add_comment', config: { comment: 'Please check the total before passing the order on to the warehouse for shipping.' }, next: 's2' },
    s2: {
      type: 'branch', on_true: 's3', on_false: null,
      conditions_serialized: JSON.stringify({
        type: 'Combine', aggregator: 'all', value: '1',
        conditions: [{ type: 'Attribute', attribute: 'grand_total', operator: '>', value: '500' }],
      }),
    },
    s3: { type: 'action', action: 'order.hold', config: {}, next: null },
  };
  await editor.open({
    template: {
      code: 'hold', version: '1.0.0', title: 'Check large orders', description: 'Hold orders over 500.', questions: [],
      workflow: {
        name: 'Check', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created',
        definition: { schema: 5, entry: 's1', steps, ui: { nodes: { s1: { x: 0, y: 0, title } } } },
      },
    },
  });
  const show = page.getByRole('button', { name: 'View steps', exact: true });
  await show.click();
  const cards = page.locator('.wfe-card');
  await expect(cards).toHaveCount(4);
  const clipped = () => cards.evaluateAll((elements) => {
    const { left, right, top } = document.querySelector('.wfe-canvas')!.getBoundingClientRect();
    const bottom = document.querySelector('.wfe-tools')!.getBoundingClientRect().top;
    return elements.filter((card) => {
      const box = card.getBoundingClientRect();
      return box.left < left + 8 || box.right > right - 8 || box.top < top + 8 || box.bottom > bottom - 8;
    }).map((card) => card.textContent);
  });
  await expect.poll(clipped).toEqual([]);
  await page.setViewportSize({ width: 844, height: 390 });
  await expect.poll(clipped).toEqual([]);
  await page.setViewportSize({ width: 320, height: 740 });
  await expect.poll(clipped).toEqual([]);
  const name = page.locator('[data-far] .wfe-card__title', { hasText: title });
  await expect(name).toBeVisible();
  expect(await name.evaluate((element) => element.scrollHeight - element.clientHeight)).toBe(0);

  const zoom = page.locator('.wfe-tools .is-zoom');
  await expect(zoom).not.toHaveText('100%');
  await zoom.click();
  await expect(zoom).toHaveText('100%');
  await page.getByRole('button', { name: 'Show setup', exact: true }).click();
  await show.click();
  await expect(editor.card('Hold Order')).toBeVisible();
  await expect(zoom).toHaveText('100%');
  expect(editor.posted).toHaveLength(0);
});

test('a template lists every outcome at normal size and opens the right read-only step', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 740 });
  const comment = (text: string) => ({ type: 'action', action: 'order.add_comment', config: { comment: text }, next: null });
  const steps = {
    ask: { type: 'approval', config: { title: 'Release the order?', timeout: 'P1D' }, on_approved: 'yes', on_rejected: 'no', on_timeout: 'late' },
    yes: comment('Ready to ship'), no: comment('Return to stock'), late: comment('Ask the team'),
  };
  await editor.open({
    template: {
      code: 'check', version: '1.0.0', title: 'Check an order', description: 'Leave a note about the decision.', questions: [],
      workflow: {
        name: 'Check', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created',
        definition: { schema: 5, entry: 'ask', steps },
      },
    },
  });
  const list = page.getByRole('button', { name: 'Steps', exact: true });
  await expect(list).toHaveCount(0);
  await page.getByRole('button', { name: 'View steps', exact: true }).click();
  await list.press('Enter');
  const menu = page.getByRole('menu', { name: 'Steps' });
  const items = menu.getByRole('menuitem');
  await expect(list).toHaveAttribute('aria-expanded', 'true');
  await expect(items).toHaveCount(5);
  await expect(items.first()).toBeFocused();
  await expect(items.first()).toContainText('Order Created');
  await expect(items.filter({ hasText: 'Approved' })).toContainText('Add Order Comment');
  await expect(items.filter({ hasText: 'Rejected' })).toContainText('Add Order Comment');
  await expect(items.filter({ hasText: 'Time is up' })).toContainText('Add Order Comment');
  await expect(items.filter({ hasText: 'Approved' })).toContainText('From step 1');
  await expect(menu).toBeInViewport({ ratio: 1 });
  const box = (await menu.boundingBox())!;
  expect(box.y + box.height).toBeLessThan((await list.boundingBox())!.y);
  expect(await items.first().evaluate((item) => parseFloat(getComputedStyle(item).fontSize))).toBeGreaterThanOrEqual(14);
  await page.keyboard.press('Escape');
  await expect(list).toBeFocused();
  await expect(list).toHaveAttribute('aria-expanded', 'false');
  await list.press('Enter');
  await page.keyboard.press('ArrowUp');
  await expect(items.filter({ hasText: 'Time is up' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.locator('.wfe-panel')).toContainText('Ask the team');
  await expect(page.locator('[data-wf-card="late"]')).toBeFocused();
  await page.keyboard.press('Escape');
  await list.click();
  await items.filter({ hasText: 'Approved' }).click();
  await expect(page.locator('.wfe-panel')).toContainText('Ready to ship');
  await page.getByRole('button', { name: 'Show setup', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Use this template' })).toBeVisible();
  expect(editor.posted).toHaveLength(0);
});

test('a template works without a discount, and the step says what it lacks', async ({ page }) => {
  const step = (text: string): object => ({ s1: { type: 'action', action: 'order.add_comment', config: { comment: '%param.text%' }, next: 's2' }, s2: { type: 'action', action: 'order.add_comment', config: { comment: text }, next: null } });
  const template = (text: string): object => ({
    code: 'note', version: '1.0.0', title: 'Leave a note', description: 'Adds a comment to new orders.', needs: [{ text: 'Needs an AI provider.', url: '/settings' }],
    questions: [{ name: 'text', label: 'Your note', type: 'text', required: true }],
    workflow: { name: 'Note', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: step(text) } },
  });
  await editor.open({ template: template('Hello') });
  await expect(page.locator('.wfe-panel')).toContainText('Needs an AI provider. Set it up');
  const later = page.getByRole('button', { name: 'Fill it in later' });
  await expect(later).toHaveCount(0);
  await page.getByRole('button', { name: 'Use this template' }).click();
  await later.click();
  await expect(page.getByRole('button', { name: '1 thing to finish' })).toBeVisible();
  await expect(editor.card('Add Order Comment').first()).toContainText('Needs attention');

  // In the middle of a sentence nobody would notice the gap
  await editor.open({ template: template('We say: %param.text%.') });
  await page.getByRole('button', { name: 'Use this template' }).click();
  await expect(page.getByText('Please fill this in.')).toHaveCount(1);
  await expect(later).toHaveCount(0);
});

test('a list of tags is typed, pasted and picked', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('tags');
  const input = page.getByRole('combobox', { name: 'Tags' });
  const chips = page.locator('.wfe-panel .wfe-picked li');
  await input.click();
  await page.keyboard.type('vip');
  await expect(page.getByRole('option')).toHaveText(['VIP', 'VIP 2027']);
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  await page.keyboard.type('Something new,');
  await expect(chips).toHaveText(['VIP', 'Something new']);
  await input.evaluate((element) => {
    const data = new DataTransfer();
    data.setData('text/plain', 'Fragile, vip, Gift wrap');
    element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
  });
  await expect(chips).toHaveText(['VIP', 'Something new', 'Fragile', 'Gift wrap']);
  await page.keyboard.press('Backspace');
  await page.getByRole('button', { name: 'Remove Something new' }).click();
  await page.keyboard.type('{{');
  await page.keyboard.type('order n');
  await page.keyboard.press('Enter');
  await expect(chips).toHaveText(['VIP', 'Fragile', 'Order number']);
  await expect(editor.card('Add Order Tags')).toContainText('VIP, Fragile, [Order number]');
  expect((await editor.saved()).steps.s1.config).toEqual({ tags: 'VIP,Fragile,{{ trigger.increment_id }}' });
});

test('a condition about tags reads like one', async ({ page }) => {
  await editor.startWith('Order Created');
  await editor.add('check');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('tags');
  await page.keyboard.press('Enter');
  await page.getByRole('combobox', { name: 'Value for Tags' }).click();
  await page.keyboard.type('VIP,Gift wrap');
  await page.keyboard.press('Enter');
  await expect(editor.card('Check a condition')).toContainText('Tags contains any of VIP, Gift wrap');
});

test('writes before, between and after values with the keyboard', async ({ page }) => {
  const id = '{{ trigger.increment_id }}';
  await editor.open({
    workflow: { ...config.workflow, id: 7, name: 'Note', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: { type: 'action', action: 'order.add_comment', config: { comment: `No. ${id}${id}` }, next: null } } } },
  });
  await editor.card('Add Order Comment').click();
  await page.getByRole('textbox', { name: 'Comment' }).focus();
  await page.keyboard.press('End');
  await page.keyboard.type('!');
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.type(' and ');
  await page.keyboard.press('Home');
  await page.keyboard.type('Order ');
  // The keyboard gets into the menu of a value, and back
  await page.keyboard.press('Control+End');
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('F2');
  await expect(page.locator('.wfe-format input').first()).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('textbox', { name: 'Comment' })).toBeFocused();
  await expect(async () => expect((await editor.saved()).steps.s1.config).toEqual({ comment: `Order No. ${id} and ${id}!` })).toPass({ timeout: 4000 });
});
